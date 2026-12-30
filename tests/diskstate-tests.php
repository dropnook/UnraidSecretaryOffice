<?php
declare(strict_types=1);

/*
 * What state a disk or a pool is in (agent/lib/diskstate.php), what the Night Watchman tells of it (watchman-disks.php) and what
 * Ms. Dustdevil's «Where is what» counts as reserve (where.php) — 2.0.4, on what a real server showed: tests/fixtures/diskstate/,
 * recorded on Tower (Unraid 7.4.0, OpenZFS 2.4.4, 2026-12-23) with a virtual disk and throwaway pools on loop devices, the cases
 * unraid-… on uso-test4 (Unraid 7.4.1, 2026-12-24): pools of two virtual disks, one gone at an array start by Unraid itself.
 *   zpool.json       `zpool status -j` by case (devices made to fail with device-mapper, taken away before an import, replaced …)
 *   zpool-text.json  the plain `zpool status -P` of the same moments
 *   btrfs.json       /sys/fs/btrfs/<uuid>/ by case: file => content (away and back, a replace at work, a device that died and came back …);
 *                    `stats`: its devices, as `btrfs --format json device stats` tells them. NEVER recorded from devinfo/ (lib/diskstate.php)
 *   btrfs-scrub.json btrfs-progs' record of a scrub: read-only, repairing, and the next one
 *   unraid.json      disks.ini and var.ini by case: a new disk, its type changed, its superblock destroyed, maintenance mode …
 */

function diskstateFixture(string $file, string $case): mixed
{
    static $all = [];
    $all[$file] ??= json_decode((string) file_get_contents(__DIR__ . "/fixtures/diskstate/$file.json"), true);
    return $all[$file][$case];
}

/** /sys/fs/btrfs of a case below $dir, what the tool tells of its devices in $dir.json; returns the UUID. $over: files, or stats/<devid> => counters */
function diskstateSys(string $dir, string $case, array $over = []): string
{
    $uuid = '6b853aef-85e1-43bc-ac5d-02cab94b6436';
    hardeningRm($dir);
    @mkdir("$dir/features", 0700, true);
    foreach ($over + array_diff_key(diskstateFixture('btrfs', $case), ['stats' => 1]) as $f => $text) {
        if (str_starts_with($f, 'stats/')) {
            continue;
        }
        @mkdir(dirname("$dir/$uuid/$f"), 0700, true);
        file_put_contents("$dir/$uuid/$f", "$text\n");
    }
    file_put_contents("$dir.json", diskstateStats($case, $over));
    return $uuid;
}

/** The tool's answer for a case, its devices those of watchDisksIni()'s pool tank */
function diskstateStats(string $case, array $over = []): string
{
    $dev = ['/dev/sdk1', '/dev/sdh1', '/dev/sdi1', '/dev/sdj1'];
    return (string) json_encode(['__header' => ['version' => '1'], 'device-stats' => array_map(fn (array $r): array => ($over["stats/{$r['devid']}"] ?? [])
        + ['device' => str_starts_with($r['device'], '/') ? $dev[$r['devid']] : $r['device']] + $r, diskstateFixture('btrfs', $case)['stats'])]);
}

/** A btrfs below $dir with its devices */
function diskstateBtrfsOf(string $dir, string $uuid, array $clean = [], array $away = []): array
{
    return diskstateBtrfsWith(diskstateBtrfs($dir)[$uuid], diskstateBtrfsRead((string) file_get_contents("$dir.json")), $clean, $away);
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
        return [$p['layout'], $p['plan'], $p['left'], $p['lost'], array_map(fn ($m) => diskstateMember($m, $p) . " {$m['state']}" . ($m['busy'] ? ' busy' : ''), $p['bad'])];
    };
    $cases = [
        // what the pool can bear by its layout, what it can bear now, lost, what doesn't work
        'ok'                   => ['2× mirror', 1, 1, false, []],
        '3way'                 => ['mirror', 2, 2, false, []],
        'data-dead'            => ['2× mirror', 1, 0, false, ['last FAULTED']],          // the pool and its mirror still call themselves ONLINE
        'special-one-dead'     => ['2× mirror', 1, 0, false, ['last FAULTED']],
        'log-dead'             => ['2× mirror', 1, 1, false, ['log FAULTED']],
        'import-missing'       => ['2× mirror', 1, 0, false, ['last UNAVAIL', 'aside UNAVAIL', 'aside UNAVAIL']],
        'offline-by-hand'      => ['2× mirror', 1, 0, false, ['last OFFLINE']],                // by hand here; Unraid sets it so itself too
        'raidz2-one'           => ['raidz2', 2, 1, false, ['reserve FAULTED']],
        'raidz2-two'           => ['raidz2', 2, 0, false, ['last FAULTED', 'last FAULTED']],
        'stripe-ok'            => ['stripe', 0, 0, false, []],
        'stripe-dead'          => ['stripe', 0, 0, true, []],                              // it stands still, every device ONLINE
        // being filled: a device is ONLINE long before it holds everything — not known, never the layout's number
        'attach-filling'       => ['mirror', 1, null, false, []],
        'attach-done'          => ['mirror', 1, 1, false, []],
        'rebuild-active'       => ['mirror', 1, null, false, []],                         // `attach -s`: no resilver, «rebuild_stats»
        'online-catching-up'   => ['mirror', 1, null, false, []],
        'replace-good-disk'    => ['mirror', 1, null, false, []],
        'replace-bad-disk'     => ['mirror', 1, 0, false, ['last UNAVAIL busy']],
        'spare-works'          => ['mirror', 1, 0, false, ['last FAULTED busy']],
        'spare-in'             => ['mirror', 1, 1, false, ['reserve FAULTED busy']],       // the spare is filled: it counts
        'removed-toplevel'     => ['single', 0, 0, false, []],
        // a raidz1 of two whose one disk was missing at Unraid's array start: Unraid switches it off itself
        'unraid-raidz1-one-gone'       => ['raidz1', 1, 0, false, ['last OFFLINE']],
        'unraid-raidz1-assigned-again' => ['raidz1', 1, 1, false, []],
        // a mirror's half missing at the start is taken out, not switched off: healthy after that, and single
        'unraid-mirror'                  => ['mirror', 1, 1, false, []],
        'unraid-mirror-went-on-with-one' => ['single', 0, 0, false, []],
        'unraid-mirror-assigned-again'   => ['mirror', 1, 1, false, []],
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
    same('diskstate zfs: a device with too many errors that ZFS can\'t switch off: no reserve, and never «replace it» — it may be the only good copy', [0, ['bare DEGRADED']], [$sum($j)[2], $sum($j)[4]]);
    $j['pools']['uso204']['vdevs']['uso204']['vdevs']['mirror-0']['vdevs']['uso204-b'] = ['state' => 'FAULTED', 'aux' => 'ERR_EXCEEDED'] + $j['pools']['uso204']['vdevs']['uso204']['vdevs']['mirror-0']['vdevs']['uso204-b'];
    same('diskstate zfs: … its other half FAULTED: neither is to be replaced or pulled', [0, false, ['bare DEGRADED', 'bare FAULTED']], array_slice($sum($j), 2));
    $r = diskstateFixture('zpool', 'raidz2-one');
    $r['pools']['uso204']['vdevs']['uso204']['vdevs']['raidz2-0']['vdevs']['uso204-c']['state'] = 'DEGRADED';
    same('diskstate zfs: raidz2, one FAULTED and one DEGRADED: likewise', [0, ['bare FAULTED', 'bare DEGRADED']], [$sum($r)[2], $sum($r)[4]]);
    $r['pools']['uso204']['vdevs']['uso204']['vdevs']['raidz2-0']['vdevs']['uso204-b']['state'] = 'ONLINE';
    same('diskstate zfs: raidz2, only one DEGRADED: one more may fail, it can be replaced', [1, ['reserve DEGRADED']], [$sum($r)[2], $sum($r)[4]]);
    $w = diskstateFixture('zpool', 'ok');
    $w['pools']['uso204']['vdevs']['uso204']['vdevs']['mirror-0']['vdevs']['uso204-b']['resilver_deferred'] = true;
    same('diskstate zfs: a device waiting for its resilver: the reserve isn\'t known', [1, null], array_slice($sum($w), 1, 2));
    same('diskstate zfs: … from the plain status', [1, null], array_slice($sum(diskstateZpoolText(str_replace("uso204-b   ONLINE       0     0     0", "uso204-b   ONLINE       0     0     0  (awaiting resilver)", diskstateFixture('zpool-text', 'ok')))), 1, 2));
    $j['pools']['uso204']['vdevs']['uso204']['vdevs'] = ['newkind-0' => ['name' => 'newkind-0', 'vdev_type' => 'newkind', 'state' => 'ONLINE', 'vdevs' => []]];
    same('diskstate zfs: a layout nobody knows: not known', [null, null], array_slice($sum($j), 1, 2));
    same('diskstate zfs: no status, nothing said', [null, null, []], [diskstateZpools(null), diskstateZpools(['x' => 1]), diskstateZpools(['pools' => ['a' => 5]])]);
}

function testDiskstateBtrfs(): void
{
    $tmp = sys_get_temp_dir() . '/office-tests-diskbtrfs-' . getmypid();
    $sum = function (string $case, array $over = [], array $clean = [], array $away = []) use ($tmp): array {
        $uuid = diskstateSys($tmp, $case, $over);
        $f = diskstateBtrfsOf($tmp, $uuid, array_combine(array_map(fn ($d) => "$uuid:$d", array_keys($clean)), $clean), array_combine(array_map(fn ($d) => "$uuid:$d", array_keys($away)), $away));
        return [$f['profiles'], $f['plan'], $f['left'], $f['missing'], $f['behind'], $f['busy']];
    };
    $real = [
        // chunks there are, what they can bear, what they can bear now, missing, maybe behind, being changed
        'ok'              => [['raid1'], 1, 1, 0, [], false],
        'live-dead'       => [['raid1'], 1, null, 0, [2], false],           // it died while in use: the kernel doesn't call it missing, its writes fail
        'missing'         => [['raid1'], 1, 0, 1, [], false],
        'missing-written' => [['raid1', 'single'], 0, 0, 1, [], false],     // written while one was missing: «single» beside «raid1»
        'away'            => [['raid1', 'single'], 0, 0, 1, [], false],
        'replacing'       => [['raid1', 'single'], 0, 0, 1, [], true],      // the new one (devid 0) is no member yet
        'op-balance'      => [['raid1', 'single'], 0, 0, 1, [], true],
        'three-live-back' => [['raid1'], 1, null, 0, [3], false],           // back after a restart, its write errors kept
        'unraid-went-on-with-one' => [['dup', 'single'], 0, 0, 0, [], false],   // a mirror's half missing at the array's start: nothing missing after it, nothing mirrored
        'unraid-old-half-mounted' => [['raid1'], 1, 0, 1, [], false],           // the old half assigned again: its old state is what is mounted, the newer half «missing»
        'unraid-replace-gave-up'  => [['raid1'], 1, 0, 1, [], false],           // no room for the replace: Unraid shows both places green
    ];
    foreach ($real as $case => $want) {
        $got = $sum($case);
        sort($got[0]);
        same("diskstate btrfs: $case", $want, $got);
    }
    same('diskstate btrfs: one that was away and is back has no trace of it — only who saw it missing knows: not known', [1, null, 0, [2]], array_slice($sum('ok', [], [], [2 => ['t' => 1]]), 1, 4));
    same('diskstate btrfs: old write errors, a scrub found nothing since: the reserve is there again', [1, 1, 0, []], array_slice($sum('three-live-back', [], [3 => 2]), 1, 4));
    same('diskstate btrfs: … and more of them: not known again', [1, null, 0, [3]], array_slice($sum('three-live-back', [], [3 => 1]), 1, 4));
    same('diskstate btrfs: read errors alone say nothing about what was written', [1, 1, 0, []], array_slice($sum('ok', ['stats/2' => ['read_io_errs' => 7]]), 1, 4));
    same('diskstate btrfs: data raid1, metadata dup: nothing may fail', [0, 0], array_slice($sum('ok', ['allocation/metadata/dup/total_bytes' => '1048576']), 1, 2));
    same('diskstate btrfs: a kind of chunk nobody knows: not known', [null, null], array_slice($sum('ok', ['allocation/data/raid9/total_bytes' => '1048576']), 1, 2));
    $uuid = diskstateSys($tmp, 'replacing');
    same('diskstate btrfs: who is who; a missing one has no path; the new one of a replace is devid 0', [0 => ['/dev/sdk1', false], 1 => ['/dev/sdh1', false], 2 => [null, true]],
        array_map(fn ($m) => [$m['path'], $m['missing']], diskstateBtrfsRead(diskstateStats('replacing'))));
    same('diskstate btrfs: not asked, no answer, an answer in another shape: nothing is claimed', array_fill(0, 5, [null, [], null, null]),
        array_map(fn (?string $j) => array_values(array_intersect_key(diskstateBtrfsWith(diskstateBtrfs($tmp)[$uuid], $j === null ? null : diskstateBtrfsRead($j)), ['members' => 1, 'left' => 1, 'missing' => 1, 'behind' => 1])),
            [null, '', 'ERROR: not a btrfs filesystem', '{"device-stats": []}', '{"device-stats": [{"device": "/dev/sdh1", "id": 1}]}']));
    // the scrub: a read-only one writes «corrected» as well, only one that finds nothing is a proof
    $scrub = function (?string $case, array $swap = []) use ($tmp, $uuid): ?int {
        @mkdir("$tmp/scrubs", 0700, true);
        file_put_contents("$tmp/scrubs/scrub.status.$uuid", $case === null ? '' : strtr(diskstateFixture('btrfs-scrub', $case), $swap));
        return diskstateScrubClean($uuid, "$tmp/scrubs");
    };
    same('diskstate scrub: the read-only one and the repairing one leave the same line; the next one that finds nothing is clean', [true, null, null, 1798070124],
        [preg_replace('/\D/', '', strstr(diskstateFixture('btrfs-scrub', 'scrub-ro'), ':2|')) === preg_replace('/\D/', '', strstr(diskstateFixture('btrfs-scrub', 'scrub-repair'), ':2|')),
         $scrub('scrub-ro'), $scrub('scrub-repair'), $scrub('scrub-again')]);
    same('diskstate scrub: stopped, still running, none', [null, null, null, null], [$scrub('scrub-again', ['canceled:0' => 'canceled:1']), $scrub('scrub-again', ['finished:1' => 'finished:0']), $scrub(null),
        diskstateScrubClean('../../etc/passwd', "$tmp/scrubs")]);
    hardeningRm($tmp);
}

/**
 * Nothing of ours ever reads below /sys/fs/btrfs/<uuid>/devinfo/: after a missing device was removed, one read there is a kernel oops that kills
 * the reader. So one file alone reads in /sys/fs/btrfs at all, and only what stands on its lists (agent/lib/btrfssys.php): every other
 * mention in the office's programs, whatever they are written in, is red — but for the few that hand it the folder.
 */
function testNothingReadsDevinfo(): void
{
    $root = dirname(__DIR__);
    $code = fn (string $file): string => str_ends_with($file, '.php') || str_ends_with($file, '.page') || str_contains((string) file_get_contents($file, false, null, 0, 60), 'php')
        ? php_strip_whitespace($file)               // without its comments (Unraid's PHP has no tokenizer)
        : (string) preg_replace('~^\s*(?:#|//|\*|/\*).*$~m', '', (string) file_get_contents($file));
    // handing the folder to the one reader, or to what asks it: nothing is opened in these
    $hands = ['~\b(?:btrfsSysList|btrfsSysText|diskstateBtrfs)\((?:[^()]|\([^()]*\))*\)~', '~\'sys_btrfs\'\s*=>\s*BTRFS_SYS\b~', '~\$sysBtrfs\s*=\s*\(string\)\s*\(\$paths\[\'sys_btrfs\'\]\s*\?\?\s*BTRFS_SYS\)~',
        '~isset\(\$paths\[\'sys_btrfs\'\]\)~', '~string \$sys(?:Btrfs)?\s*=\s*BTRFS_SYS\b~', '~\'src\'\s*=>\s*\'fs/btrfs/\w+\.c\'~'];
    $reads = function (string $code) use ($hands): array {
        preg_match_all('~devinfo|fs/btrfs|sys_btrfs|sysBtrfs|BTRFS_SYS|/sys/fs(?!/(?:cgroup|xfs)\b)|\b(?:grep\s+-\w*[rR]\w*|find|du|cp\s+-\w*[arR]\w*|tar)\b[^\n;|&]*\s/sys/?(?=\s|$)~', (string) preg_replace($hands, '', $code), $m);
        return array_values(array_unique([...(str_contains($code, 'devinfo') ? ['devinfo'] : []), ...$m[0]]));      // the word itself never, not even in a call handed to the reader
    };
    // a tool that reads there by itself: `btrfs filesystem usage`, `device usage` (devinfo/<n>/fsid: btrfs-progs device_is_seed()), `scrub` (scrub_speed_max)
    $tools = '~\'(?:filesystem|device)\',\s*\'usage\'|\'scrub\',\s*\'(?:start|resume|status|limit)\'|\bbtrfs\s+(?:(?:fi\w*|dev\w*)\s+us\w*|scrub)\b~';
    $files = 0;
    $found = $tool = [];
    foreach (['agent', 'backup', 'gather', 'helper', 'mediacache', 'monitoring', 'plugin', 'public', 'smartmover', 'src', 'tools'] as $dir) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/$dir", FilesystemIterator::SKIP_DOTS)) as $f) {
            if (!$f->isFile() || $f->getSize() > 8 << 20 || preg_match('/\.(?:json|md|png|svg|webp|jpg|gif|ico|woff2?|txz|gz|css|mp4|mp3|html)$/i', $f->getFilename())) {
                continue;
            }
            $files++;
            $name = substr($f->getPathname(), strlen($root) + 1);
            $c = $code($f->getPathname());
            if ($name !== 'agent/lib/btrfssys.php' && ($x = $reads($c))) {
                $found[$name] = $x;
            }
            if (preg_match($tools, $c)) {
                $tool[] = $name;
            }
        }
    }
    same('devinfo: no program of the office reads in /sys/fs/btrfs but the one reader', [], $found);
    check('devinfo: … all of them looked at, the helper too', $files > 150 && is_file("$root/helper/main.go"), (string) $files);
    // known, and why it may: it asks the kernel for each number first, and a removed device is «no such device» there (-19, seen 2026-12-24) — its folder is never opened
    same('devinfo: tools that read there by themselves: only the space look\'s `btrfs filesystem usage`', ['agent/lib/space.php'], $tool);
    $tmp = sys_get_temp_dir() . '/office-tests-devinfo-' . getmypid();
    @mkdir($tmp, 0700, true);
    foreach (['a.php' => ['<?php // /sys/fs/btrfs/x/devinfo', false], 'b.php' => ['<?php $x = glob("$dir/devinfo/*");', true], 'c.sh' => ["# find /sys/fs/btrfs\ntrue", false], 'd.sh' => ['grep -r . /sys/fs/btrfs', true],
              'e.sh' => ['find /sys/fs/btrfs -name missing', true], 'f.sh' => ['for f in /sys/fs/btrfs/$1/*/*; do cat "$f"; done', true], 'g.sh' => ['grep -rs 1 /sys', true],
              'h.php' => ["<?php new RecursiveDirectoryIterator('/sys/fs/' . 'btrfs');", true], 'i.php' => ["<?php file_get_contents(\$paths['sys_btrfs'] . '/x/dev' . 'info/1/missing');", true],
              'j.php' => ['<?php foreach (glob("$sysBtrfs/*/*/*") as $f) { readfile($f); }', true], 'k.php' => ['<?php $x = scandir(BTRFS_SYS);', true],
              'l.go' => ["// /sys/fs/btrfs\nfilepath.Walk(\"/sys/fs/btrfs\", nil)", true], 'm.php' => ['<?php $x = btrfsSysList("$u/devices", $sysBtrfs);', false], 'o.php' => ['<?php $x = btrfsSysList("$u/devinfo", $sysBtrfs);', true], 'n.sh' => ['cat /sys/fs/cgroup/cpu.max /sys/fs/xfs/sda1/stats/stats', false]] as $f => [$text, $red]) {
        file_put_contents("$tmp/$f", $text);
        same('devinfo: the test sees ' . json_encode($text, JSON_UNESCAPED_SLASHES), $red, $reads($code("$tmp/$f")) !== []);
    }
    // the reader itself: what isn't on its lists it refuses
    $no = [];
    foreach (['UUID/devinfo', 'UUID/devinfo/2/missing', 'UUID/allocation/../devinfo/2/missing', '../btrfs', 'UUID/allocation/data/bytes_used', 'UUID/allocation/data/raid1/used_bytes', 'UUID/features/x', 'UUID', '*'] as $what) {
        foreach (['btrfsSysList', 'btrfsSysText'] as $fn) {
            try {
                $fn($what, $tmp);
                $no[] = "$fn $what";
            } catch (LogicException) {
            }
        }
    }
    same('devinfo: the one reader refuses everything else', [], $no);
    // and really: a folder as the kernel leaves it, every read in it shows
    $uuid = diskstateSys("$tmp/sys", 'unraid-went-on-with-one');
    @mkdir("$tmp/sys/$uuid/devinfo/2", 0700, true);
    foreach (['missing', 'error_stats', 'replace_target', 'fsid', 'in_fs_metadata', 'scrub_speed_max', 'writeable'] as $f) {
        file_put_contents("$tmp/sys/$uuid/devinfo/2/$f", "0\n");
        touch("$tmp/sys/$uuid/devinfo/2/$f", 2000, 1000);            // read before it was written: any read brings the time up to date
    }
    $read = function () use ($tmp, $uuid): array {
        clearstatcache();
        return array_values(array_map('basename', array_filter(glob("$tmp/sys/$uuid/devinfo/2/*") ?: [], fn ($f) => fileatime($f) !== 1000)));
    };
    $w = new WatchDisks($tmp);
    $w->round(watchDisksIni(['tank' => ['fsType' => 'btrfs', 'uuid' => $uuid]]), strtotime('2026-12-24 12:00:00'));
    waPoolRedundancy(watchDisksIni(), [['fs' => 'btrfs', 'mount' => '/mnt/tank', 'source' => '/dev/dm-0']], "$tmp/sys", '/bin/false', fn () => null);
    same('devinfo: his round and «Where is what» leave it alone', [], $read());
    file_get_contents("$tmp/sys/$uuid/devinfo/2/missing");
    same('devinfo: … (a read would show)', ['missing'], $read());
    hardeningRm($tmp);
}

/** An unmountable disk: Unraid has the same texts for a broken one, a new one and one the user is changing — what ran there before tells */
function testDiskstateUnmountable(): void
{
    $d = fn (string $case, array $over = []) => diskstateIni($case, $over)['uso204v'];
    $xfs = ['n' => 'uso204v', 'fs' => 'xfs'];
    $crypt = ['n' => 'uso204v', 'fs' => 'luks:xfs'];
    same('diskstate unmount: Unraid\'s words are the same for a new disk and a broken one', ['Unmountable: wrong or no file system', 'Unmountable: wrong or no file system'],
        [$d('new-blank-typed')['fsStatus'], $d('xfs-sb-gone')['fsStatus']]);
    $cases = [
        // what => [disk, seen mounted itself, what ran at its place, situation]
        'mounted'                                          => [$d('xfs-ok'), $xfs, $xfs, null],
        'nobody ever saw it, nothing ran there'            => [$d('new-blank'), null, null, 'unsure'],
        '… its type chosen'                                => [$d('new-blank-typed'), null, null, 'unsure'],
        'its superblock destroyed, it ran here'            => [$d('xfs-sb-gone'), $xfs, $xfs, 'lost'],
        '… set to «auto»'                                  => [$d('xfs-sb-gone', ['fsType' => 'auto']), $xfs, $xfs, 'lost'],
        'a new disk where another one ran (a rebuild)'     => [$d('new-blank-typed'), null, $xfs, 'lost_place'],
        '… of a type nobody knows'                         => [$d('new-blank-typed'), null, ['fs' => ''], 'lost_place'],
        '… of another type than now: never «set it back»'  => [$d('xfs-sb-gone', ['fsType' => 'zfs']), null, ['fs' => 'btrfs'], 'lost_place'],
        'the user chose another type'                      => [$d('retyped'), ['fs' => 'btrfs'], null, 'retyped'],
        'the user encrypts it («Volume not encrypted»)'    => [$d('xfs-sb-gone', ['fsType' => 'luks:xfs', 'fsStatus' => 'Unmountable: Volume not encrypted']), $xfs, $xfs, 'retyped'],
        '… and back'                                       => [$d('xfs-sb-gone', ['fsType' => 'xfs']), $crypt, $crypt, 'retyped'],
        'encrypted before and now, its header gone'        => [$d('xfs-sb-gone', ['fsType' => 'luks:xfs', 'fsStatus' => 'Unmountable: Volume not encrypted']), $crypt, $crypt, 'lost'],
        'encrypted, no key'                                => [$d('xfs-sb-gone', ['fsType' => 'luks:xfs', 'luksState' => '2']), $crypt, $crypt, 'locked'],
        'an array disk that is emulated'                   => [$d('xfs-sb-gone', ['type' => 'Data', 'status' => 'DISK_NP_DSBL', 'device' => '', 'id' => '']), $xfs, $xfs, 'emulated'],
        'maintenance mode'                                 => [$d('maint'), $xfs, $xfs, null],
        'being mounted'                                    => [$d('xfs-ok', ['fsStatus' => 'Mounting']), $xfs, $xfs, null],
        'being formatted'                                  => [$d('xfs-ok', ['fsStatus' => 'Formatting']), $xfs, $xfs, null],
    ];
    foreach ($cases as $what => [$disk, $was, $place, $want]) {
        same("diskstate unmount: $what", $want, diskstateUnmountable($disk, $was, $place));
    }
    $var = fn (array $o): bool => diskstateReady($o + ['fsState' => 'Started', 'mdState' => 'STARTED', 'startMode' => 'Normal']);
    same('diskstate: judged only once Unraid has started everything; a server of pools only too', [true, true, false, false, false, false, false, false],
        [$var([]), $var(['mdState' => 'STOPPED']), $var(['startMode' => 'Maintenance']), ...array_map(fn ($s) => $var(['fsState' => $s]), ['Starting', 'Stopping', 'Stopped', 'Formatting']), diskstateReady([])]);
    same('diskstate: maintenance mode as Unraid writes it', [false, true, false],
        array_map(fn ($c) => diskstateReady(parse_ini_string(diskstateFixture('unraid', $c)['var'])), ['maint', 'xfs-sb-gone', 'missing-stopped']));
    same('diskstate: a changed type ripens in ten minutes, a disk nobody knows in a day', [0, 1, 0, 1, 2],
        [diskstateRank('retyped', 0), diskstateRank('retyped', 600), diskstateRank('unsure', 86399), diskstateRank('unsure', 86400), diskstateRank('lost', 0)]);
    $code = (string) file_get_contents(dirname(__DIR__) . '/agent/lib/diskstate.php') 
        . file_get_contents(dirname(__DIR__) . '/agent/lib/disklook.php') . file_get_contents(dirname(__DIR__) . '/agent/desks/watchman-disks.php');
    check('diskstate: no disk is ever read for it', !preg_match('#\'(?:dd|blkid|head|od)\'|/dev/\$|fopen\(#', $code));
}

/**
 * THE rule for the boards: whoever does literally what one says never loses data. By sentence: what must be said, what must never be
 * said, in which situation — and the shape: a few short sentences, the same number in every language.
 */
function testDiskstateBoards(): void
{
    $keys = function (array $p): ?array { $b = diskstateBoard($p); return $b === null ? null : [...$b['say'], ...$b['more']]; };
    foreach (['lost', 'lost_place', 'emulated', 'unsure', 'retyped', 'locked'] as $sit) {
        check("boards: $sit says that ⟦Format⟧ takes all of them at once", in_array('format', $keys(['sit' => $sit, 'fs' => 'xfs']) ?? [], true));
    }
    same('boards: where formatting may be right, only when nothing else is listed there', ['retyped', 'unsure'],
        array_values(array_filter(['emulated', 'lost', 'lost_place', 'locked', 'retyped', 'unsure'], fn ($x) => in_array('format_only', $keys(['sit' => $x, 'fs' => 'xfs']) ?? [], true))));
    // the next step exists: ⟦Check⟧ for XFS and an array disk's btrfs; never for ZFS or a pool of several
    $step = fn (string $sit, string $fs, bool $cache): array => array_values(array_intersect(['check', 'parts', 'ask'], $keys(['sit' => $sit, 'fs' => 'auto', 'was' => $fs, 'cache' => $cache])));
    same('boards: a check only where Unraid has one', [['check'], ['check'], ['check'], ['parts'], ['parts'], ['ask'], ['ask'], ['check'], ['ask']],
        [$step('lost', 'xfs', false), $step('lost', 'luks:xfs', true), $step('lost', 'btrfs', false), $step('lost', 'btrfs', true), $step('lost', 'zfs', true), $step('lost', 'zfs', false), $step('lost_place', '', false),
         $step('emulated', 'xfs', false), $step('emulated', 'zfs', false)]);
    // who touches cables hears first how; who must not, isn't sent there
    same('boards: whoever is sent to a cable, or told to take a disk off, switches the server off and knows the disk by its serial', [],
        array_values(array_filter(array_keys(DISKSTATE_RANK), function (string $sit) use ($keys): bool {
            $k = $keys(['sit' => $sit, 'fs' => 'zfs', 'was' => 'zfs', 'cache' => true]) ?? [];
            $text = implode(' ', array_map(fn ($x) => officeNotifyText('', "disk.stop.$x", [], 'en'), $k));
            return (bool) preg_match('/check (?:cable|the cables)|whether cables|take it off/i', $text) !== (bool) preg_grep('/^hands/', $k);
        })));
    same('boards: … a disk nobody can name: which ones it is not', [['last', 'diag', 'hands'], ['last', 'diag', 'hands_unknown'], ['gone', 'diag', 'hands_all']],
        array_map(fn ($p) => array_slice($keys($p + ['fs' => 'zfs']), 0, 3), [['sit' => 'last', 'id' => 'S1'], ['sit' => 'last', 'id' => ''], ['sit' => 'gone', 'id' => '']]));
    $en = fn (string $k): string => officeNotifyText('', "disk.stop.$k", ['name' => 'NAME', 'pool' => 'POOL', 'was' => 'WAS'], 'en');
    foreach (['bare', 'gone', 'split', 'filling', 'returned', 'lost', 'lost_place', 'emulated', 'array', 'locked', 'log', 'checksums', 'errors'] as $sit) {
        $text = implode(' ', array_map($en, $keys(['sit' => $sit, 'fs' => 'zfs', 'was' => 'zfs', 'cache' => true]) ?? []));
        check("boards: $sit never sends anybody to replace it", !preg_match('/(?<!nothing and |nothing, )(?:,| )replace (?:it|NAME)|(?<!un)assign (?:it|a|NAME)\b/i', $text), $text);
    }
    check('boards: without a backup the last reserve says what then', str_contains($en('last'), 'else copy it elsewhere now') && strpos($en('last'), 'copy it') < strpos($en('last'), 'assign it there again') && str_starts_with($en('last'), 'Unplug no other disk of POOL.'));
    same('boards: a disk that once belonged to the pool is connected: that instead of the search for missing disks, nobody sent to unplug', [['lost', 'old', 'diag', 'format', 'always'], ['lost', 'parts', 'emptied', 'diag', 'hands_all', 'start', 'format', 'always']],
        [$keys(['sit' => 'lost', 'fs' => 'btrfs', 'cache' => true, 'old' => 'X']), $keys(['sit' => 'lost', 'fs' => 'btrfs', 'cache' => true])]);
    // THE RULE of the second review: which disk holds the older state is never known here — none is called the old one, none is to be erased,
    // and whoever is told to take one off is told to keep it. In every language
    $all = fn (string $lang): array => array_map(fn (string $k): string => officeNotifyText('', $k, ['name' => 'NAME', 'pool' => 'POOL', 'was' => 'WAS', 'old' => 'OLD'], $lang),
        array_filter(array_keys(langFile(OFFICE_WEB . '/lang/en.json')), fn ($k) => str_starts_with($k, 'disk.stop.')));
    foreach (['en' => ['~(?<!don\'t )(?<!never )\b(?:erase|wipe|empty|clear) (?:it|NAME|OLD|the disk)\b(?! and fills)~i', '~\btake (?:it|NAME|OLD) off\b~i', '~\bkeep it\b~i', '~\b(?:NAME|OLD)\b[^.:]*\b(?:is|holds|has) (?:an? |the )?old~i'],
              'de' => ['~\b(?:NAME|OLD|sie|die Disk) (?:löschen|leeren)\b~iu', '~(?<!nichts )(?<!keine andere Disk )(?<!andere )(?<!denen )(?<!POOL )\babziehen\b~iu', '~\baufheben\b~iu', '~\b(?:NAME|OLD)\b[^.:]*\b(?:ist|trägt|hat)\b[^.:]*\balte[rn]?\b~iu'],
              'it' => ['~(?<!non )\b(?:cancella|svuota)(?:lo| NAME| OLD)\b~iu', '~(?<!non )\bstaccalo\b~iu', '~\bconservalo\b~iu', '~\b(?:NAME|OLD)\b[^.:]*\bstato vecchio~iu'],
              'fr' => ['~\b(?:efface|vide)-le\b~iu', '~\bdébranche-le\b~iu', '~\bgarde-le\b~iu', '~\b(?:NAME|OLD)\b[^.:]*\bancien état~iu'],
              'es' => ['~\b(?:bórralo|vacíalo)\b~iu', '~\bdesconéctalo\b~iu', '~\bguárdalo\b~iu', '~\b(?:NAME|OLD)\b[^.:]*\bestado antiguo~iu']] as $lang => [$erase, $off, $hold, $named]) {
        foreach ($all($lang) as $text) {
            check("boards: $lang: no disk is to be erased, none is called the old one: " . mb_substr($text, 0, 60), !preg_match($erase, $text) && !preg_match($named, $text), $text);
            check("boards: $lang: whoever takes one off keeps it: " . mb_substr($text, 0, 60), !preg_match($off, $text) || preg_match($hold, $text) === 1, $text);
        }
    }
    check('boards: a missing btrfs disk: a new one only when everything is there, the other kept', str_contains($en('btrfs'), 'keep it, and only if everything is there on POOL, the newest files too, assign a new disk'), $en('btrfs'));
    check('boards: a disk that left its pool: first whether everything is there, nothing assigned when it isn\'t', str_contains($en('shrunk'), "Don't connect NAME again") && str_contains($en('shrunk'), "Keep it, don't erase it")
        && str_contains($en('shrunk'), 'If something is missing, assign nothing') && str_ends_with($en('shrunk'), 'If you wanted it so yourself, all is well.') && str_starts_with($en('shrunk_zfs'), "Don't assign NAME yet"), $en('shrunk'));
    // after the server was off the start decides: without one of its disks Unraid takes it out of the pool for good
    same('boards: whoever switches the server off for a pool\'s disk doesn\'t start without one of them', [], array_values(array_filter(array_diff(array_keys(DISKSTATE_RANK), ['shrunk', 'array']), function (string $sit) use ($keys): bool {
        $k = $keys(['sit' => $sit, 'fs' => 'zfs', 'was' => 'zfs', 'cache' => true]) ?? [];
        $at = array_key_first(preg_grep('/^hands/', $k) ?: []);
        return $at !== null && ($k[$at + 1] ?? '') !== 'start';
    })));
    same('boards: the diagnostics before anything that switches the server off or restarts it — in every board, for the Night Watchman too', [], array_values(array_filter([...array_keys(DISKSTATE_RANK), 'unknown', 'disabled', 'unbuilt', 'parity_off', 'overrun', 'exposed'], function (string $sit) use ($keys): bool {
        $b = diskstateBoard(['sit' => $sit, 'fs' => 'zfs', 'was' => 'zfs', 'cache' => true]);
        return $b !== null && (($b['more'][0] ?? '') !== 'diag' || (diskstateBoardParts($b)[0][0] ?? '') !== 'diag' || (end($b['more']) !== 'always' && $sit !== 'unknown'));
    })));
    // … said in one go (a notification): what to leave alone, then the diagnostics, then the first step — a name with a full stop in it cuts nothing
    $wrong = [];
    foreach (['en', 'de', 'it', 'fr', 'es'] as $lang) {
        $say = fn (string $k): string => officeNotifyText('', "disk.stop.$k", ['name' => 'Nr. 2. X', 'pool' => 'POOL', 'was' => 'XFS', 'old' => 'S1'], $lang);
        foreach ([...array_keys(DISKSTATE_RANK), 'disabled', 'parity_off', 'overrun', 'exposed'] as $sit) {
            $p = ['sit' => $sit, 'fs' => 'zfs', 'was' => 'zfs', 'cache' => true, 'id' => 'S'];
            $b = diskstateBoard($p);
            if ($b === null) {
                continue;
            }
            $text = explode("\n", diskstateBoardText($p, ['name' => 'Nr. 2. X', 'pool' => 'POOL', 'was' => 'XFS', 'old' => 'S1'], $lang), 2)[1];
            $letters = implode('', array_map(fn (string $k): string => DISKSTATE_PARTS[$k], $b['say']));
            $before = explode($say('diag'), $text);
            $n = count(array_filter(preg_split('/(?<=[.!?])\s+/u', str_replace('Nr. 2. X', 'X', $before[0])) ?: []));
            $whole = trim((string) preg_replace('/ +/', ' ', implode(' ', $before))) === implode(' ', array_map($say, [...$b['say'], ...array_diff($b['more'], ['diag'])]));
            if (count($before) !== 2 || !$whole || $n !== (($i = strpos($letters, 's')) === false ? strlen($letters) : $i)) {
                $wrong[] = "$lang $sit: $text";
            }
        }
    }
    same('boards: in one go: the diagnostics right before the first step, once, and nothing else moved', [], $wrong);
    same('boards: … ZFS\' half too; a btrfs one must not come back, an array disk is no pool', [['shrunk_zfs', 'diag', 'hands', 'start', 'always'], ['shrunk', 'diag', 'hands', 'always'], ['array', 'diag', 'hands', 'always'], ['errors', 'scrub', 'diag', 'hands', 'always']],
        [$keys(['sit' => 'shrunk', 'fs' => 'zfs', 'id' => 'S']), $keys(['sit' => 'shrunk', 'fs' => 'btrfs', 'id' => 'S']), $keys(['sit' => 'array', 'fs' => 'zfs', 'id' => 'S', 'array' => true]), $keys(['sit' => 'errors', 'fs' => 'btrfs', 'id' => 'S', 'array' => true, 'left' => 1])]);
    check('boards: … with Unraid\'s own words', str_contains(officeNotifyText('', 'disk.stop.start', ['pool' => 'P'], 'en'), 'Missing pool disk') && str_contains($en('start'), 'auto start'), $en('start'));
    same('boards: errors where nothing has a second copy: no scrub without end', [['errors', 'diag', 'hands', 'start', 'always'], ['errors', 'scrub', 'diag', 'hands', 'start', 'always']],
        [$keys(['sit' => 'errors', 'fs' => 'btrfs', 'id' => 'S', 'left' => 0]), $keys(['sit' => 'errors', 'fs' => 'btrfs', 'id' => 'S', 'left' => null])]);
    check('boards: what is emulated: no New Config', str_contains($en('emulated'), 'No New Config: the content may be in parity only'), $en('emulated'));
    same('boards: after a check of XFS: Zero Log only after asking', [true, false], [in_array('zero', $keys(['sit' => 'lost', 'fs' => 'xfs']), true), in_array('zero', $keys(['sit' => 'lost', 'fs' => 'btrfs']), true)]);
    same('boards: a pool that may run on an old state: what else is open about it has none', null, $keys(['sit' => 'errors', 'fs' => 'btrfs', 'split' => true]));
    check('boards: a rebuild is no cure for damaged files', str_contains($en('array'), 'not against damaged files'));
    check('boards: a wrong key: not the box that permits a reformat', str_contains($en('locked'), 'permit reformat'));
    check('boards: unsure warns first', strpos($en('unsure'), "Don't format") === 0);
    // while a pool is filled nobody is sent to cables — but where the only copy may be, that stays said
    same('boards: being filled: wait — not over «replace nothing, copy first»', [['filling'], ['filling'], ['bare'], ['gone']],
        array_map(fn ($x) => diskstateBoard(['sit' => $x, 'fs' => 'zfs', 'filling' => true])['say'] ?? null, ['last', 'btrfs', 'bare', 'gone']));
    $n = fn (string $t): int => count(array_filter(preg_split('/(?<=[.!?])\s+/u', trim($t)) ?: []));
    foreach (array_keys(DISKSTATE_RANK) as $sit) {
        foreach ([['xfs', ''], ['zfs', ''], ['btrfs', 'S1']] as [$fs, $old]) {
            $b = diskstateBoard(['sit' => $sit, 'fs' => $fs, 'was' => $fs, 'cache' => $fs !== 'xfs', 'old' => $old]);
            foreach ($b === null ? [] : ['en', 'de', 'it', 'fr', 'es'] as $lang) {
                $say = implode(' ', array_map(fn ($k) => officeNotifyText('', "disk.stop.$k", ['name' => 'disk3', 'pool' => 'tank', 'was' => 'XFS', 'old' => 'S1'], $lang), $b['say']));
                check("boards: $sit ($fs) in $lang: at most four sentences of its own, nothing left open", $say !== '' && $n($say) <= (['shrunk' => 8, 'shrunk_zfs' => 5][$b['say'][0]] ?? 4) && !preg_match('/\{\w+\}|⟦|disk\.stop/u', $say), $n($say) . " $say");
            }
        }
    }
    same('boards: every sentence is used', [], array_values(array_diff(array_map(fn ($k) => substr($k, 10), array_values(array_filter(array_keys(langFile(OFFICE_WEB . '/lang/en.json')), fn ($k) => str_starts_with($k, 'disk.stop.')))),
        ['title', 'title_calm'], ...array_map(fn ($s) => $keys(['sit' => $s, 'id' => 'S1', 'array' => true]) ?? [], ['unknown', 'disabled', 'unbuilt', 'parity_off', 'overrun', 'exposed']), ...array_map(fn ($s) => $keys(['sit' => $s, 'fs' => 'xfs', 'id' => 'S1']) ?? [], array_keys(DISKSTATE_RANK)), ...array_map(fn ($s) => $keys(['sit' => $s, 'fs' => 'zfs', 'cache' => true, 'filling' => true]) ?? [], array_keys(DISKSTATE_RANK)),
        ...array_map(fn ($s) => $keys(['sit' => $s, 'fs' => 'zfs']) ?? [], array_keys(DISKSTATE_RANK)), ...array_map(fn ($s) => [...$keys(['sit' => $s, 'fs' => 'btrfs', 'cache' => true, 'old' => 'S1']) ?? [], ...$keys(['sit' => $s, 'fs' => 'btrfs', 'cache' => true]) ?? []], array_keys(DISKSTATE_RANK)))));
}

/**
 * What a sentence says (DISKSTATE_PARTS): one letter each, in every language — so «leave alone» and «next step» can stand apart on a page
 * without a second version of any text; and what is taken apart is, put together again, the text itself
 */
function testDiskstateParts(): void
{
    $texts = fn (string $l): array => array_filter(langFile(OFFICE_WEB . "/lang/$l.json"), fn ($k) => str_starts_with($k, 'disk.stop.') && !str_starts_with($k, 'disk.stop.title'), ARRAY_FILTER_USE_KEY);
    same('board parts: every sentence of the boards has its letters, and none too many', [],
        [...array_diff(array_map(fn ($k) => substr($k, 10), array_keys($texts('en'))), array_keys(DISKSTATE_PARTS)), ...array_diff(array_keys(DISKSTATE_PARTS), array_map(fn ($k) => substr($k, 10), array_keys($texts('en'))))]);
    $wrong = [];
    foreach (['en', 'de', 'it', 'fr', 'es'] as $l) {
        foreach ($texts($l) as $k => $text) {
            if (count(preg_split('/(?<=[.!?])\s+/u', $text) ?: []) !== strlen(DISKSTATE_PARTS[substr($k, 10)] ?? '')) {
                $wrong[] = "$l $k";
            }
        }
    }
    same('board parts: as many sentences as letters in all five languages', [], $wrong);
    // the letters say what the sentences say: a prohibition is one, a step none
    $no = $yes = [];
    foreach ($texts('de') as $k => $text) {
        foreach (preg_split('/(?<=[.!?])\s+/u', $text) ?: [] as $i => $s) {
            $forbids = preg_match('/\b(?:nicht|nichts|keine?|noch nicht)\b/iu', $s) === 1;
            if (DISKSTATE_PARTS[substr($k, 10)][$i] === 'n' ? !$forbids && !preg_match('/nur richtig|formatiert alle|löscht|Erst drücken|abziehen/u', $s) : false) {
                $no[] = "$k $i";
            }
            if (DISKSTATE_PARTS[substr($k, 10)][$i] === 'w' && preg_match('/\b(?:prüfen|zuweisen|drücken|stoppen|sichern|wegkopieren)\b/u', $s)) {
                $yes[] = "$k $i";
            }
        }
    }
    same('board parts: what is said to be left alone is a prohibition, what only explains asks for nothing', [[], []], [$no, $yes]);
    foreach (array_keys(DISKSTATE_RANK) as $sit) {
        foreach (['xfs', 'zfs', 'btrfs'] as $fs) {
            $b = diskstateBoard(['sit' => $sit, 'fs' => $fs, 'was' => $fs, 'cache' => $fs !== 'xfs', 'id' => 'S']);
            $letters = $b === null ? 's' : implode('', array_column(diskstateBoardParts($b), 1));
            check("board parts: $sit ($fs): always a next step", str_contains($letters, 's'));
        }
    }
    same('board parts: what nobody has tested: change nothing, ask', [[['diag', 's'], ['unknown', 'wns']], false], [diskstateBoardParts(diskstateBoard(['sit' => 'unknown'])), diskstateBoard(['sit' => 'unknown'])['calm']]);
}

/**
 * An array disk Unraid took out of service: which situation it is, its board — and that nobody is told so before it was recorded on a real
 * server: every situation in DISKSTATE_ARRAY_TRIED names its case in unraid.json, and that very case gives it
 */
function testDiskstateArrayDisk(): void
{
    $ok = fn (string $type, array $more = []): array => $more + ['type' => $type, 'status' => 'DISK_OK', 'device' => 'sdb', 'idSb' => 'S', 'fsStatus' => 'Mounted'];
    $all = ['parity' => $ok('Parity'), 'disk1' => $ok('Data'), 'disk2' => $ok('Data')];
    // $fresh: errors that came between two looks, or a disk that is gone · $faults: errors lately, sectors it can't read
    $is = fn (string $name, array $over, array $building = [], array $fresh = [], array $faults = []): ?string => diskstateArrayDisk($name, array_replace_recursive($all, $over), $building, $fresh, $faults);
    $off = ['status' => 'DISK_DSBL'];
    $gone = ['status' => 'DISK_NP_DSBL', 'device' => '', 'idSb' => ''];
    $p2 = ['parity2' => $ok('Parity')];
    same('array disk: disabled, its content computed; started without it; parity; more out than parity carries', ['disabled', 'disabled', 'parity_off', 'overrun', 'overrun', 'overrun'],
        [$is('disk1', ['disk1' => $off]), $is('disk1', ['disk1' => $gone]), $is('parity', ['parity' => $off]), $is('disk1', ['disk1' => $off, 'disk2' => $gone]), $is('disk1', ['disk1' => $off, 'parity' => $off]), $is('parity', ['disk1' => $off, 'parity' => $off])]);
    same('array disk: works; the empty second parity place; another state; a pool\'s; one whose content can\'t be mounted (its board is `emulated`); being rebuilt', [null, null, null, null, null, null],
        [$is('disk1', []), $is('parity2', ['parity2' => ['type' => 'Parity'] + $gone]), $is('disk1', ['disk1' => ['status' => 'DISK_WRONG']]), $is('disk1', ['disk1' => ['type' => 'Cache'] + $off]),
         $is('disk1', ['disk1' => $off + ['fsStatus' => 'Unmountable: wrong or no file system']]), $is('disk1', ['disk1' => ['status' => 'DISK_INVALID']], ['disk1' => ['what' => 'rebuild']])]);
    $half = ['disk1' => ['status' => 'DISK_INVALID', 'numErrors' => '7']];
    same('array disk: a board that sends to a rebuild only while every other disk is well: a stopped rebuild, a disabled disk, parity — whatever is wrong with the other', array_fill(0, 3, ['unknown', 'unknown', 'unknown']),
        array_map(fn (array $x): array => [$is($x[0], $x[1], [], [], ['disk2']), $is($x[0], $x[1], [], [], [$x[0] === 'parity' ? 'disk1' : 'parity']), $is($x[0], $x[1] + ['disk2' => ['status' => 'DISK_WRONG']])], [['disk1', $half], ['disk1', ['disk1' => $off]], ['parity', ['parity' => $off]]]));
    same('array disk: … its own errors, the ones that threw it out, are none of another', ['unbuilt', 'disabled'], [$is('disk1', $half, [], [], ['disk1']), $is('disk1', ['disk1' => $off], [], ['disk1'], ['disk1'])]);
    same('array disk: two parity disks, one of them out together with a data disk: not recorded — the same for both, and never «build the parity anew» beside «replace nothing»', ['unknown', 'unknown', null],
        [$is('disk1', $p2 + ['disk1' => $off, 'parity' => $off]), $is('parity', $p2 + ['disk1' => $off, 'parity' => $off]), $is('parity2', $p2 + ['disk1' => $off, 'parity' => $off])]);
    same('array disk: … two data disks out with two parity disks, both parity disks out', ['unknown', 'unknown', 'unknown'], [$is('disk1', $p2 + ['disk1' => $off, 'disk2' => $off]), $is('disk2', $p2 + ['disk1' => $off, 'disk2' => $off]), $is('parity', ['parity' => $off, 'parity2' => $off + $ok('Parity')])]);
    // green in Unraid, and errors coming
    $err = ['disk1' => ['numErrors' => '20']];
    same('array disk: errors coming, green in Unraid: only a reserve makes that harmless — disabled parity, none at all, one that carries another disk already', [null, 'exposed', 'exposed', 'exposed'],
        [$is('disk1', $err, [], ['disk1']), $is('disk1', $err + ['parity' => $off], [], ['disk1']), diskstateArrayDisk('disk1', array_diff_key(array_replace_recursive($all, $err), ['parity' => 1]), [], ['disk1']), $is('disk1', $err + ['disk2' => $gone], [], ['disk1'])]);
    same('array disk: … an old count that doesn\'t move is none, however bare the disk is', [null, null], [$is('disk1', $err + ['parity' => $off], [], [], ['disk1']), diskstateArrayDisk('disk1', array_diff_key(array_replace_recursive($all, $err), ['parity' => 1]), [], [], ['disk1'])]);
    same('array disk: … whoever is out beside it has no board of its own: first the one with the errors', ['beside', 'beside'], [$is('parity', $err + ['parity' => $off], [], ['disk1']), $is('disk2', $err + ['disk2' => $gone], [], ['disk1'])]);
    // while Unraid is building: nobody has tried it — alike for the one with the errors and the one being built
    $sync = ['disk2' => ['what' => 'rebuild']];
    $re = ['disk2' => ['status' => 'DISK_INVALID']];
    same('array disk: errors coming on one disk while another is rebuilt, or parity is built: unknown for both, never «switch the server off», never «just wait»', [['unknown', 'unknown', null], ['unknown', 'unknown', null]],
        [[$is('disk1', $err + $re, $sync, ['disk1']), $is('disk2', $err + $re, $sync, ['disk1']), $is('parity', $err + $re, $sync, ['disk1'])],
         [$is('disk1', $err, ['parity' => ['what' => 'parity']], ['disk1']), $is('parity', $err, ['parity' => ['what' => 'parity']], ['disk1']), $is('disk2', $err, ['parity' => ['what' => 'parity']], ['disk1'])]]);
    same('array disk: … an old count is no reason to alarm anybody then', [null, null], [$is('disk1', $err + $re, $sync, [], ['disk1']), $is('disk2', $err + $re, $sync, [], ['disk1'])]);
    same('array disk: … one that fails then', ['unknown', 'unknown'], [$is('disk1', ['disk1' => $off] + $re, $sync), $is('disk2', ['disk1' => $off] + $re, $sync)]);
    same('array disk: … a new disk being cleared changes nothing for the others while parity has a reserve', [null, 'unknown'], [$is('disk1', $err, ['disk2' => ['what' => 'clear']], ['disk1']), $is('disk1', $err + ['parity' => $off], ['disk2' => ['what' => 'clear']], ['disk1'])]);
    same('array: a data disk\'s place without any serial is no empty one, an empty one (DISK_NP) is — and only parity\'s second place may be DISK_NP_DSBL and empty', [true, false, false],
        [diskstateAssigned(['type' => 'Data'] + $gone), diskstateAssigned(['type' => 'Data', 'status' => 'DISK_NP'] + $gone), diskstateAssigned(['type' => 'Parity'] + $gone)]);
    $en = fn (string $k): string => officeNotifyText('', "disk.stop.$k", ['name' => 'NAME'], 'en');
    $keys = fn (string $sit): array => (function () use ($sit): array { $b = diskstateBoard(['sit' => $sit, 'id' => 'S', 'array' => true]); return [...($b['say'] ?? []), ...($b['more'] ?? [])]; })();
    same('array disk: whoever is sent to a cable switches the server off first and knows the disk; no pool\'s start rule', [['disabled', 'diag', 'hands', 'always'], ['parity_off', 'diag', 'hands', 'always'], ['overrun', 'diag', 'always'], ['exposed', 'diag', 'always']],
        array_map($keys, ['disabled', 'parity_off', 'overrun', 'exposed']));
    same('array disk: a stopped rebuild needs no hand at the disks', ['unbuilt', 'diag', 'always'], $keys('unbuilt'));
    check('array disk: disabled: no New Config, no format, no other disk; first look whether all is there, then onto a new disk, the old one kept; the same one only after the long test',
        preg_match('/^No ⟦?New Config⟧?.*Format nothing and unplug no other disk\\. First look on NAME whether everything is there.*don\'t rebuild, ask.*onto a new disk\\. Keep the old one.*same disk only if the long SMART test runs through/us', $en('disabled')) === 1, $en('disabled'));
    check('array disk: more gone than parity carries: nobody is sent to rebuild, replace, assign or format, nor to a start that would rebuild', preg_match('/Format nothing, assign or replace nothing, rebuild nothing, no ⟦?New Config⟧?\\..*switch the server off.*only when all disks are there.*announces «Data-Rebuild» for the start, don\'t start.*can be back.*switch auto start back on/us', $en('overrun')) === 1
        && !preg_match('/start the rebuild|on a new disk|will be back/', $en('overrun')), $en('overrun'));
    check('array disk: errors and no protection: the server stays on until what matters is copied away', preg_match('/^Format nothing, assign or replace nothing.*Don\'t switch the server off yet.*can still be opened\\. If so, copy away now what has no backup.*Once all is saved or nothing can be read any more.*then switch the server off/us', $en('exposed')) === 1, $en('exposed'));
    check('array disk: parity: no files on it, but no protection', str_contains($en('parity_off'), 'No files lie on parity') && str_contains($en('parity_off'), 'it protects nothing'));
    same('array disk: not recorded: unknown; recorded: itself', ['unknown', 'unknown', 'disabled'], [diskstateArrayTried('disabled', []), diskstateArrayTried(null, ['disabled' => 'x']), diskstateArrayTried('disabled', ['disabled' => 'x'])]);
    // the whole way on a real server (uso-test4, Unraid 7.4.1, 2026-12-24): it fails while written to, the array is started without it, it is rebuilt, the rebuild is stopped
    $at = function (string $case, string $name = 'disk1', array $fresh = []): array {
        $ini = diskstateIni($case);
        $building = waBuilding(parse_ini_string(diskstateFixture('unraid', $case)['var']), $ini);
        $a = waParity($ini, $building);
        return [$ini[$name]['status'], $a['works'], $a['emulated'], $a['left'], diskstateArrayDisk($name, $ini, $building, $fresh)];
    };
    same('array disk: recorded: parity carries it, and nothing more — also once the array runs without the disk and its place has no serial any more (2.0.4 said «one more»)', [
        ['DISK_OK', 1, [], 1, null], ['DISK_DSBL', 1, ['disk1'], 0, 'disabled'], ['DISK_NP_DSBL', 1, ['disk1'], 0, 'disabled'], ['DISK_INVALID', 1, ['disk1'], 0, null], ['DISK_INVALID', 1, ['disk1'], 0, 'unbuilt']],
        array_map($at, ['array-ok', 'array-disabled', 'array-without-it', 'array-rebuilding', 'array-rebuild-stopped']));
    // … then parity first, and disk1 after it: Unraid shows the dead disk green; it doesn't start the array without both; with disk1 attached again everything was back
    same('array disk: recorded: parity out: the files are untouched, nothing protects them; then a dead disk that stays DISK_OK; the array that doesn\'t start; started again without parity', [
        ['DISK_DSBL', 0, [], 0, 'parity_off'], ['DISK_OK', 0, [], 0, null], ['DISK_OK', 0, [], 0, 'exposed'], ['DISK_NP_MISSING', 0, ['disk1'], 0, 'overrun'], ['DISK_OK', 0, [], null, null]],
        [$at('array-parity-out', 'parity'), $at('array-parity-out'), $at('array-two-out', 'disk1', ['disk1']), $at('array-too-many'), $at('array-without-parity')]);
    $wrong = [];
    foreach (DISKSTATE_ARRAY_TRIED as $sit => $case) {
        $is = array_map(fn ($n) => $at($case, (string) $n, $case === 'array-two-out' ? ['disk1'] : [])[4], array_keys(array_filter(diskstateIni($case), fn ($d) => isset($d['status']))));
        if (!in_array($sit, $is, true)) {
            $wrong[$sit] = $is;
        }
    }
    same('array disk: whatever he knows was recorded, and the recording gives it', [], $wrong);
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
    same('array: the empty second place is no parity disk that fails to protect', [2, 1], (fn ($x) => [$x['slots'], $x['assigned']])($a([])));
    same('array: no parity disk', [0, 0, null, [], []], $sum(['parity' => ['device' => '', 'id' => '', 'idSb' => '', 'status' => 'DISK_NP_DSBL']]));
}

/** «Where is what»: a pool's reserve is what is left, not how it was built — and what can't be known is said so */
function testWherePoolReserve(): void
{
    $tmp = sys_get_temp_dir() . '/office-tests-wherepool-' . getmypid();
    @mkdir($tmp, 0700, true);
    file_put_contents("$tmp/zpool", "#!/bin/sh\n[ -s '$tmp/status.json' ] && cat '$tmp/status.json'\n");
    chmod("$tmp/zpool", 0755);
    $asked = [];
    $btrfs = function (string $case, array $disks = []) use ($tmp, &$asked): array {
        diskstateSys("$tmp/sys", $case);
        $p = array_column(waPoolRedundancy($disks, [['fs' => 'btrfs', 'mount' => '/mnt/tank', 'source' => '/dev/dm-0'], ['fs' => 'btrfs', 'mount' => '/mnt/disk9', 'source' => '/dev/dm-0']], "$tmp/sys", '/bin/false',
            function (string $mount) use ($tmp, &$asked): ?array { $asked[] = $mount; return diskstateBtrfsRead((string) file_get_contents("$tmp/sys.json")); }), null, 'name');
        same("where: $case: the array's btrfs disk is no pool", false, isset($p['disk9']));
        return [$p['tank']['tolerates'], $p['tank']['plan'], $p['tank']['devices'], array_map(fn ($o) => array_diff_key($o, ['class' => 1]), $p['tank']['out'])] + (isset($p['tank']['unread']) ? [4 => $p['tank']['unread']] : []);
    };
    $ini = watchDisksIni(['tank' => ['fsType' => 'btrfs']]);
    same('where: a btrfs mirror whose one half died while in use: not «one may fail» — not known, and which one', [null, 1, 2, [['name' => 'tank2', 'state' => 'BEHIND']]], $btrfs('live-dead', $ini));
    same('where: … asked once, by its mount', ['/mnt/tank'], $asked);
    $asked = [];
    same('where: … asleep: not asked, and said so', [[null, 1, 2, [], 'asleep'], []], (function () use ($btrfs, $ini, &$asked): array { $r = $btrfs('live-dead', array_replace_recursive($ini, ['tank2' => ['spundown' => '1']])); ksort($r); return [array_values($r), $asked]; })());
    same('where: a mirror Unraid went on with as «single»: nothing may fail', [0, 0, 1, []], $btrfs('unraid-went-on-with-one', $ini));
    same('where: one missing of a «raid1»: built for one, none left', [0, 1, 2, [['name' => '', 'nr' => 2, 'state' => 'MISSING']]], $btrfs('missing', $ini));
    same('where: … and «single» chunks written since: nothing may fail', [0, 0, 2], array_slice($btrfs('missing-written', $ini), 0, 3));
    same('where: … its place empty: that one', [['name' => 'tank2', 'state' => 'MISSING']], $btrfs('missing', array_replace_recursive($ini, ['tank2' => ['device' => '', 'id' => '', 'idSb' => '']]))[3]);
    // ZFS: a device that is gone is never called by the letter it had — another disk has it now
    $zfs = function (?array $pools, array $disks) use ($tmp): array {
        file_put_contents("$tmp/status.json", $pools === null ? '' : json_encode(['pools' => $pools]));
        return waPoolRedundancy($disks, [], "$tmp/none", "$tmp/zpool");
    };
    $moved = watchDisksIni(['tank2' => ['id' => 'OTHER', 'idSb' => 'OTHER', 'device' => 'sdz', 'deviceSb' => 'sdz1'], 'disk1' => ['device' => 'sdi', 'deviceSb' => 'md1p1']]);
    $out = $zfs(watchDisksPool('import-missing'), $moved)[0]['out'];
    same('where: a ZFS device that is gone: its old letter only as «was called»', ['name' => '', 'former' => 'sdi1', 'class' => 'data', 'state' => 'UNAVAIL'], $out[0]);
    same('where: one that is there and failed: by Unraid\'s name', ['name' => 'tank2', 'class' => 'data', 'state' => 'FAULTED'], $zfs(watchDisksPool('data-dead'), watchDisksIni())[0]['out'][0]);
    $btrfs('three-live-back', $ini);
    $known = fn (array $k): mixed => array_column(waPoolRedundancy($ini, [['fs' => 'btrfs', 'mount' => '/mnt/tank', 'source' => '/dev/dm-0']], "$tmp/sys", '/bin/false', fn () => diskstateBtrfsRead(diskstateStats('three-live-back')), $k), 'tolerates', 'name')['tank'];
    same('where: failed writes of long ago: not known — until the Night Watchman saw a scrub that found nothing', [null, 1], [$known([]), $known(['clean' => ['6b853aef-85e1-43bc-ac5d-02cab94b6436:3' => 2]])]);
    $silent = waPoolRedundancy($ini, [['fs' => 'btrfs', 'mount' => '/mnt/tank', 'source' => '/dev/dm-0']], "$tmp/sys", '/bin/false', fn () => null);
    same('where: btrfs gives no answer: the same', [null, true, []], (fn ($p) => [$p['tolerates'], $p['unread'] ?? false, $p['out']])(array_column($silent, null, 'name')['tank']));
    same('where: ZFS gives no answer: the pool is there, not checked', [['tank', null, true, []]], array_map(fn ($p) => [$p['name'], $p['tolerates'], $p['unread'] ?? false, $p['out']], $zfs(null, watchDisksIni())));
    hardeningRm($tmp);
}

/**
 * A server for the Night Watchman's disks: round($ini, $now, $zpool, …) looks and compares. $scrub: the record of the last btrfs
 * scrub; $engine: the backup engine's list of what was ever mounted here.
 */
final class WatchDisks
{
    public array $book = [];
    public array $st = [];
    public array $asked = [];           // what the stand-in zpool and btrfs were asked
    public ?array $engine = null;

    public function __construct(public string $tmp)
    {
        @mkdir("$tmp/sys", 0700, true);
        @mkdir("$tmp/engine/state", 0700, true);
        foreach (['zpool' => 'if [ "$1" = list ]; then echo cache; echo tank; exit 0; fi; [ -s %s/status.json ] && cat %s/status.json', 'btrfs' => 'cat %s/sys.json 2>/dev/null'] as $bin => $sh) {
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
        file_put_contents("{$this->tmp}/engine/state/disks-seen.json", json_encode(['v' => 1, 'disks' => $this->engine ?? new stdClass()]));
        @unlink("{$this->tmp}/asked");
        $paths = ['disk_state' => true, 'var_ini' => "{$this->tmp}/var.ini", 'disks_ini' => "{$this->tmp}/disks.ini", 'zpool' => "{$this->tmp}/zpool", 'btrfs' => "{$this->tmp}/btrfs",
                  'sys_btrfs' => "{$this->tmp}/sys", 'btrfs_scrubs' => "{$this->tmp}/scrubs", 'engine' => "{$this->tmp}/engine", 'devs_ini' => "{$this->tmp}/devs.ini", 'sys_block' => "{$this->tmp}/block"];
        $look = diskLook($paths, diskLookMem($this->st['disks'] ?? null), $now);
        $this->asked = is_file("{$this->tmp}/asked") ? file("{$this->tmp}/asked", FILE_IGNORE_NEW_LINES) : [];
        return [watchmanDisksCompare($this->book, $this->st, $look, $now, $fresh), $this->open()];
    }

    /** The btrfs of a case from now on, and the last scrub's record (null: none), begun at $at */
    public function btrfs(string $case, ?string $scrub = null, int $at = 0, array $over = []): string
    {
        $uuid = diskstateSys("{$this->tmp}/sys", $case, $over);
        @mkdir("{$this->tmp}/scrubs", 0700, true);
        file_put_contents("{$this->tmp}/scrubs/scrub.status.$uuid", $scrub === null ? '' : preg_replace('/t_start:\d+/', "t_start:$at", diskstateFixture('btrfs-scrub', $scrub)));
        return $uuid;
    }

    /** What the kernel calls its encrypted devices ($dir: its /sys/class/block): dm-1 => md2p1 */
    public static function mapper(string $dir, array $names): void
    {
        foreach ($names as $dev => $name) {
            @mkdir("$dir/$dev/dm", 0700, true);
            file_put_contents("$dir/$dev/dm/name", "$name\n");
        }
    }

    /** Everything open is answered on his page */
    public function answer(int $t): void
    {
        foreach ($this->book as $i => $e) {
            $this->book[$i]['noted'] ??= $t;
        }
    }

    public function open(): array
    {
        return array_values(array_map(fn ($e) => watchmanEntryVariant($e) . (!empty($e['important']) ? '!' : ''), array_filter($this->book, 'watchmanOpen')));
    }

    public function last(): array
    {
        return $this->book[array_key_last($this->book)];
    }

    /** An entry and its board as a notification says them */
    public function words(string $lang = 'en', ?array $e = null): string
    {
        $e ??= $this->last();
        return officeNotifyText('watchman', watchmanEntryKey($e), ['n' => 1] + watchmanText($e, $lang), $lang) . ' ' . watchmanDisksStop($e, $lang);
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

const WATCH_DISK_GONE = ['device' => '', 'id' => '', 'idSb' => '', 'status' => 'DISK_NP', 'deviceSb' => ''];

/** An unmountable disk in his rounds: told once, with its board; a line, later a word, when most often it is the user's own doing */
function testWatchmanDisksUnmount(): void
{
    $now = strtotime('2026-12-24 12:00:00');
    $day = 86400;
    $w = new WatchDisks($tmp = sys_get_temp_dir() . '/office-tests-watchdisks-' . getmypid());
    // a new disk: assigned, unmountable; a quiet line after ten minutes, over once it is formatted
    same('watch disks: a disk nobody ever saw, where nothing ran: nothing at first', [[], []], $w->round(diskstateIni('new-blank'), $now));
    same('watch disks: … ten minutes later a quiet line', [['hw_unmount'], ['hw_unmount_unsure']], $w->round(diskstateIni('new-blank'), $now + 600));
    same('watch disks: … formatted: over', [[], [], 'healed'], [...$w->round(diskstateIni('xfs-ok'), $now + 900), $w->last()['by']]);
    // its superblock destroyed
    same('watch disks: it ran, and can\'t be mounted any more: told at the first look', [['hw_unmount'], ['hw_unmount_lost!']], $w->round(diskstateIni('xfs-sb-gone'), $now + 2400));
    same('watch disks: … once', [[], ['hw_unmount_lost!']], $w->round(diskstateIni('xfs-sb-gone'), $now + 2700));
    // Dr. Hippocrash's disk file knows it: his card first — the board's check in maintenance mode may be the wrong step when the table is gone
    $file = hardeningTmp('watch-filed') . '/file.json';
    file_put_contents($file, json_encode(['disks' => [$w->last()['p']['id'] => ['table' => ['label' => 'gpt']]]]));
    $first = fn (array $e, string $f, bool $hired): string => watchmanDisksFiled($e, 'en', $f, $hired);
    same('watch disks: … in Dr. Hippocrash\'s file: his card named first; not hired, no such disk in it, another kind of trouble: no word of it', [true, '', '', ''],
        [str_contains($first($w->last(), $file, true), "is in Dr. Hippocrash's disk record"), $first($w->last(), $file, false), $first($w->last(), "$file.none", true), $first(array_replace_recursive($w->last(), ['p' => ['sit' => 'locked']]), $file, true)]);
    hardeningRm(dirname($file));
    same('watch disks: … the array stops, starts, in maintenance mode, formats: nothing new, nothing over', array_fill(0, 4, [[], ['hw_unmount_lost!']]),
        [$w->round(diskstateIni('good-stopped'), $now + 3000, [], ['fsState' => 'Stopped', 'mdState' => 'STOPPED']), $w->round(diskstateIni('xfs-sb-gone', ['fsStatus' => '-']), $now + 3100, [], ['fsState' => 'Starting']),
         $w->round(diskstateIni('maint'), $now + 3200, [], ['startMode' => 'Maintenance']), $w->round(diskstateIni('xfs-sb-gone', ['fsStatus' => 'Formatting']), $now + 3300, [], ['fsState' => 'Formatting'])]);
    foreach (['de', 'en', 'it', 'fr', 'es'] as $lang) {
        $text = $w->words($lang);
        check("watch disks: its words and its board in $lang, nothing left open", str_contains($text, 'uso204v') && str_contains($text, 'XFS') && !preg_match('/\{\w+\}|disk\.stop/', $text) && strlen($text) > 300, $text);
    }
    check('watch disks: an alert: one click from gone', watchmanDisksAlert([$w->last()]));
    same('watch disks: the page gets the sentences by their keys, only while it is open', [['calm' => false, 'say' => ['lost', 'check', 'emptied'], 'more' => ['diag', 'zero', 'format', 'always'], 'parts' => ['lost' => 'nn', 'check' => 's', 'emptied' => 'n']], null],
        [watchmanDisksBoard($w->last()), watchmanDisksBoard(['noted' => 1] + $w->last())]);
    foreach (DISKSTATE_RANK as $sit => $_) {            // every situation has its words
        check("watch disks: words for $sit", officeNotifyText('watchman', "entry.hw_unmount_$sit") . officeNotifyText('watchman', "entry.hw_member_$sit") !== '');
    }
    // its disk vanishes altogether at the next start (recorded): Unraid clears its serial — that is not «over»
    same('watch disks: the disk itself gone, the pool still there: the entry stays open', [[], ['hw_unmount_lost!']], $w->round(diskstateIni('missing-started'), $now + 3600));
    same('watch disks: … the pool taken out of Unraid: over', [[], []], $w->round(array_diff_key(diskstateIni('missing-started'), ['uso204v' => 1]), $now + 3900));

    // the user changes the type: a line at once, told after ten minutes, over when it is formatted
    $w2 = new WatchDisks("$tmp/2");
    $w2->round(diskstateIni('formatted'), $now);
    same('watch disks: another type chosen: a quiet line', [['hw_unmount'], ['hw_unmount_retyped']], $w2->round(diskstateIni('retyped'), $now + 300));
    same('watch disks: … ten minutes later it is told', [[], ['hw_unmount_retyped!']], $w2->round(diskstateIni('retyped'), $now + 900));
    same('watch disks: … and formatted: over by itself', [[], [], 'healed'], [...$w2->round(diskstateIni('xfs-ok'), $now + 1200), $w2->last()['by']]);
    $crypt = ['fsType' => 'luks:xfs', 'fsStatus' => 'Unmountable: Volume not encrypted'];
    same('watch disks: the user encrypts it: his own doing, no alarm', [['hw_unmount'], ['hw_unmount_retyped']], $w2->round(diskstateIni('xfs-sb-gone', $crypt), $now + 1500));
    check('watch disks: … and the way back names the type as it was, encrypted or not', str_contains($w2->words('en'), 'set the type back to XFS and') && !watchmanDisksAlert([['p' => ['sit' => 'retyped'] + $w2->last()['p']] + $w2->last()]));
    $w2b = new WatchDisks("$tmp/2b");
    $w2b->round(diskstateIni('xfs-ok', ['fsType' => 'luks:xfs']), $now);
    $w2b->round(diskstateIni('xfs-sb-gone', ['fsType' => 'xfs']), $now + 300);
    check('watch disks: … from encrypted: «XFS, encrypted», not «XFS»', str_contains($w2b->words('en'), 'set the type back to XFS, encrypted') && str_contains($w2b->words('de'), 'XFS, verschlüsselt'), $w2b->words('en'));
    same('watch disks: another disk there, its key missing: a quiet line, the open entry becomes its', [[], ['hw_unmount_locked']], (function () use ($w2b, $now): array {
        $w2b->book[array_key_last($w2b->book)]['important'] = false;
        return $w2b->round(diskstateIni('xfs-sb-gone', ['fsType' => 'luks:xfs', 'luksState' => '2', 'id' => 'K', 'idSb' => 'K']), $now + 600);
    })());

    // broken, told; the user tries another type and takes it back: as bad as it was before, no second telling
    $w2c = new WatchDisks("$tmp/2c");
    $w2c->round(diskstateIni('xfs-ok'), $now);
    $w2c->round(diskstateIni('xfs-sb-gone'), $now + 300);
    $w2c->book[array_key_last($w2c->book)]['told'] = $now + 310;
    same('watch disks: broken, another type tried and taken back: one entry, told once', [[[], ['hw_unmount_retyped!']], [[], ['hw_unmount_lost!']], $now + 310],
        [$w2c->round(diskstateIni('xfs-sb-gone', ['fsType' => 'btrfs']), $now + 1200), $w2c->round(diskstateIni('xfs-sb-gone'), $now + 1500), $w2c->last()['told'] ?? null]);

    // a data disk fails, its emulated content can't be mounted, the user rebuilds it all the same: the new disk holds the old one's data
    $w3 = new WatchDisks("$tmp/3");
    $bad = 'Unmountable: wrong or no file system';
    $old = watchDisksIni()['disk1']['idSb'];
    $w3->round(watchDisksIni(), $now);
    same('watch disks: an emulated array disk that can\'t be mounted', [['hw_unmount'], ['hw_unmount_emulated!']],
        $w3->round(watchDisksIni(['disk1' => ['fsStatus' => $bad, 'device' => '', 'id' => '', 'idSb' => $old, 'status' => 'DISK_NP_DSBL']]), $now + 300));
    $new = ['disk1' => ['fsStatus' => $bad, 'device' => 'sdq', 'id' => 'NEW-DISK', 'idSb' => 'NEW-DISK']];
    same('watch disks: … being rebuilt onto a new one', [[], ['hw_unmount_emulated!']], $w3->round(watchDisksIni(array_replace_recursive($new, ['disk1' => ['status' => 'DISK_INVALID']])), $now + 600));
    same('watch disks: … rebuilt: the new disk is not «new»: a disk ran at this place', [[], ['hw_unmount_lost_place!']], $w3->round(watchDisksIni($new), $now + 900));
    check('watch disks: … and nothing says that formatting is right for a new disk', str_contains($w3->words(), "Don't format disk1") && str_contains($w3->words(), 'A new disk isn\'t empty either'), $w3->words());
    // hired while it is emulated: he never saw it mounted, and still knows after the rebuild that the new one holds its data
    $w3b = new WatchDisks("$tmp/3b");
    $w3b->round(watchDisksIni(['disk1' => ['fsStatus' => $bad, 'device' => '', 'id' => '', 'idSb' => $old, 'status' => 'DISK_NP_DSBL']]), $now);
    same('watch disks: his first look at an emulated one, then rebuilt: not «new» either', [[], ['hw_unmount_lost_place!']], $w3b->round(watchDisksIni($new), $now + 900));
    // the same at his very first look (the update): what else knows that something ran there
    foreach (['the engine saw it mounted' => [['disk1' => ['ids' => [], 'by' => 'mounted']], watchDisksIni($new), 'hw_unmount_lost_place!'],
              'the engine never saw it mounted' => [['disk1' => ['ids' => [], 'by' => 'status']], watchDisksIni($new), null],
              'Unraid knows a file system of the pool' => [null, array_diff_key(watchDisksIni(['tank' => ['fsStatus' => $bad]]), ['disk1' => 1]), 'hw_unmount_lost_place!']] as $what => [$engine, $ini, $want]) {
        $x = new WatchDisks("$tmp/first" . crc32($what));
        $x->engine = $engine;
        same("watch disks: his first look, $what", $want === null ? [] : [$want], $x->round($ini, $now)[1]);
        same("watch disks: … and the next one says the same", $want === null ? [] : [$want], $x->round($ini, $now + 300)[1]);
    }
    // a pool that was another one once: the last file system there counts, and by its place nobody is sent back to an old type
    $w4 = new WatchDisks("$tmp/4");
    $w4->round(watchDisksIni(['tank' => ['id' => 'OLD', 'idSb' => 'OLD', 'fsType' => 'btrfs']]), $now);
    $w4->round(watchDisksIni(), $now + $day);
    same('watch disks: its first disk dies, the pool can\'t be mounted: told, as what it was last', [['hw_unmount'], ['hw_unmount_lost_place!'], 'zfs'],
        [...$w4->round(watchDisksIni(['tank' => ['fsStatus' => $bad] + WATCH_DISK_GONE]), $now + $day + 300), $w4->last()['p']['was']]);
    check('watch disks: … ZFS: see that all disks are there, no repair commands, no check that doesn\'t exist', str_contains($w4->words(), 'whether all disks of tank are there') && !str_contains($w4->words(), 'The next step is a check'), $w4->words());
    // a place given up and taken anew has no history
    $w5 = new WatchDisks("$tmp/5");
    $w5->round(watchDisksIni(), $now);
    $w5->round(watchDisksIni(['disk1' => ['fsStatus' => '-'] + WATCH_DISK_GONE]), $now + 300);
    same('watch disks: a slot that stood empty, then a new disk: nothing ran there', [[], []], $w5->round(watchDisksIni($new), $now + 600));
    hardeningRm($tmp);
}

/**
 * Two states of one pool (the second review, both reviewers): the disk that is missing may just as well be the one with the newer files. He
 * never says which is the old one, sends nobody to assign or replace then, and says `split` as soon as it may be so.
 */
function testWatchmanDisksStates(): void
{
    $now = strtotime('2026-12-24 12:00:00');
    $tmp = sys_get_temp_dir() . '/office-tests-watchstates-' . getmypid();
    $u = '6b853aef-85e1-43bc-ac5d-02cab94b6436';
    $ini = fn (array $o = []): array => watchDisksIni(array_replace_recursive(['tank' => ['fsType' => 'btrfs', 'uuid' => $u]], $o));
    $bad = ['fsStatus' => 'Unmountable: wrong or no file system'];
    $dev = fn (string $n, string $d): string => "[\"dev1\"]\nid=\"SERIAL-$n\"\ndevice=\"$d\"\n";
    $a = array_diff_key($ini(), ['tank2' => 1]);                                                            // Unraid goes on with A (tank)
    $bOnly = array_diff_key($ini(['tank' => ['id' => 'SERIAL-tank2', 'idSb' => 'SERIAL-tank2', 'device' => 'sdi', 'deviceSb' => 'sdi1']]), ['tank2' => 1]);     // … with B (tank2)
    $gone = $ini(['tank2' => WATCH_DISK_GONE]);
    $one = fn (int $devid, int $gen): array => ['generation' => (string) $gen, 'stats/1' => ['devid' => $devid, 'device' => $devid === 2 ? '/dev/sdi1' : '/dev/sdh1']];
    $sits = fn (WatchDisks $w): array => array_map(fn ($e) => $e['p']['sit'], array_values(array_filter($w->book, 'watchmanOpen')));
    $board = fn (WatchDisks $w): array => array_map(fn ($e) => watchmanDisksBoard($e)['say'][0] ?? null, array_values(array_filter($w->book, 'watchmanOpen')));

    // A fails while in use, B goes on alone for days; at the next start A is back and B is missing: Unraid goes on with A, the older state
    $w = new WatchDisks("$tmp/8");
    $w->btrfs('ok', null, 0, ['generation' => '400']);
    $w->round($ini(), $now);
    $w->btrfs('ok', null, 0, ['generation' => '900', 'stats/1' => ['write_io_errs' => 5000]]);
    $w->round($ini(), $now + 300);
    $w->btrfs('unraid-went-on-with-one', null, 0, ['generation' => '410']);
    same('states: the half that had failed runs alone, the other is missing: may be the old state, an alert', [['errors', 'split'], ['split'], true, 'tank2'],
        [(function () use ($w, $a, $now, $sits): array { $w->round($a, $now + 86400); return $sits($w); })(), array_values(array_filter($board($w))), watchmanDisksAlert([$w->last()]), $w->last()['p']['name']]);
    check('states: … nobody is told to erase, assign or replace, nor which one is old', str_contains($w->words(), 'write nothing more to tank') && str_contains($w->words(), 'Keep all disks') && !str_contains($w->words(), 'tank2'), $w->words());
    foreach (['de', 'en', 'it', 'fr', 'es'] as $lang) {
        check("states: … its words in $lang", str_contains($w->words($lang), 'tank') && !preg_match('/\{\w+\}|disk\.stop|entry\./', $w->words($lang)) && strlen($w->words($lang)) > 300, $w->words($lang));
    }
    $w->btrfs('unraid-went-on-with-one', null, 0, ['generation' => '5000']);
    same('states: … weeks later its generation has overtaken the other: still so', ['errors', 'split'], (function () use ($w, $a, $now, $sits): array { $w->round($a, $now + 20 * 86400); return $sits($w); })());
    $w->answer($now + 20 * 86400 + 60);
    $w->round($a, $now + 20 * 86400 + 300);
    $w->round($a, $now + 20 * 86400 + 600);
    same('states: … the user answers: what runs counts from now on, quiet', [[], ['SERIAL-tank2'], 5000], [$sits($w), $w->st['disks']['built']["btrfs:$u"]['old'], $w->st['disks']['gens']["btrfs:$u"]]);

    // the same without any generation to go by, and the newer half back in the end
    $w = new WatchDisks("$tmp/8b");
    $w->btrfs('ok');
    $w->round($ini(), $now);
    $w->btrfs('ok', null, 0, ['stats/1' => ['write_io_errs' => 5000]]);
    $w->round($ini(), $now + 300);
    $w->btrfs('unraid-went-on-with-one');
    $w->round($a, $now + 600);
    same('states: … by what he remembers alone', ['errors', 'split'], $sits($w));
    $w->btrfs('unraid-went-on-with-one', null, 0, $one(2, 0));
    $w->round($bOnly, $now + 900);
    same('states: … the other half runs again: that is over, and the pool has one disk', ['errors', 'shrunk'], $sits($w));

    // recorded on 7.4.1: B missing at the start, Unraid goes on with A for weeks; then A is gone and B is assigned: B's state of then runs, A isn't even connected
    foreach (['its generation fell' => [42, 12], 'nothing but his memory' => [0, 0]] as $what => [$g1, $g2]) {
        $w = new WatchDisks("$tmp/z1" . crc32($what));
        $w->btrfs('ok', null, 0, ['generation' => (string) min(10, $g1)]);
        $w->round($ini(), $now);
        $w->btrfs('unraid-went-on-with-one', null, 0, ['generation' => (string) $g1]);
        $w->round($a, $now + 300);
        $w->btrfs('unraid-old-half-mounted', null, 0, ['generation' => (string) $g2]);
        $w->round($ini(['tank' => WATCH_DISK_GONE]), $now + 86400);
        same("states: the half that was left out runs, the other isn't connected ($what): never «missing», never «a new one in its place»", ['split'], $sits($w));
        $w->btrfs('unraid-went-on-with-one', null, 0, $one(2, $g2));
        $w->round($bOnly, $now + 90000);
        same("states: … and Unraid goes on with it alone ($what): never «don't connect the other again»", ['split'], $sits($w));
    }
    // nobody saw anything fail (he was away meanwhile): the number alone says it
    $w = new WatchDisks("$tmp/gen");
    $w->btrfs('ok', null, 0, ['generation' => '900']);
    $w->round($ini(), $now);
    $w->btrfs('unraid-went-on-with-one', null, 0, ['generation' => '410']);
    $w->round($a, $now + 86400);
    same('states: both had been well, one runs alone with a smaller generation: may be the old state', [['split'], 'tank2'], [$sits($w), $w->last()['p']['name']]);
    $w = new WatchDisks("$tmp/gen2");
    $w->btrfs('ok', null, 0, ['generation' => '900']);
    $w->round($ini(), $now);
    $w->btrfs('ok', null, 0, ['generation' => '410']);
    $w->round($ini(), $now + 86400);
    same('states: … even with both there', ['split'], $sits($w));
    // … A connected, but not part of what runs (recorded)
    $w = new WatchDisks("$tmp/rec");
    $w->btrfs('ok');
    $w->round($ini(), $now);
    $w->btrfs('unraid-went-on-with-one');
    $w->round($a, $now + 300);
    $w->btrfs('unraid-old-half-mounted');
    $w->round($ini(), $now + 600);
    same('states: … A connected, not part of what runs', [['split'], ['split'], []], [$sits($w), $board($w), $w->st['disks']['away']]);
    $w->btrfs('unraid-went-on-with-one');
    $w->round($a, $now + 900);
    same('states: … A runs again: over, the pool has one disk', ['shrunk'], $sits($w));

    // B left at a start, was emptied and assigned again: a member like any other
    $w = new WatchDisks("$tmp/1");
    $w->btrfs('ok');
    $w->round($ini(), $now);
    $w->btrfs('unraid-went-on-with-one');
    $w->round($a, $now + 300);
    same('states: who left is remembered', ['SERIAL-tank2'], $w->st['disks']['built']["btrfs:$u"]['old']);
    $w->btrfs('ok');
    $w->round($ini(), $now + 86400);
    [$st, $book] = [$w->st, $w->book];
    same('states: … a member again: no longer', [[], []], [$sits($w), $w->st['disks']['built']["btrfs:$u"]['old']]);
    $w->round($ini(['tank' => $bad]), $now + 90000);
    same('states: … later the pool can\'t be mounted for another reason: none of its disks is «in the way»', [['lost'], null], [$sits($w), $w->last()['p']['old'] ?? null]);
    $w = new WatchDisks("$tmp/2");
    [$w->st, $w->book] = [$st, $book];
    $w->btrfs('unraid-went-on-with-one', null, 0, $one(2, 0));
    $w->round($bOnly, $now + 90000);
    file_put_contents("$tmp/2/devs.ini", $dev('tank', 'sdh'));
    $w->round(array_replace_recursive($bOnly, ['tank' => $bad]), $now + 93600);
    same('states: … then A leaves and is connected again: only A once belonged to it, not B, which holds the pool', ['SERIAL-tank', ['lost', 'old'], ['diag', 'format', 'always']],
        [$w->last()['p']['old'], ...array_slice(array_values(watchmanDisksBoard($w->last())), 1, 2)]);
    check('states: … keep all, nothing taken off, nothing formatted', str_contains($w->words(), "Don't format tank") && str_contains($w->words(), 'On SERIAL-tank there may still be another state of tank') && str_contains($w->words(), 'keep all disks') && !str_contains($w->words(), 'take it off'), $w->words());
    $w = new WatchDisks("$tmp/3");
    [$w->st, $w->book] = [$st, $book];
    $w->btrfs('unraid-old-half-mounted', null, 0, ['generation' => '99999']);
    $w->round($ini(), $now + 90000);
    same('states: … or btrfs runs on B, newer than ever, without A, which is connected: not clear, and B isn\'t called old', ['split'], $sits($w));

    // the disk that left once takes the other's place (a replace): newer than ever, so no old state
    $w = new WatchDisks("$tmp/rep");
    $w->btrfs('ok', null, 0, ['generation' => '10']);
    $w->round($ini(), $now);
    $w->btrfs('unraid-went-on-with-one', null, 0, ['generation' => '400']);
    $w->round($a, $now + 300);
    $w->answer($now + 400);
    $w->round($a, $now + 600);
    $w->btrfs('unraid-went-on-with-one', null, 0, ['generation' => '450', 'stats/1' => ['device' => '/dev/sdi1']]);
    same('states: a disk that once left it takes the place of the one it runs on, newer than ever: nothing said', [[], []], $w->round($bOnly, $now + 900));

    // three disks: two run with a smaller generation, the third is connected and not part of it
    $w = new WatchDisks("$tmp/4");
    $three = $ini(['tank3' => ['name' => 'tank3', 'device' => 'sdj', 'deviceSb' => 'sdj1', 'id' => 'SERIAL-tank3', 'idSb' => 'SERIAL-tank3', 'type' => 'Cache', 'status' => 'DISK_OK', 'rotational' => '1', 'spundown' => '0']]);
    $w->btrfs('three-live-back', null, 0, ['generation' => '500', 'stats/3' => ['write_io_errs' => 0]]);
    $w->round($three, $now);
    $w->btrfs('three-live-back', null, 0, ['generation' => '400', 'stats/3' => ['write_io_errs' => 0, 'device' => 'devid:3']]);
    $w->round($three, $now + 300);
    same('states: three disks, two run with a smaller generation: not clear', [['split'], 'tank3'], [$sits($w), $w->last()['p']['name']]);

    // a power cut costs a transaction or two
    $w = new WatchDisks("$tmp/7");
    $w->btrfs('ok', null, 0, ['generation' => '42']);
    $w->round($ini(), $now);
    $w->btrfs('ok', null, 0, ['generation' => '41']);
    same('states: a power cut: one generation less, nothing said', [[], []], $w->round($ini(), $now + 300));
    $w->btrfs('unraid-went-on-with-one', null, 0, ['generation' => '40']);
    $w->round($a, $now + 600);
    same('states: … and a disk that left at the same time: that, not «an old state»', ['shrunk'], $sits($w));

    // the user made the pool smaller and gave the disk another place
    $w = new WatchDisks("$tmp/z3");
    $w->btrfs('ok');
    $w->round($ini(), $now);
    $w->btrfs('unraid-went-on-with-one');
    same('states: the disk that left has another place in Unraid by now: nothing told', [[], []], $w->round(array_replace_recursive($a, ['disk1' => ['id' => 'SERIAL-tank2', 'idSb' => 'SERIAL-tank2']]), $now + 300));
    same('states: … nor when it is free again', [[], []], $w->round($a, $now + 600));

    // his first look (the update): a member is missing, both places taken, both disks there — one isn't part of what runs
    $w = new WatchDisks("$tmp/z5");
    $w->btrfs('unraid-old-half-mounted');
    $w->round($ini(), $now);
    same('states: his first look, a disk in its place and not part of what runs: not clear, never «assign a new one to its place»', [['split'], 'tank'], [$sits($w), $w->last()['p']['name']]);
    $w = new WatchDisks("$tmp/z5b");
    $w->btrfs('missing');
    $w->round($gone, $now);
    same('states: … its place empty: missing', ['btrfs'], $sits($w));

    // a disk that was replaced holds a state of the pool as well
    $w = new WatchDisks("$tmp/z6");
    $w->btrfs('ok');
    $w->round($ini(), $now);
    $w->round($new = $ini(['tank2' => ['id' => 'NEW', 'idSb' => 'NEW']]), $now + 300);
    file_put_contents("$tmp/z6/devs.ini", $dev('tank2', 'sdx'));
    $w->round(array_replace_recursive($new, ['tank' => $bad]), $now + 600);
    same('states: a replaced disk connected again, the pool can\'t be mounted: named', 'SERIAL-tank2', $w->last()['p']['old'] ?? null);
    $w->round(array_replace_recursive($new, ['tank' => $bad, 'disk1' => ['id' => 'SERIAL-tank2', 'idSb' => 'SERIAL-tank2']]), $now + 900);
    same('states: … in another place by now: emptied for it, not named', null, $w->last()['p']['old'] ?? null);

    // assigned and green in Unraid, and not in the file system: a replace btrfs gave up, a device it wouldn't add (both recorded on 7.4.1)
    $w = new WatchDisks("$tmp/z4");
    $w->btrfs('ok');
    $w->round($ini(), $now);
    $w->btrfs('unraid-replace-gave-up');
    same('states: a replace that btrfs gave up: Unraid shows green, he says that the new disk isn\'t in it', [['hw_member'], ['hw_member_idle!'], 'tank2', 'NEW', 0, false, ['idle']],
        [...$w->round($new, $now + 300), $w->last()['p']['name'], $w->last()['p']['id'], $w->last()['p']['left'], watchmanDisksAlert([$w->last()]), watchmanDisksBoard($w->last())['say']]);
    $w = new WatchDisks("$tmp/z4b");
    $w->btrfs('ok');
    $w->round($ini(), $now);
    $w->btrfs('unraid-went-on-with-one');
    $w->round($a, $now + 300);
    $w->answer($now + 400);
    $w->round($a, $now + 600);
    same('states: a new disk assigned, just being added, perhaps: nothing yet', [[], []], $w->round($new, $now + 900));
    same('states: … ten minutes later still not in the file system: told, though the smaller pool was answered', [['hw_member'], ['hw_member_idle!']], $w->round($new, $now + 1600));
    $w->btrfs('ok');
    same('states: … in it: over', [[], []], $w->round($new, $now + 1900));

    // the same with a ZFS mirror: by its transaction, and by what he remembers
    $real = function (string $case, int $txg, string $state = '', string $dev = 'sdh1'): array {
        $p = json_decode(str_replace(['\\/dev\\/sde1', '\\/dev\\/sdf1'], ["\\/dev\\/$dev", '\\/dev\\/sdi1'], (string) json_encode(watchDisksPool($case))), true);
        $p['tank']['txg'] = (string) $txg;
        if ($state !== '') {
            $p['tank']['vdevs']['tank']['vdevs']['mirror-0']['vdevs']['sde1']['state'] = $state;
        }
        return $p;
    };
    $zi = watchDisksIni();
    $za = array_diff_key($zi, ['tank2' => 1]);
    foreach (['its transaction fell' => [90000, 500], 'his memory alone' => [90, 95]] as $what => [$t1, $t2]) {
        $w = new WatchDisks("$tmp/9" . crc32($what));
        $w->round($zi, $now, $real('unraid-mirror', 24));
        $w->round($zi, $now + 300, $real('unraid-mirror', $t1, 'FAULTED'));
        same("states: ZFS, a half that failed ($what)", ['last'], $sits($w));
        $w->round($za, $now + 86400, $real('unraid-mirror-went-on-with-one', $t2));
        same("states: … and runs alone at the next start, the other missing ($what): never «assign this disk»", [['split'], ['split']], [$sits($w), $board($w)]);
    }
    $w = new WatchDisks("$tmp/9d");
    $w->round($zi, $now, $real('unraid-raidz1-assigned-again', 900));
    $w->round(watchDisksIni(['tank2' => WATCH_DISK_GONE]), $now + 300, $real('unraid-raidz1-one-gone', 57));
    same('states: ZFS, one switched off and the transaction fell: only that, never «assign it there again»', [['split'], ['split']], [$sits($w), $board($w)]);
    $w = new WatchDisks("$tmp/9c");
    $w->round($zi, $now, $real('unraid-mirror', 24));
    $w->round($zi, $now + 300, $real('unraid-mirror', 60, 'FAULTED'));
    $zb = array_diff_key(watchDisksIni(['tank' => ['id' => 'SERIAL-tank2', 'idSb' => 'SERIAL-tank2', 'device' => 'sdi', 'deviceSb' => 'sdi1']]), ['tank2' => 1]);
    $w->round($zb, $now + 600, $real('unraid-mirror-went-on-with-one', 66, '', 'sdi1'));
    same('states: ZFS, the half that hadn\'t failed runs alone: a pool of one, no doubt about its state', ['shrunk'], $sits($w));
    hardeningRm($tmp);
}

/** A pool's device that fails: told once, by its name, with what is left — whatever the pool calls itself */
function testWatchmanDisksMember(): void
{
    $now = strtotime('2026-12-24 12:00:00');
    $w = new WatchDisks($tmp = sys_get_temp_dir() . '/office-tests-watchmember-' . getmypid());
    $ini = watchDisksIni();
    same('watch member: all well', [[], []], $w->round($ini, $now, watchDisksPool('ok')));
    same('watch member: only awake pools of Unraid\'s are asked', ['list -H -o name', 'status -j tank'], $w->asked);
    same('watch member: one half of a mirror fails, the pool says ONLINE', [['hw_member'], ['hw_member_last!']], $w->round($ini, $now + 300, watchDisksPool('data-dead')));
    same('watch member: … by its name, with what is left', ['name' => 'tank2', 'id' => 'SERIAL-tank2', 'pool' => 'tank', 'state' => 'FAULTED', 'left' => 0],
        array_intersect_key($w->last()['p'], ['pool' => 1, 'name' => 1, 'id' => 1, 'state' => 1, 'left' => 1]));
    same('watch member: … told once', [[], ['hw_member_last!']], $w->round($ini, $now + 600, watchDisksPool('data-dead')));
    same('watch member: … asleep: not asked, nothing over', [[[], ['hw_member_last!']], []], [$w->round(watchDisksIni(['tank2' => ['spundown' => '1']]), $now + 900, watchDisksPool('ok')), $w->asked]);
    same('watch member: … no answer: nothing over', [[], ['hw_member_last!']], $w->round($ini, $now + 1200));
    foreach (['de', 'en', 'it', 'fr', 'es'] as $lang) {
        $text = $w->words($lang);
        check("watch member: its words, the reserve and its board in $lang", str_contains($text, officeNotifyText('watchman', 'reserve.none', [], $lang)) && !preg_match('/\{\w+\}|disk\.stop|reserve\./', $text), $text);
    }
    // the recorded guids differ from pool to pool: the disk being replaced is the one that failed
    $failed = explode(':', (string) $w->book[0]['key'])[3];
    $r = $w->round($ini, $now + 1400, json_decode(str_replace('13870794527262870602', $failed, (string) json_encode(watchDisksPool('replace-bad-disk'))), true));
    same('watch member: the user replaces it: while the pool is filled he is told to wait, not sent to the cable', [[], ['hw_member_last!'], true, false],
        [...$r, str_contains($w->words('en', $w->book[0]), 'Wait until that is done'), str_contains($w->words('en', $w->book[0]), 'check cable')]);
    same('watch member: replaced and filled: over', [[], []], $w->round($ini, $now + 1500, watchDisksPool('replaced')));

    // recorded: a mirror's half missing at Unraid's array start is taken out (`zpool detach`), the other one takes the mirror's guid
    $real = fn (string $case): array => json_decode(str_replace(['\\/dev\\/sde1', '\\/dev\\/sdf1'], ['\\/dev\\/sdh1', '\\/dev\\/sdi1'], (string) json_encode(watchDisksPool($case))), true);
    $one = array_diff_key($ini, ['tank2' => 1]);
    $wd = new WatchDisks("$tmp/d");
    $wd->round($ini, $now, $real('unraid-mirror'));
    same('watch member: Unraid went on with one half of a ZFS mirror: told, only the one that left', [['hw_member'], ['hw_member_shrunk!'], 'tank2', 0, true, ['shrunk_zfs', 'diag', 'hands', 'start', 'always']],
        [...$wd->round($one, $now + 300, $real('unraid-mirror-went-on-with-one')), $wd->last()['p']['name'], $wd->last()['p']['left'], watchmanDisksAlert([$wd->last()]), array_merge(...array_slice(array_values(watchmanDisksBoard($wd->last())), 1, 2))]);
    foreach (['de', 'en', 'it', 'fr', 'es'] as $lang) {
        check("watch member: … its words in $lang", str_contains($wd->words($lang), 'tank2') && !preg_match('/\{\w+\}|disk\.stop|entry\./', $wd->words($lang)) && strlen($wd->words($lang)) > 300, $wd->words($lang));
    }
    same('watch member: … assigned again: over', [[], []], $wd->round($ini, $now + 600, $real('unraid-mirror-assigned-again')));
    // it was told as failed before: that entry ends with this one
    $wd = new WatchDisks("$tmp/d2");
    $wd->round($ini, $now, $real('unraid-mirror'));
    $bad = $real('unraid-mirror');
    $bad['tank']['vdevs']['tank']['vdevs']['mirror-0']['vdevs']['sdf1']['state'] = 'FAULTED';
    same('watch member: failed first, taken out at the next start: one open entry after another', [['hw_member_last!'], ['hw_member_shrunk!']],
        [$wd->round($ini, $now + 300, $bad)[1], $wd->round($one, $now + 600, $real('unraid-mirror-went-on-with-one'))[1]]);
    // the pool's first disk is called like the pool: which one it is says its serial
    $wd = new WatchDisks("$tmp/d3");
    $wd->round($ini, $now, $real('unraid-mirror'));
    $bad = $real('unraid-mirror');
    $bad['tank']['vdevs']['tank']['vdevs']['mirror-0']['vdevs']['sde1']['state'] = 'FAULTED';
    $wd->round($ini, $now + 300, $bad);
    check('watch member: a disk called like its pool: with its serial', str_contains($wd->words(), 'tank (SERIAL-tank) in the pool tank failed'), $wd->words());

    // both halves in trouble: ZFS leaves DEGRADED the one that may hold the only good copy
    $two = watchDisksPool('data-dead');
    $two['tank']['vdevs']['tank']['vdevs']['mirror-0']['vdevs']['uso204-a']['state'] = 'DEGRADED';
    $wb = new WatchDisks("$tmp/b");
    $wb->round($ini, $now, watchDisksPool('ok'));
    same('watch member: one FAULTED, the other DEGRADED: for both «replace nothing»', [['hw_member', 'hw_member'], ['hw_member_bare!', 'hw_member_bare!']], $wb->round($ini, $now + 300, $two));
    check('watch member: … nobody is sent to replace or unplug one', !array_filter($wb->book, fn ($e) => !str_contains($wb->words('en', $e), 'Replace nothing in tank and unplug nothing') || preg_match('/replace it|check cable/', $wb->words('en', $e))), $wb->words());

    // gone at the next import: its path may be another disk's by now, its name is remembered
    $w2 = new WatchDisks("$tmp/2");
    $w2->round($ini, $now, watchDisksPool('ok'));
    $moved = watchDisksIni(['tank2' => WATCH_DISK_GONE, 'disk1' => ['device' => 'sdi', 'deviceSb' => 'md1p1']]);
    $missing = watchDisksPool('import-missing');
    // the recorded guids differ from pool to pool: the missing device is the one that was tank2
    $guid = (string) array_search('tank2', array_map(fn ($m) => $m['n'], $w2->st['disks']['members']), true);
    $known = json_decode(str_replace('4602785601959729931', $guid, (string) json_encode($missing)), true);
    same('watch member: missing at the import; a cache and a spare gone with it: quiet lines', [['hw_member', 'hw_member', 'hw_member'], ['hw_member_last!', 'hw_member_aside', 'hw_member_aside']],
        $w2->round($moved, $now + 300, $known));
    same('watch member: … named as it was, never by the disk that has its place in /dev now', ['tank2', 'SERIAL-tank2'], [$w2->book[0]['p']['name'], $w2->book[0]['p']['id']]);
    // … and gone before he ever looked (the update): nobody can name it, and he says so
    $wn = new WatchDisks("$tmp/n");
    $full = watchDisksIni(['tank2' => ['device' => 'sdz', 'deviceSb' => 'sdz1'], 'tank3' => ['name' => 'tank3'] + WATCH_DISK_GONE + ['type' => 'Cache'], 'tank4' => ['name' => 'tank4'] + WATCH_DISK_GONE + ['type' => 'Cache'],
                           'disk1' => ['device' => 'sdi', 'deviceSb' => 'md1p1']]);
    $wn->round($full, $now, $missing);
    $text = $wn->words('en', $wn->book[0]);
    same('watch member: gone before his first look: an unknown device, its letter only as «was called»', ['', 'sdi1', ['tank SERIAL-tank', 'tank2 SERIAL-tank2']],
        [$wn->book[0]['p']['name'], $wn->book[0]['p']['former'], $wn->book[0]['p']['others']]);
    check('watch member: … nowhere the bare letter, that is a healthy disk today', str_contains($text, 'Unknown device (was called sdi1)') && str_contains($text, 'Which disk it is I don\'t know') && !preg_match('/(?<!was called )sdi1/', $text), $text);
    $wo = new WatchDisks("$tmp/o");
    $one = $missing;
    unset($one['tank']['l2cache'], $one['tank']['spares']);
    $wo->round($moved, $now, $one);
    same('watch member: … one place of the pool empty, one device gone: that place', 'tank2', $wo->book[0]['p']['name']);

    // the first disk of the pool is the one that is gone: the pool has no serial of its own then, and is still his
    $f = watchDisksIni(['tank' => WATCH_DISK_GONE]);
    $wf = new WatchDisks("$tmp/f");
    $wf->round($ini, $now, watchDisksPool('ok'));
    $wf->round($f, $now + 300, watchDisksPool('data-dead'));
    same('watch member: the first disk of the pool gone: nothing over while it lasts', [[], ['hw_member_last!']], $wf->round($f, $now + 600));
    same('watch member: … the pool not mounted at all: nothing over either', [[], ['hw_member_last!']], $wf->round(array_replace_recursive($f, ['tank' => ['fsStatus' => '-']]), $now + 700));

    // the user's own work: replaced; switched off — by the user, or by Unraid itself
    $w3 = new WatchDisks("$tmp/3");
    $w3->round($ini, $now, watchDisksPool('ok'));
    same('watch member: a healthy disk being replaced, a gone one being replaced: nothing', [[[], []], [[], []]],
        [$w3->round($ini, $now + 300, watchDisksPool('replace-good-disk')), $w3->round($ini, $now + 600, watchDisksPool('replace-bad-disk'))]);
    same('watch member: OFFLINE and no reserve left: told like any other, in words of its own', [['hw_member'], ['hw_member_offline!'], 'last'], [...$w3->round($ini, $now + 900, watchDisksPool('offline-by-hand')), $w3->last()['p']['sit']]);
    check('watch member: … switched off by you or by Unraid, and an alert', str_contains($w3->words(), 'switched off, by you or by Unraid') && watchmanDisksAlert([$w3->last()]), $w3->words());
    $z2 = watchDisksPool('raidz2-one');
    $z2['tank']['vdevs']['tank']['vdevs']['raidz2-0']['vdevs']['uso204-b'] = ['state' => 'OFFLINE'] + $z2['tank']['vdevs']['tank']['vdevs']['raidz2-0']['vdevs']['uso204-b'];
    $z3 = $z2;
    $z3['tank']['vdevs']['tank']['vdevs']['raidz2-0']['vdevs']['uso204-c']['state'] = 'OFFLINE';
    $w3b = new WatchDisks("$tmp/3b");
    same('watch member: a raidz2 with one OFFLINE: to fix; with two: no reserve, an alert', [['hw_member_offline!'], false, ['hw_member_offline!', 'hw_member_offline!'], true],
        [$w3b->round($ini, $now, $z2)[1], watchmanDisksAlert($w3b->book), $w3b->round($ini, $now + 300, $z3)[1], watchmanDisksAlert($w3b->book)]);

    // worse: told again
    $w4 = new WatchDisks("$tmp/4");
    $w4->round($ini, $now, watchDisksPool('ok'));
    same('watch member: one of a raidz2: one more may fail', [['hw_member'], ['hw_member_reserve!']], $w4->round($ini, $now + 300, watchDisksPool('raidz2-one')));
    $w4->answer($now + 400);
    $z = watchDisksPool('raidz2-one');
    $z['tank']['vdevs']['tank']['vdevs']['raidz2-0']['vdevs']['uso204-c']['state'] = 'FAULTED';
    same('watch member: … answered; then a second one: both without a reserve', [['hw_member', 'hw_member'], ['hw_member_last!', 'hw_member_last!']], $w4->round($ini, $now + 600, $z));
    $w4->answer($now + 700);
    same('watch member: … better and as bad as before: not a third time', [[[], []], [[], []]], [$w4->round($ini, $now + 900, watchDisksPool('raidz2-one')), (function () use ($w4, $ini, $now, $z): array {
        unset($z['tank']['vdevs']['tank']['vdevs']['raidz2-0']['vdevs']['uso204-c']);
        $z['tank']['vdevs']['tank']['vdevs']['raidz2-0']['vdevs']['uso204-d']['state'] = 'ONLINE';
        return $w4->round($ini, $now + 1200, $z);
    })()]);
    same('watch member: the pool stands still, every device says ONLINE', [['hw_member'], ['hw_member_gone!']], (new WatchDisks("$tmp/5"))->round($ini, $now, watchDisksPool('stripe-dead')));

    // a ZFS disk of the array: with parity its own way, without parity it is one copy like any other
    foreach (['with parity' => [[], 'array', 'A rebuild helps only if'], 'its parity disabled' => [['parity' => ['status' => 'DISK_DSBL']], 'bare', 'Replace nothing in disk1'],
              'no parity' => [['parity' => ['status' => 'DISK_NP_DSBL'] + WATCH_DISK_GONE], 'bare', 'Replace nothing in disk1']] as $what => [$over, $sit, $say]) {
        $w8 = new WatchDisks("$tmp/8" . crc32($what));
        file_put_contents("{$w8->tmp}/zpool", str_replace('echo tank', 'echo disk1', (string) file_get_contents("{$w8->tmp}/zpool")));
        $one = watchDisksPool('stripe-ok', 'disk1', ['uso204-a' => 'md1p1']);
        $one['disk1']['vdevs']['disk1']['vdevs'] = ['md1p1' => ['state' => 'DEGRADED'] + $one['disk1']['vdevs']['disk1']['vdevs']['uso204-a']];
        unset($one['disk1']['special']);
        same("watch member: a ZFS disk of the array, $what", [['hw_member'], ['hw_member_array!'], $sit], [...$w8->round(watchDisksIni(['disk1' => ['fsType' => 'zfs']] + $over), $now, $one), $w8->last()['p']['sit']]);
        check("watch member: … $what: what to do", str_contains($w8->words(), $say) && !preg_match('/replace it/', $w8->words()), $w8->words());
    }
    hardeningRm($tmp);
}

/** btrfs: what the kernel says of its devices — missing, back but behind, errors that grow, being replaced */
function testWatchmanDisksBtrfs(): void
{
    $now = strtotime('2026-12-24 12:00:00');
    $w = new WatchDisks($tmp = sys_get_temp_dir() . '/office-tests-watchbtrfs-' . getmypid());
    $uuid = $w->btrfs('ok', null, 0, ['stats/2' => ['write_io_errs' => 5]]);
    $b = watchDisksIni(['tank' => ['fsType' => 'btrfs', 'uuid' => $uuid]]);
    $g = watchDisksIni(['tank' => ['fsType' => 'btrfs', 'uuid' => $uuid], 'tank2' => WATCH_DISK_GONE]);
    same('watch btrfs: old errors: the count is no news', [[], []], $w->round($b, $now));
    same('watch btrfs: the kernel is asked once a round, by the pool\'s mount', array_fill(0, 2, ['--format json device stats /mnt/tank']), [$w->asked, [$w->round($b, $now + 60), $w->asked][1]]);
    $w->btrfs('live-dead');
    same('watch btrfs: it grows: told, by how much; how much reserve is left nobody knows', [['hw_member'], ['hw_member_errors!'], 18, 23, 'tank2', null],
        [...$w->round($b, $now + 300), $w->last()['p']['grew'], $w->last()['p']['errors'], $w->last()['p']['name'], $w->last()['p']['left']]);
    same('watch btrfs: … still the same count: nothing', [[], ['hw_member_errors!']], $w->round($b, $now + 600));
    $w->btrfs('missing');
    same('watch btrfs: … missing at the next start', [['hw_member'], ['hw_member_errors!', 'hw_member_btrfs!'], 'tank2'], [...$w->round($g, $now + 900), $w->last()['p']['name']]);
    check('watch btrfs: … not to be unassigned, the array not started without it', str_contains($w->words(), "Don't unassign tank2 on Main and don't start the array without it"), $w->words());
    // it comes back: nothing in the kernel says that it lacks what was written meanwhile
    $w->btrfs('back');
    same('watch btrfs: … back: an entry of its own; what was written alone meanwhile has no second copy', [['hw_member'], ['hw_member_errors!', 'hw_member_returned!'], 0], [...$w->round($b, $now + 1200), $w->last()['p']['left']]);
    $w->btrfs('ok');
    same('watch btrfs: … all of it «raid1»: the reserve isn\'t known', [[], null], [$w->round($b, $now + 1300)[0], $w->last()['p']['left']]);
    foreach (['de', 'en', 'it', 'fr', 'es'] as $lang) {
        check("watch btrfs: … its words in $lang", str_contains($w->words($lang), 'tank2') && !preg_match('/\{\w+\}|disk\.stop|entry\./', $w->words($lang)), $w->words($lang));
    }
    $w->btrfs('back', 'scrub-again', $now);
    same('watch btrfs: … a clean scrub from before it came back proves nothing', [[], ['hw_member_errors!', 'hw_member_returned!']], $w->round($b, $now + 1500));
    $w->btrfs('back', 'scrub-ro', $now + 1500);
    same('watch btrfs: … a read-only scrub says «corrected»: no proof', [[], ['hw_member_errors!', 'hw_member_returned!']], $w->round($b, $now + 1800));
    $w->btrfs('back', 'scrub-repair', $now + 1800, ['stats/2' => ['corruption_errs' => 5120]]);
    same('watch btrfs: … the repairing one: still open, and the blocks it mends are no new fault', [[], ['hw_member_errors!', 'hw_member_returned!']], $w->round($b, $now + 2100));
    same('watch btrfs: … asleep: not asked, nothing over', [[[], ['hw_member_errors!', 'hw_member_returned!']], []], [$w->round(array_replace_recursive($b, ['tank2' => ['spundown' => '1']]), $now + 2200), $w->asked]);
    file_put_contents("$tmp/sys.json", '');
    same('watch btrfs: … no answer: nothing over', [[], ['hw_member_errors!', 'hw_member_returned!']], $w->round($b, $now + 2250));
    $w->btrfs('back', 'scrub-again', $now + 2100);
    same('watch btrfs: … the next one finds nothing: over, and the errors of before with it', [[], []], $w->round($b, $now + 2400));

    $w->btrfs('back', 'scrub-again', $now + 2100, ['stats/2' => ['write_io_errs' => 3]]);
    same('watch btrfs: … new write errors half an hour later: told, not held back by what is over', [['hw_member'], ['hw_member_errors!'], 0], [...$w->round($b, $now + 4200), $w->last()['p']['left']]);

    // back, but it is another disk: replaced — nothing to scrub
    $r = new WatchDisks("$tmp/r");
    $r->btrfs('ok');
    $r->round($b, $now);
    $r->btrfs('missing');
    $r->round($g, $now + 300);
    $r->btrfs('replacing');
    same('watch btrfs: the user replaces it: told to wait, nothing new', [[], ['hw_member_btrfs!'], true], [...$r->round($n = array_replace_recursive($b, ['tank2' => ['id' => 'NEW', 'idSb' => 'NEW']]), $now + 600), str_contains($r->words(), 'Wait until that is done')]);
    $r->btrfs('back');
    same('watch btrfs: … done: over', [[], []], $r->round($n, $now + 900));
    $r2 = new WatchDisks("$tmp/r2");
    $r2->btrfs('ok');
    $r2->round($b, $now);
    $r2->btrfs('missing');
    $r2->round($g, $now + 300);
    $r2->btrfs('back');
    same('watch btrfs: … replaced between two looks: the serial is another one', [[], []], $r2->round(array_replace_recursive($b, ['tank2' => ['id' => 'NEW', 'idSb' => 'NEW']]), $now + 600));
    // a replace that was given up: the old disk is back, and as far behind as before
    $r3 = new WatchDisks("$tmp/r3");
    foreach (['ok', 'missing', 'replacing'] as $i => $case) {
        $r3->btrfs($case);
        $r3->round($case === 'missing' ? $g : $b, $now + 300 * $i);
    }
    $r3->btrfs('back');
    same('watch btrfs: … the replace given up, the old disk back: behind', [['hw_member'], ['hw_member_returned!']], $r3->round($b, $now + 1200));
    // errors that grow on the disk a replace reads from are told in the middle of it
    $r4 = new WatchDisks("$tmp/r4");
    $r4->btrfs('replacing');
    $r4->round($b, $now);
    $r4->btrfs('replacing', null, 0, ['stats/1' => ['read_io_errs' => 9]]);
    same('watch btrfs: … read errors of the disk it reads from: told, and to wait', [['hw_member'], ['hw_member_errors!'], true], [...$r4->round($b, $now + 300), str_contains($r4->words(), 'Wait until that is done')]);
    // the user replaces or removes one that he never saw missing: no alarm in the middle of it
    foreach (['replacing', 'op-balance'] as $case) {
        $x = new WatchDisks("$tmp/$case");
        $x->btrfs('ok');
        $x->round($b, $now);
        $x->btrfs($case);
        same("watch btrfs: $case: nothing while it runs", [[[], []], [[], []]], [$x->round($b, $now + 300), $x->round($b, $now + 7200)]);
        same("watch btrfs: … $case for a day: " . ($case === 'replacing' ? 'still nothing' : 'moved chunks alone are no reason for ever'), $case === 'replacing' ? [] : ['hw_member'], $x->round($b, $now + 90000)[0]);
    }
    // it died while in use, its write errors stay in its counters over a restart: the same rule
    $l = new WatchDisks("$tmp/l");
    $l->btrfs('three-live-back');
    $l->round($b, $now);
    same('watch btrfs: a device with failed writes: the reserve isn\'t known until a scrub finds nothing', [null, 1],
        [diskstateBtrfsOf("$tmp/l/sys", $uuid, diskLookMem($l->st['disks'])['clean'])['left'], (function () use ($l, $b, $now, $tmp, $uuid): ?int {
            $l->btrfs('three-live-back-scrubbed', 'live-back-scrubbed', $now + 100);
            $l->round($b, $now + 300);
            return diskstateBtrfsOf("$tmp/l/sys", $uuid, diskLookMem($l->st['disks'])['clean'])['left'];
        })()]);

    // recorded: one half missing at Unraid's array start — it makes the mirror «single», removes the device and its place, and all looks well
    foreach (['not connected any more: an alert' => ['', true], 'still connected: a warning' => ["[\"dev1\"]\nid=\"SERIAL-tank2\"\ndevice=\"sdi\"\n", false]] as $what => [$devs, $alert]) {
        $x = new WatchDisks("$tmp/one" . crc32($what));
        file_put_contents("{$x->tmp}/devs.ini", $devs);
        $x->btrfs('ok');
        $x->round($b, $now);
        $one = array_diff_key($b, ['tank2' => 1]);
        $x->btrfs('unraid-went-on-with-one');
        same("watch btrfs: Unraid went on with one half of the mirror: told, by its name, nothing left ($what)", [['hw_member'], ['hw_member_shrunk!'], 'tank2', 0, $alert],
            [...$x->round($one, $now + 300), $x->last()['p']['name'], $x->last()['p']['left'], watchmanDisksAlert([$x->last()])]);
        same('watch btrfs: … once, and with btrfs\' own board', [[], ['hw_member_shrunk!'], ['shrunk']], [...$x->round($one, $now + 600), watchmanDisksBoard($x->last())['say']]);
    }
    foreach (['de', 'en', 'it', 'fr', 'es'] as $lang) {
        check("watch btrfs: … its words and its board in $lang", str_contains($x->words($lang), 'tank2') && !preg_match('/\{\w+\}|disk\.stop|entry\.|reserve\./', $x->words($lang)) && strlen($x->words($lang)) > 300, $x->words($lang));
    }
    $x->answer($now + 700);
    same('watch btrfs: … «I know»: quiet, for good', [[[], []], [[], []]], [$x->round($one, $now + 900), $x->round($one, $now + 90 * 86400)]);
    $x->btrfs('ok');
    $x->round($b, $now + 91 * 86400);
    $x->btrfs('unraid-went-on-with-one');
    same('watch btrfs: … a mirror again, and the same once more: told again', [['hw_member'], ['hw_member_shrunk!']], $x->round($one, $now + 92 * 86400));
    // it was seen missing before: that entry ends, this one says what became of it
    $x = new WatchDisks("$tmp/two");
    foreach (['ok', 'missing', 'op-balance', 'unraid-went-on-with-one'] as $i => $case) {
        $x->btrfs($case);
        $last = $x->round(['ok' => $b, 'unraid-went-on-with-one' => $one][$case] ?? $g, $now + 300 * $i);
    }
    same('watch btrfs: … missing, moved together, gone from the pool: one open entry', [['hw_member'], ['hw_member_shrunk!']], $last);
    // while the kernel remembers the other half it mounts a single device under a made-up UUID: what he knows of the pool goes by its own
    $x = new WatchDisks("$tmp/temp");
    $x->btrfs('ok');
    $own = 'c413cee4-c37c-4667-9d31-4f104d74b245';
    $x->round(array_replace_recursive($b, ['tank' => ['uuid' => $own, 'deviceSb' => 'dm-0']]), $now);
    same('watch btrfs: another UUID in /sys than the pool\'s own: known by its own', ["btrfs:$own"], array_keys($x->st['disks']['built']));

    // another layout for the same devices is the user's own choice
    $x = new WatchDisks("$tmp/raid0");
    $x->btrfs('ok');
    $x->round($b, $now);
    $x->btrfs('ok', null, 0, ['allocation/data/raid1/total_bytes' => '0', 'allocation/data/raid0/total_bytes' => '67108864']);
    same('watch btrfs: raid0 on the same devices: nothing left the pool', [[], []], $x->round($b, $now + 300));

    // checksum errors are another thing than a disk that doesn't answer
    $c = new WatchDisks("$tmp/c");
    $c->btrfs('ok');
    $c->round($b, $now);
    $c->btrfs('ok', null, 0, ['stats/1' => ['corruption_errs' => 4]]);
    same('watch btrfs: checksum errors grow: an entry of their own, the reserve stands', [['hw_member'], ['hw_member_checksums!'], 'tank', 1], [...$c->round($b, $now + 300), $c->last()['p']['name'], $c->last()['p']['left']]);
    // the kernel's log told it already: only of this very disk, and only while that is open
    foreach (['the same disk' => [['disk' => 'tank2'], false], 'another disk of the pool' => [['disk' => 'tank'], true], 'the same disk, answered' => [['disk' => 'tank2', 'noted' => 1], true]] as $what => [$io, $told]) {
        $x = new WatchDisks("$tmp/io" . crc32($what));
        $x->btrfs('ok');
        $x->round($b, $now);
        $x->book[] = ['noted' => isset($io['noted']) ? $now : null] + watchmanEntry('hw_io', 'hw_io:x', $now, ['disk' => $io['disk'], 'dev' => 'sdx']);
        $x->btrfs('live-dead');
        same("watch btrfs: the log named $what: " . ($told ? 'told' : 'a quiet line'), [['hw_member'], $told], [$x->round($b, $now + 300)[0], !empty($x->last()['important'])]);
    }
    hardeningRm($tmp);
}

/**
 * An encrypted btrfs disk of the array: disks.ini names no uuid and calls it «mapper/md1p1», /sys «dm-0», the tool «/dev/mapper/md1p1» (seen on a real server, 2026-12-30, and on a LUKS2 image). Until
 * 2.1.0 it was never looked at
 */
function testWatchmanDisksBtrfsCrypt(): void
{
    $now = strtotime('2026-12-24 12:00:00');
    $w = new WatchDisks($tmp = hardeningTmp('watchbtrfscrypt'));
    WatchDisks::mapper("$tmp/block", ['dm-0' => 'md1p1', 'dm-1' => 'md2p1', 'dm-11' => 'md11p1', 'dm-2' => 'sdh1']);
    $holds = fn (string $own, array $devs): bool => diskstateHolds($own, $devs, "$tmp/block");
    same('watch btrfs crypt: whose device it is: by the name the kernel has for it, exactly', [true, false, false, false, true, true],
        [$holds('mapper/md1p1', ['dm-0']), $holds('mapper/md1p1', ['dm-1']), $holds('mapper/md1p1', ['dm-11']), $holds('mapper/md11p1', ['dm-1']), $holds('mapper/md11p1', ['dm-1', 'dm-11']), $holds('mapper/sdh1', ['dm-2'])]);
    same('watch btrfs crypt: … one that isn\'t encrypted as ever; no name, one nobody knows, a name of the kernel\'s that is none: not', [true, false, false, false, false],
        [$holds('md1p1', ['md1p1']), $holds('md1p1', ['dm-0']), $holds('', ['', 'dm-0']), $holds('mapper/md1p1', ['dm-7']), $holds('mapper/md1p1', ['../dm-0', 'md1p1'])]);

    $own = fn (array $counts): string => $w->btrfs('unraid-went-on-with-one', null, 0, ['stats/1' => ['device' => '/dev/mapper/md1p1'] + $counts]);
    $ini = watchDisksIni(['disk1' => ['fsType' => 'luks:btrfs', 'luksState' => '1', 'deviceSb' => 'mapper/md1p1']]);
    $uuid = $own(['read_io_errs' => 500, 'corruption_errs' => 7]);
    same('watch btrfs crypt: the first look at a disk with old errors in its counters: no news, whenever they came', [[[], []], ['--format json device stats /mnt/disk1'], ["$uuid:1" => 500], ["$uuid:1" => 7]],
        [$w->round($ini, $now), array_values(preg_grep('/stats/', $w->asked)), $w->st['disks']['io'], $w->st['disks']['crc']]);
    same('watch btrfs crypt: … nor at the next one', [[], []], $w->round($ini, $now + 300));
    $own(['read_io_errs' => 503, 'corruption_errs' => 7]);
    same('watch btrfs crypt: they grow: told, by Unraid\'s name for it, and by how much', [['hw_member'], ['hw_member_errors!'], 'disk1', 'QEMU_HARDDISK_USO-TS-D1-300', 3, true],
        [...$w->round($ini, $now + 600), $w->last()['p']['name'], $w->last()['p']['id'], $w->last()['p']['grew'], $w->last()['p']['array']]);
    same('watch btrfs crypt: … asleep: not asked', [], array_values(preg_grep('/stats/', [$w->round(array_replace_recursive($ini, ['disk1' => ['spundown' => '1']]), $now + 900), $w->asked][1])));
    hardeningRm($tmp);
}

/** The whole way: his round reads disks.ini, books, keeps his memory — and Unraid is told at once, with the board, as an alert */
function testWatchmanDisksRound(): void
{
    $now = strtotime('2026-12-24 12:00:00');
    same('watch disks: what a device is called - its name, its number, the letter it had, or that nobody knows it: never a bare «?»',
        ['tank2', 'Unknown device (no. 2)', 'Unknown device (was called sdi1)', 'Unknown device', 'Unbekanntes Gerät'],
        [watchmanDisksName(['name' => 'tank2'], 'en'), watchmanDisksName(['name' => '', 'nr' => 2], 'en'), watchmanDisksName(['name' => '', 'former' => 'sdi1'], 'en'),
         watchmanDisksName(['name' => ''], 'en'), watchmanDisksName(['name' => ''], 'de')]);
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
        && !array_filter(['lost', 'check', 'emptied', 'diag', 'format', 'always'], fn ($k) => !str_contains($calls()[0] ?? '', officeNotifyText('', "disk.stop.$k", ['name' => 'uso204v'], $lang))), $calls()[0] ?? '');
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
    same('watch disks round: the page has it, in the area «hardware»', ['hw_unmount_lost', 'hw', true, ['lost', 'check', 'emptied']],
        [$page['book'][0]['v'], $page['book'][0]['group'], $page['book'][0]['open'], $page['book'][0]['stop']['say'] ?? null]);
    check('watch disks round: the night shift doesn\'t look (the array is stopped)', isset(watchmanPaths()['disk_state']) && !isset(watchmanNightPaths()['disk_state']));
    $round('xfs-ok', $now + 1200);
    $r = $round('retyped', $now + 1500, ['fsType' => 'btrfs']);
    same('watch disks round: the user changes its type: in the book, nobody told', [['hw_unmount'], [], 3], [$r['added'], $r['told'], count($calls())]);
    // the kernel's log about btrfs (the wording of Linux 6.18): the disk that fails, never the one the pool happens to be mounted by
    $sign = function (string $l): array { $m = logsignsMatch("Dec 24 00:11:08 Tower kernel: $l"); return [$m['sign'] ?? null, $m['thing'] ?? null]; };
    foreach (['BTRFS error (device sdf1): bdev /dev/sdg1 errs: wr 10, rd 0, flush 0, corrupt 0, gen 0' => ['btrfs_dev', 'sdg1'],
              'BTRFS error (device sdf1 state EA): bdev /dev/sdg1 errs: wr 10, rd 0, flush 0, corrupt 0, gen 0' => ['btrfs_dev', 'sdg1'],
              'BTRFS error (device sdf1 state R): bdev /dev/mapper/sdg1 errs: wr 10, rd 0, flush 0, corrupt 0, gen 0' => ['btrfs_dev', 'sdg1'],
              'BTRFS error (device sdf1): scrub: unable to fixup (regular) error at logical 30736384 on dev /dev/sdg1 physical 9764864' => ['btrfs_dev', 'sdg1'],
              'BTRFS error (device sdf1): bdev <missing disk> errs: wr 1, rd 0, flush 0, corrupt 0, gen 0' => ['btrfs_pool', 'sdf1'],
              'BTRFS error (device sdf1): devid 2 uuid 6b853aef-85e1-43bc-ac5d-02cab94b6436 is missing' => ['btrfs_pool', 'sdf1'],
              'BTRFS error (device sdf1): error writing primary super block to device 2' => ['btrfs_pool', 'sdf1'],
              'BTRFS error (device sdf1): scrub: fixed up error at logical 30736384 on dev /dev/sdg1 physical 9764864' => ['btrfs_pool', 'sdf1'],
              'BTRFS error (device sdf1): parent transid verify failed on logical 1' => ['btrfs', 'sdf1']] as $line => $want) {
        same("watch disks round: btrfs' log: $line", $want, $sign($line));
    }
    $signs = fn (string $dev): array => [['sign' => 'btrfs_pool', 'kind' => 'hw_io', 'thing' => $dev, 'line' => 'BTRFS error …', 'time' => $now, 'host' => null]];
    $bk = $s1 = [];
    same('watch disks round: … a device gone from a pool of Unraid\'s: told by the device, not a second time from the log', [], watchmanSignsCompare($bk, $s1, $signs('sdh1'), '', ['tank' => ['device' => 'sdh']], $now));
    same('watch disks round: … from another btrfs: the file system is named, no disk', [['hw_io'], 'hw_io_pool'], [watchmanSignsCompare($bk, $s1, $signs('sdx1'), '', ['tank' => ['device' => 'sdh']], $now), watchmanEntryVariant($bk[0] ?? [])]);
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
    $w->round(diskstateIni('xfs-ok'), $now);
    $a = $w->round(diskstateIni('xfs-sb-gone'), $now + 300);
    $w->answer($now + 400);
    $b = $w->round(diskstateIni('xfs-sb-gone'), $now + 600);
    $w->round(diskstateIni('xfs-ok'), $now + 900);
    $c = $w->round(diskstateIni('xfs-sb-gone'), $now + 1200);
    same('second time disks: told; answered — quiet; repaired, broken again — told again', [['hw_unmount'], [], ['hw_unmount']], [$a[0], $b[0], $c[0]]);
    $w->answer($now + 1300);
    same('second time disks: … another disk in the same place, broken too: told', [['hw_unmount'], 'OTHER'],
        [(function () use ($w, $now): array {
            $w->st['disks']['mounted']['OTHER'] = ['n' => 'disk7', 'fs' => 'xfs', 't' => $now];
            return $w->round(diskstateIni('xfs-sb-gone', ['id' => 'OTHER', 'idSb' => 'OTHER']), $now + 1500)[0];
        })(), $w->last()['p']['id']]);
    $w->answer($now + 1600);
    $w->round(array_diff_key(diskstateIni('xfs-ok'), ['uso204v' => 1]), $now + 1800);
    same('second time disks: … taken out of Unraid: forgotten', [], array_keys($w->st['disks']['known']));

    $m = new WatchDisks("$tmp/m");
    $ini = watchDisksIni();
    $m->round($ini, $now, watchDisksPool('ok'));
    $a = $m->round($ini, $now + 300, watchDisksPool('data-dead'));
    $m->answer($now + 400);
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
    $o->answer($now + 700);
    $o->round(diskstateIni('xfs-sb-gone'), $now + 900);
    $o->book = [];
    same('second time disks: its entry gone from the book unanswered: booked again; answered: quiet', [['hw_unmount'], []], [$a, $o->round(diskstateIni('xfs-sb-gone'), $now + 91 * 86400)[0]]);
    // taken over anew (hired again): what is broken is never normal
    $m->book = [];
    same('second time disks: hired anew: booked again', ['hw_member'], $m->round($ini, $now + 1500, watchDisksPool('data-dead'), [], true)[0]);
    // a disk nobody knows: a line, a day later a word; answered it stays quiet — another disk there is told anew
    $u = new WatchDisks("$tmp/u");
    $new = diskstateIni('new-blank-typed');
    same('second time disks: the clock was ahead when he saw it first: ten minutes, not a year', [[], [], ['hw_unmount']],
        [$u->round($new, $now + 86400 * 400)[0], $u->round($new, $now)[0], $u->round($new, $now + 600)[0]]);
    same('second time disks: … unchanged for a day: told', [[], ['hw_unmount_unsure!']], $u->round($new, $now + 86400));
    $v = new WatchDisks("$tmp/v");
    $v->round($new, $now);
    $v->round($new, $now + 600);
    $v->answer($now + 700);
    same('second time disks: … its line answered: quiet after a day too; another disk there: its own ten minutes', [[[], []], [[], []], [['hw_unmount'], ['hw_unmount_unsure']]],
        [$v->round($new, $now + 90000), $v->round(diskstateIni('new-blank-typed', ['id' => 'TWO', 'idSb' => 'TWO']), $now + 90300), $v->round(diskstateIni('new-blank-typed', ['id' => 'TWO', 'idSb' => 'TWO']), $now + 90900)]);
    // what ran at a place is forgotten with the place, a device's absence with a clean scrub (testWatchmanDisksBtrfs)
    $v->round(diskstateIni('xfs-ok'), $now + 91000);
    $v->round(array_diff_key(diskstateIni('xfs-ok'), ['uso204v' => 1]), $now + 91300);
    same('second time disks: a pool taken out, a new one of the same name: nothing ran there', [false, [], []], [isset($v->st['disks']['places']['uso204v']),
        ...$v->round(diskstateIni('new-blank-typed', ['id' => 'THREE', 'idSb' => 'THREE']), $now + 91600)]);
    hardeningRm($tmp);
}
