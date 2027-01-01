<?php
declare(strict_types=1);

/*
 * Dr. Hippocrash's «Investigate» (agent/desks/hippocrash-why.php): every situation on a made-up disk that carries what was recorded on real images, and the ones that look like another.
 * fixtures/hippowhy/disks.json (Unraid 7.4.0, kernel 6.18.60, OpenZFS 2.4.4, 2027-01-01; loop devices of 600 MiB, one partition): name => {size: the partition's bytes, sector, start, end: its first and last MiB,
 * gzipped, marks: what wipefs said}. xfs-over-zfs: mkfs.xfs -K on a disk ZFS had (as on a hard disk: nothing is discarded) · zfs-over-xfs: a real ZFS with XFS's first 4 KiB in front · btrfs-log-bad, -bad-root: both
 * copies of that tree's block overwritten, the kernel's lines are those it wrote then
 */

const HIPPO_Y_SHUT = ['fsStatus' => 'Unmountable: Unsupported or no file system'];
/** What the kernel said of them, word for word; {dev}: the device */
const HIPPO_Y_SAID = [
    'log'  => ['BTRFS info (device {dev}): first mount of filesystem ef059f61-f0f8-4ade-85b3-fd5475bd9857', 'BTRFS info (device {dev}): start tree-log replay', 'BTRFS error (device {dev}): bad tree block start, mirror 1 want 30687232 have 9665291128592178405',
               'BTRFS error (device {dev}): bad tree block start, mirror 2 want 30687232 have 3488240758666609630', 'BTRFS warning (device {dev}): failed to read log tree', 'BTRFS error (device {dev}): open_ctree failed: -5'],
    'root' => ['BTRFS info (device {dev}): first mount of filesystem 9d07da6b-b04d-46a8-b088-c856af773e26', 'BTRFS error (device {dev}): bad tree block start, mirror 1 want 30638080 have 10419041134411241242', 'BTRFS warning (device {dev}): couldn\'t read tree root', 'BTRFS error (device {dev}): open_ctree failed: -5'],
    'xfs'  => ['XFS ({dev}): Mounting V5 Filesystem 5891422b-73ee-4843-a15e-22f776131e7a', 'XFS ({dev}): Failed to read root inode 0x80, error 117', 'XFS ({dev}): Uncorrected metadata errors detected; please run xfs_repair.'],
];

/** A ZFS label for another place on its disk: that is part of its checksum */
function hippoWhyLabelAt(string $label, int $at): string
{
    $sum = hash('sha256', substr($label, 16384, 114688 - 32) . pack('PPPP', $at + 16384, 0, 0, 0), true);
    return substr_replace($label, implode('', array_map('strrev', str_split($sum, 8))), 16384 + 114688 - 32, 32);
}

/** One recorded image: {size, sector, start, end, more: what else of it is asked about: [[offset, bytes], …] — an XFS's second allocation group begins with a superblock of its own, which was not recorded: made from the first} */
function hippoWhyImage(string $case): array
{
    static $all = null;
    $all ??= json_decode((string) file_get_contents(__DIR__ . '/fixtures/hippowhy/disks.json'), true);
    $x = $all[$case];
    $x = ['start' => (string) gzdecode((string) base64_decode($x['start'])), 'end' => (string) gzdecode((string) base64_decode($x['end']))] + $x;
    return $x + ['more' => str_starts_with($x['start'], 'XFSB') ? [[unpack('N', substr($x['start'], 84, 4))[1] * unpack('N', substr($x['start'], 4, 4))[1], substr($x['start'], 0, 512)]] : []];
}

/** $dev carries this image in its only partition, as Unraid lays it: an MBR, from sector 64 on; the kernel knows it. Gives the disk's bytes */
function hippoWhyPut(HippoBench $b, string $dev, string $case, string $byid, int $md = 0): int
{
    $x = hippoWhyImage($case);
    $at = 64 * 512;
    $size = $at + $x['size'] + 1048576 - $at % 1048576;
    $b->disk($dev, hippoMakeMbr(64, intdiv($x['size'], 512), substr(md5($dev), 0, 4)), [[1, $at, $x['size']]], $byid, $size);
    $md > 0 && $b->md($md, $dev, $at, $x['size']);
    $b->write("{$dev}1", 0, $x['start']);
    $b->write("{$dev}1", $x['size'] - strlen($x['end']), $x['end']);
    array_map(fn (array $m) => $b->write("{$dev}1", ...$m), $x['more']);
    return $size;
}

/** The syslog: the array's start, and what the kernel said of these devices: name => lines */
function hippoWhySyslog(HippoBench $b, array $said, string $before = ''): void
{
    $line = fn (string $s): string => "Jan  1 00:48:33 Tower $s\n";
    $out = $before . $line('emhttpd: Mounting disks...');
    foreach ($said as $dev => $lines) {
        foreach ($lines as $l) {
            $out .= $line('kernel: ' . str_replace('{dev}', (string) $dev, $l));
        }
    }
    file_put_contents("{$b->tmp}/syslog", $out);
}

/** Every made-up disk's checksum */
function hippoWhySums(HippoBench $b): array
{
    $out = [];
    foreach (glob("{$b->tmp}/dev/*") ?: [] as $f) {
        $out[basename($f)] = hash_file('xxh3', $f);
    }
    return $out;
}

/**
 * «Investigate» run through here: what it found, and whether every disk is the same as before, byte for byte. $sit: what the look says of the place, $was: what it was mounted
 * with here, as his memory has it
 */
function hippoWhyRun(HippoBench $b, array $ini, string $place, string $sit = 'lost', array $var = [], string $was = ''): array
{
    $b->ini($ini, $var);
    $b->asked = [];
    $before = hippoWhySums($b);
    hippoWhyJob([$place], $b->paths(), fn (): array => ['patients' => [['name' => $place, 'cases' => [['sit' => $sit, 'level' => 'bad', 'p' => ['name' => $place] + ($was === '' ? [] : ['was' => $was])]]]]], fn (): bool => true);
    return (hippoWhyKept()[$place] ?? ['kind' => null]) + ['same' => hippoWhySums($b) === $before];
}

/** The second superblock of a recorded btrfs, as it stands 64 MiB into the partition */
function hippoWhySecond(string $case = 'btrfs-log-ok'): string
{
    $b = substr_replace(substr(hippoWhyImage($case)['start'], 65536, 4096), pack('P', 64 * HIPPO_MIB), 0x30, 8);
    return substr_replace($b, strrev(hash('crc32c', substr($b, 32), true)), 0, 4);
}

/** What is read of a partition's two ends, on every recorded image */
function testHippoWhyStands(): void
{
    $at = function (string $case, ?callable $change = null): array {
        $x = hippoWhyImage($case);
        $x = $change === null ? $x : $change($x);
        $from = $x['size'] - strlen($x['end']);
        return (array) hippoWhyStands(fn (int $at, int $n): string => $at + $n <= strlen($x['start']) ? substr($x['start'], $at, $n) : ($at >= $from ? substr($x['end'], $at - $from, $n) : str_repeat("\0", $n)), $x['size']);
    };
    $is = [];
    foreach (['xfs', 'xfs-4k', 'xfs-v4', 'zfs', 'xfs-over-zfs', 'zfs-over-xfs', 'xfs-bad-sb', 'xfs-bad-crc', 'xfs-bad-root', 'btrfs-log-ok', 'btrfs-log-bad', 'btrfs-bad-root'] as $case) {
        $is[$case] = hippoWhyLives($at($case));
    }
    same('hippo why: what lives there: one file system or nobody knows', ['xfs' => 'xfs', 'xfs-4k' => 'xfs', 'xfs-v4' => 'xfs', 'zfs' => 'zfs', 'xfs-over-zfs' => 'xfs', 'zfs-over-xfs' => 'zfs', 'xfs-bad-sb' => null, 'xfs-bad-crc' => null, 'xfs-bad-root' => null,
        'btrfs-log-ok' => 'btrfs', 'btrfs-log-bad' => 'btrfs', 'btrfs-bad-root' => 'btrfs'], $is);
    $zfs = $at('zfs');
    same('hippo why: ZFS\'s four labels, each with its checksum, name and numbers', [[0, 1, 2, 3], 1, 'usounterlab', true], [array_keys($zfs['zfs']), count(array_unique(array_map('serialize', $zfs['zfs']))), $zfs['zfs'][0]['name'], preg_match('/^\d{15,20}$/D', $zfs['zfs'][0]['pool']) === 1]);
    same('hippo why: … a label with one byte changed is none', [1, 2, 3], array_keys($at('zfs', fn (array $x): array => ['start' => substr_replace($x['start'], "\1", 60000, 1)] + $x)['zfs']));
    same('hippo why: … nor is one that stands somewhere else', null, hippoWhyLabel(substr(hippoWhyImage('zfs')['start'], 0, HIPPO_ZFS_LABEL), HIPPO_ZFS_LABEL));
    same('hippo why: XFS over ZFS: the first label is gone, the others still stand', [[1, 2, 3], true], [array_keys($at('xfs-over-zfs')['zfs']), $at('xfs-over-zfs')['xfs']['live']]);
    same('hippo why: a real ZFS with XFS in front: a good superblock, and no root folder', [true, false, true], [$at('zfs-over-xfs')['xfs']['sb'], $at('zfs-over-xfs')['xfs']['live'], isset($at('zfs-over-xfs')['zfs'][0])]);
    same('hippo why: … both marks alive at once: nobody knows', null, hippoWhyLives(['zfs' => $zfs['zfs']] + $at('xfs')));
    same('hippo why: a btrfs superblock with a byte changed', [true, false], [$at('btrfs-log-ok')['btrfs']['good'], $at('btrfs-log-ok', fn (array $x): array => ['start' => substr_replace($x['start'], "\7", 65536 + 300, 1)] + $x)['btrfs']['good']]);
    same('hippo why: a disk that stops answering: nothing is said of it', [null, null], [hippoWhyStands(fn (): ?string => null, 1 << 30), hippoWhyStands(fn (int $at, int $n): ?string => $at === 0 ? str_repeat("\0", $n) : null, 1 << 30)]);
    // no junk brings it down
    mt_srand(7);
    $odd = 0;
    for ($i = 0; $i < 60; $i++) {
        $junk = substr_replace(hippoWhyImage(['xfs', 'zfs', 'btrfs-log-ok'][$i % 3])['start'], random_bytes(64), mt_rand(0, 300) * [1, 400, 230][$i % 3], 64);
        $odd += is_array(hippoWhyStands(fn (int $at, int $n): string => substr(str_pad(substr($junk, $at, $n), $n, "\0"), 0, $n), 1 << 30)) ? 0 : 1;
    }
    same('hippo why: … junk is read as junk', 0, $odd);
}

/** Every situation by its signs, each disk byte for byte the same afterwards */
function testHippoWhy(): void
{
    $b = new HippoBench(hardeningTmp('hippo-why'));
    try {
        $id = 'ata-MODEL_SERIAL-disk1';
        $ini = hippoBenchServer($b, ['disk1' => HIPPO_Y_SHUT + ['fsType' => 'auto']]);
        $sum = fn (array $x): array => [$x['kind'], $x['code'] ?? null, $x['same']];
        $keys = fn (array $x): array => array_column($x['seen'][0]['proof'] ?? [], 0);

        // 1: an old mark beside a live XFS
        hippoWhyPut($b, 'sdc', 'xfs-over-zfs', $id, 1);
        $x = hippoWhyRun($b, $ini, 'disk1');
        same('hippo why: an old ZFS mark beside a live XFS, nothing written', [['mark', null, true], ['zfs'], ['disk1']], [$sum($x), $x['old'], $x['disks']]);
        same('hippo why: … read: that disk alone, as itself, never through the array\'s device', [[], true], [array_values(preg_grep('/^(?:start|spot|table|marks) (?!sdc1?$)/', $b->asked) ?: []), in_array('spot sdc', $b->asked, true)]);
        same('hippo why: … the type is set to XFS already: then the old mark is in nobody\'s way', ['unknown', 'whole', true], $sum(hippoWhyRun($b, array_replace_recursive($ini, ['disk1' => ['fsType' => 'xfs']]), 'disk1')));
        hippoWhySyslog($b, ['md1p1' => HIPPO_Y_SAID['xfs']]);
        $x = hippoWhyRun($b, $ini, 'disk1');
        same('hippo why: … the kernel complained of another file system that went by this name before: not about this one', ['mark', []], [$x['kind'], $x['seen'][0]['log']]);
        hippoWhySyslog($b, ['md1p1' => str_replace('5891422b-73ee-4843-a15e-22f776131e7a', '7e3c6f8b-42b5-4a8e-90cf-f340ea045718', HIPPO_Y_SAID['xfs'])]);
        same('hippo why: … but XFS itself is broken inside: then the mark isn\'t the cause', ['unknown', 'refused', true], $sum(hippoWhyRun($b, $ini, 'disk1')));
        unlink("{$b->tmp}/syslog");

        // the same two marks on a real ZFS: never «old»
        hippoWhyPut($b, 'sdc', 'zfs-over-xfs', $id, 1);
        hippoWhySyslog($b, ['md1p1' => HIPPO_Y_SAID['xfs']]);
        same('hippo why: a real ZFS disk with an old XFS mark: not «old ZFS mark», not «XFS damaged», though the kernel says so', ['unknown', 'real', true], $sum(hippoWhyRun($b, $ini, 'disk1')));
        unlink("{$b->tmp}/syslog");

        // 2: the kernel still has the old table
        hippoWhyPut($b, 'sdc', 'xfs', $id, 1);
        $size = (int) filesize("{$b->tmp}/dev/sdc");
        $b->kernel('sdc', [[1, 1048576, $size - 2 * 1048576]], $size);
        $x = hippoWhyRun($b, $ini, 'disk1');
        same('hippo why: the server still works with another table; XFS lies where the one on the disk says', [['kernel', null, true], 'xfs', ['table_kernel', 'lies', 'kernel_part']], [$sum($x), $x['fs'], $keys($x)]);
        $b->kernel('sdc', [], $size);
        same('hippo why: … or with none', 'kernel', hippoWhyRun($b, $ini, 'disk1')['kind']);
        // the same table, and nothing wrong anybody could see
        hippoWhyPut($b, 'sdc', 'xfs', $id, 1);
        same('hippo why: everything reads right: the cause isn\'t known', ['unknown', 'whole', true], $sum(hippoWhyRun($b, $ini, 'disk1')));

        // 3: no table, or only its beginning gone
        $b->write('sdc', 0, str_repeat("\0", 32768));
        $x = hippoWhyRun($b, $ini, 'disk1', was: 'xfs');
        same('hippo why: no table, and XFS where Unraid puts it', [['gone', null, true], 'xfs', false], [$sum($x), $x['fs'], $x['record']]);
        $img = hippoWhyImage('xfs');
        $size = 2048 * 512 + $img['size'] + 1048576;
        $b->disk('sdc', hippoMakeGpt([[2048, 2048 + intdiv($img['size'], 512) - 1]], $size), [[1, 2048 * 512, $img['size']]], $id, $size);
        $b->md(1, 'sdc', 2048 * 512, $img['size']);
        $b->write('sdc1', 0, $img['start']);
        $b->write('sdc', 0, str_repeat("\0", 17408));
        $x = hippoWhyRun($b, $ini, 'disk1', was: 'xfs');
        same('hippo why: a GPT damaged in front, its copy at the end is good', [['front', null, true], 'xfs', ['table_front', 'lies', 'kernel_part']], [$sum($x), $x['fs'], $keys($x)]);
        $b->write('sdc', $size - 512, str_repeat("\0", 512));
        same('hippo why: … without the copy: the table is gone, and the place is known all the same', ['gone', null, true], $sum(hippoWhyRun($b, $ini, 'disk1', was: 'xfs')));
        $b->write('sdc1', 0, str_repeat("\0", 1048576));
        same('hippo why: … nothing where a file system could be, and only the running server still knows a layout: that is what he says', ['unknown', 'layout', true], $sum(hippoWhyRun($b, $ini, 'disk1', was: 'xfs')));

        // 6: damaged
        foreach (['xfs-bad-sb' => 'xfs_head', 'xfs-bad-crc' => 'xfs_sum', 'xfs-bad-root' => 'xfs_root'] as $case => $key) {
            hippoWhyPut($b, 'sdc', $case, $id, 1);
            $x = hippoWhyRun($b, $ini, 'disk1', was: 'xfs');
            same("hippo why: $case: XFS is damaged, and where", [['damaged', null, true], 'xfs', true], [$sum($x), $x['fs'], in_array($key, $keys($x), true)]);
        }
        hippoWhyPut($b, 'sdc', 'btrfs-bad-root', $id, 1);
        same('hippo why: btrfs without its main tree, the kernel silent: not known', 'unknown', hippoWhyRun($b, $ini, 'disk1', was: 'btrfs')['kind']);
        hippoWhySyslog($b, ['md1p1' => HIPPO_Y_SAID['root']]);
        $x = hippoWhyRun($b, $ini, 'disk1', was: 'btrfs');
        same('hippo why: … with the kernel\'s word: damaged, its lines kept as evidence', [['damaged', null, true], 4], [$sum($x), count($x['seen'][0]['log'])]);

        // 5: only btrfs's log
        hippoWhyPut($b, 'sdc', 'btrfs-log-bad', $id, 1);
        hippoWhySyslog($b, ['md1p1' => HIPPO_Y_SAID['log']]);
        same('hippo why: btrfs: only the log of the last seconds is broken', ['log', null, true], $sum(hippoWhyRun($b, $ini, 'disk1')));
        hippoWhySyslog($b, ['md1p1' => [...HIPPO_Y_SAID['log'], 'BTRFS error (device {dev}): parent transid verify failed on logical 30638080 mirror 1 wanted 9 found 7']]);
        same('hippo why: … and something besides: damaged, never «only the log»', 'damaged', hippoWhyRun($b, $ini, 'disk1')['kind']);
        hippoWhySyslog($b, ['md2p1' => HIPPO_Y_SAID['log']]);
        same('hippo why: … said of another disk: not known here', 'unknown', hippoWhyRun($b, $ini, 'disk1')['kind']);
        hippoWhySyslog($b, [], "Jan  1 00:10:00 Tower kernel: BTRFS warning (device md1p1): failed to read log tree\n");
        same('hippo why: … said before the disks were mounted the last time: it doesn\'t count', 'unknown', hippoWhyRun($b, $ini, 'disk1')['kind']);
        unlink("{$b->tmp}/syslog");

        // read errors
        $x = hippoWhyRun($b, array_replace_recursive($ini, ['disk1' => ['numErrors' => '3']]), 'disk1');
        same('hippo why: counted errors: cable and power first, and the disk isn\'t read', [['reads', null, true], []], [$sum($x), $b->asked]);
        hippoWhySyslog($b, ['x' => ['I/O error, dev sdc, sector 2048 op 0x0:(READ) flags 0x0']]);
        same('hippo why: … the kernel counts them: the same', ['reads', []], [hippoWhyRun($b, $ini, 'disk1')['kind'], $b->asked]);
        hippoWhySyslog($b, ['x' => ['I/O error, dev sdcc, sector 2048 op 0x0:(READ) flags 0x0']]);
        same('hippo why: … another disk\'s: not this one', 'unknown', hippoWhyRun($b, $ini, 'disk1')['kind']);
        unlink("{$b->tmp}/syslog");
        $b->say['sdc']['spot'] = [1, ''];
        $x = hippoWhyRun($b, $ini, 'disk1');
        same('hippo why: it doesn\'t answer: asked once, then left alone', [['reads', null, true], ['spot sdc']], [$sum($x), $b->asked]);
        unset($b->say['sdc']);

        // 7: empty
        $b->disk('sdc', hippoMakeMbr(64, 1228703, 'new1'), [[1, 32768, 1228703 * 512]], $id, 630 << 20);
        $b->md(1, 'sdc', 32768, 1228703 * 512);
        @unlink($GLOBALS['hippoFile']);
        @unlink($GLOBALS['hippoFlashFile']);
        same('hippo why: a new disk, only its table on it: empty', ['empty', null, true], $sum(hippoWhyRun($b, $ini, 'disk1', 'unsure')));
        same('hippo why: … somebody saw a file system there: never called empty', ['unknown', 'zero', true], $sum(hippoWhyRun($b, $ini, 'disk1', 'lost')));
        $b->write('sdc1', intdiv(intdiv(1228703 * 512, HIPPO_WHY_SPOTS + 1) * 20, 65536) * 65536 + 5000, 'x');
        same('hippo why: … one byte somewhere in the middle: not empty', ['unknown', 'none', true], $sum(hippoWhyRun($b, $ini, 'disk1', 'unsure')));
        same('hippo why: all of it kept in RAM, and nothing runs any more', [true, null], [is_file(hippoWhyFile()), hippoExamRuns()]);
    } finally {
        $b->close();
    }
}

/** ZFS that runs elsewhere, pools of several disks, the disk's record */
function testHippoWhyPools(): void
{
    $b = new HippoBench(hardeningTmp('hippo-why-pools'));
    try {
        $ini = hippoBenchServer($b, ['tank' => HIPPO_Y_SHUT + ['uuid' => ''], 'disk1' => ['fsStatus' => 'Mounted']]);
        unset($ini['tank2']);
        hippoWhyPut($b, 'sdh', 'zfs', 'ata-MODEL_SERIAL-tank');
        $x = hippoWhyImage('zfs');
        $label = hippoWhyLabel(substr($x['start'], 0, HIPPO_ZFS_LABEL), 0);
        $pool = function (string $name, string $path, string $guid) use ($b, $label): void {
            exec('rm -rf ' . escapeshellarg("{$b->tmp}/kstat"));
            mkdir("{$b->tmp}/kstat/$name", 0700, true);
            file_put_contents("{$b->tmp}/kstat/$name/guid", "{$label['pool']}\n");
            file_put_contents("{$b->lab->tmp}/zpool.json", json_encode(['pools' => [$name => ['name' => $name, 'state' => 'ONLINE', 'pool_guid' => $label['pool'], 'vdevs' => [$name => ['name' => $name, 'vdev_type' => 'root', 'state' => 'ONLINE',
                'vdevs' => ['a' => ['name' => 'a', 'vdev_type' => 'disk', 'guid' => $guid, 'state' => 'ONLINE', 'path' => $path]]]]]]]));
            file_put_contents("{$b->lab->tmp}/zpool", "#!/bin/sh\necho \"\$@\" >> {$b->lab->tmp}/zpool.asked\ncat {$b->lab->tmp}/zpool.json\n");
            chmod("{$b->lab->tmp}/zpool", 0755);
        };
        same('hippo why: a ZFS pool nobody has imported reads right: not known why', ['unknown', 'whole'], (fn (array $x): array => [$x['kind'], $x['code']])(hippoWhyRun($b, $ini, 'tank')));
        $pool('alt', '/dev/sdh1', $label['dev']);
        $x = hippoWhyRun($b, $ini, 'tank');
        same('hippo why: ZFS runs this very disk under another name', ['imported', 'alt', true, 'status -j alt'], [$x['kind'], $x['other'] ?? null, $x['same'], trim((string) file_get_contents("{$b->lab->tmp}/zpool.asked"))]);
        $pool('alt', '/dev/sdx1', $label['dev']);
        same('hippo why: … the same number on another disk: a copy, and nobody says which one', ['unknown', 'number'], (fn (array $x): array => [$x['kind'], $x['code'] ?? null])(hippoWhyRun($b, $ini, 'tank')));
        $pool('tank', '/dev/sdh1', $label['dev']);
        same('hippo why: … under its own name: it runs, only not mounted', ['unknown', 'runs'], (fn (array $x): array => [$x['kind'], $x['code'] ?? null])(hippoWhyRun($b, $ini, 'tank')));
        $pool('alt', '/dev/sdh1', $label['dev']);
        @unlink("{$b->lab->tmp}/zpool.asked");
        file_put_contents("{$b->lab->tmp}/devs.ini", diskstateIniText(['dev1' => ['name' => 'dev1', 'device' => 'sdq', 'id' => 'X', 'rotational' => '1', 'spundown' => '1']]));
        same('hippo why: … a disk beside Unraid\'s places sleeps: ZFS isn\'t asked, it could be one of that pool\'s', ['number', false], [hippoWhyRun($b, $ini, 'tank')['code'] ?? null, is_file("{$b->lab->tmp}/zpool.asked")]);
        unlink("{$b->lab->tmp}/devs.ini");
        exec('rm -rf ' . escapeshellarg("{$b->tmp}/kstat"));

        // pools put together
        $one = fn (string $n, string $kind, array $more = []): array => $more + ['kind' => $kind, 'name' => $n, 'proof' => [], 'log' => []];
        $u = ['uuid' => 'u', 'devices' => 2];
        $is = fn (array $all, int $mates = 2): string => (fn (array $x): string => $x['kind'] . (isset($x['code']) ? ":{$x['code']}" : '') . ' ' . implode(',', $x['disks']))(hippoWhyAll($all, $mates));
        same('hippo why: a pool\'s disks put together', ['front b', 'unknown:mixed ', 'reads b', 'log a,b', 'unknown:missing ', 'unknown:none ', 'empty a,b', 'unknown:whole ', 'unknown:missing '], [
            $is([$one('a', 'fine'), $one('b', 'front')]), $is([$one('a', 'mark'), $one('b', 'front')]), $is([$one('a', 'damaged'), $one('b', 'reads')]),
            $is([$one('a', 'log', $u), $one('b', 'log', $u)]), $is([$one('a', 'log', $u)]), $is([$one('a', 'fine'), $one('b', 'empty')]), $is([$one('a', 'empty'), $one('b', 'empty')]), $is([$one('a', 'fine'), $one('b', 'fine')]), $is([$one('a', 'fine')])]);

        $u = ['uuid' => 'u', 'devices' => 3];
        same('hippo why: a pool that lacks a disk: said beside every answer', [true, true, true, true, false], array_map(fn (array $x): bool => $x['lacks'],
            [hippoWhyAll([$one('a', 'gone')], 2), hippoWhyAll([$one('a', 'front')], 2), hippoWhyAll([$one('a', 'damaged')], 2), hippoWhyAll([$one('a', 'log', $u), $one('b', 'log', $u)], 2), hippoWhyAll([$one('a', 'gone'), $one('b', 'fine')], 2)]));

        same('hippo why: btrfs itself says that it has more disks than are there: said with «damaged» too', [true, false], array_map(fn (array $x): bool => $x['lacks'],
            [hippoWhyAll([$one('a', 'damaged', $u), $one('b', 'fine', $u)], 2), hippoWhyAll([$one('a', 'damaged', ['devices' => 2] + $u), $one('b', 'fine', ['devices' => 2] + $u)], 2)]));

        // ZFS runs an array disk under a pool's name: over the array's own device, or past parity
        $array = hippoBenchServer($b, ['disk1' => HIPPO_Y_SHUT + ['fsType' => 'zfs']]);
        hippoWhyPut($b, 'sdc', 'zfs', 'ata-MODEL_SERIAL-disk1', 1);
        $past = [];
        foreach (['/dev/sdc1', '/dev/md1p1'] as $path) {
            $pool('alt', $path, $label['dev']);
            $x = hippoWhyRun($b, $array, 'disk1');
            $past[] = [$x['kind'], $x['past'] ?? null];
        }
        // encrypted: nobody looks inside, ZFS says itself which devices it runs — but it is asked only about pools that are no place of Unraid's
        $b->write('sdc1', 0, hippoMakeLuks2('aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee'));
        mkdir("{$b->tmp}/lab/block/md1p1/holders/dm-0/dm", 0700, true);
        file_put_contents("{$b->tmp}/lab/block/md1p1/holders/dm-0/dm/uuid", "CRYPT-LUKS2-aaaaaaaabbbb4ccc8dddeeeeeeeeeeee-md1p1\n");
        $crypt = [];
        foreach ([['alt', '/dev/dm-0'], ['alt', '/dev/sdx1'], ['tank', '/dev/dm-0']] as [$n, $path]) {
            $pool($n, $path, '1');
            @unlink("{$b->lab->tmp}/zpool.asked");
            $x = hippoWhyRun($b, array_replace_recursive($array, ['disk1' => ['fsType' => 'luks:zfs']]), 'disk1');
            $crypt[] = [$x['kind'], $x['code'] ?? $x['other'] ?? null, is_file("{$b->lab->tmp}/zpool.asked"), array_values(preg_grep('/ (?:dm-|md)/', $b->asked) ?: [])];
        }
        same('hippo why: an encrypted array disk that ZFS runs: found by the device ZFS names, without a look inside', [['imported', 'alt', true, []], ['unknown', 'inside', true, []], ['unknown', 'inside', false, []]], $crypt);
        exec('rm -rf ' . escapeshellarg("{$b->tmp}/lab/block/md1p1/holders"));
        same('hippo why: an array disk that ZFS runs: past parity or not', [['imported', true], ['imported', false]], $past);
        exec('rm -rf ' . escapeshellarg("{$b->tmp}/kstat"));

        // the record: only of this very disk — the same serial and the same size
        $ini = hippoBenchServer($b, ['disk1' => ['fsStatus' => 'Mounted']]);
        $size = hippoWhyPut($b, 'sdc', 'xfs', 'ata-MODEL_SERIAL-disk1', 1);
        $b->marks['md1p1'] = [[0, 4, 'e254d34f-7e88-4236-9184-4cf7aab5ca31']];
        $b->ini($ini);
        $b->exam();
        $shut = array_replace_recursive($ini, ['disk1' => HIPPO_Y_SHUT]);
        $b->write('sdc', 0, str_repeat("\0", 32768));
        $x = hippoWhyRun($b, $shut, 'disk1');
        same('hippo why: the table gone, a good copy in the disk\'s record: that is said, and the record knows that it is gone', ['gone', true, true, true], [$x['kind'], $x['record'], $x['same'], is_array($b->entry('MODEL_SERIAL-disk1')['gone'] ?? null)]);
        $f = hippoFile();
        $f['disks']['MODEL_SERIAL-disk1']['size'] = $size + 512;
        hippoFileKeep($f);
        same('hippo why: … a record of another size isn\'t this disk\'s', false, hippoWhyRun($b, $shut, 'disk1')['record']);
        $other = array_replace_recursive($shut, ['disk1' => ['id' => 'MODEL_SERIAL-else', 'idSb' => 'MODEL_SERIAL-else']]);
        same('hippo why: … nor one of another serial', false, hippoWhyRun($b, $other, 'disk1')['record']);
    } finally {
        $b->close();
    }
}

/** What speaks against an answer, and holds it back: every line here is a situation in which the wrong word could cost files */
function testHippoWhyAgainst(): void
{
    $b = new HippoBench(hardeningTmp('hippo-why-against'));
    try {
        $id = 'ata-MODEL_SERIAL-disk1';
        $ini = hippoBenchServer($b, ['disk1' => HIPPO_Y_SHUT + ['fsType' => 'auto']]);
        $as = fn (string $type): array => array_replace_recursive($ini, ['disk1' => ['fsType' => $type]]);
        $is = function (string $was = '', string $type = 'auto', string $sit = 'lost') use ($b, $as): string {
            $x = hippoWhyRun($b, $as($type), 'disk1', $sit, was: $was);
            return $x['kind'] . (isset($x['code']) ? ":{$x['code']}" : '') . ($x['same'] ? '' : ' WRITTEN');
        };
        $keys = fn (): array => array_column(hippoWhyKept()['disk1']['seen'][0]['proof'] ?? [], 0);

        // empty: only without a second copy of anything
        $bytes = 1228703 * 512;
        $blank = function () use ($b, $id, $bytes): void {
            $b->disk('sdc', hippoMakeMbr(64, 1228703, 'new1'), [[1, 32768, $bytes]], $id, 630 << 20);
            $b->md(1, 'sdc', 32768, $bytes);
            @unlink($GLOBALS['hippoFile']);
            @unlink($GLOBALS['hippoFlashFile']);
        };
        $blank();
        same('hippo why against: nothing but zeros, and he never saw it running: empty', 'empty', $is('', 'auto', 'unsure'));
        $b->write('sdc1', 64 * HIPPO_MIB, hippoWhySecond());
        same('hippo why against: … but btrfs\'s second copy stands 64 MiB in: not empty', 'unknown:trace', $is('', 'auto', 'unsure'));
        foreach ([1, 2, 3] as $n) {
            $blank();
            $b->write('sdc1', intdiv(intdiv($bytes, 4096) + 3, 4) * 4096 * $n, 'XFSB');
            same("hippo why against: … but XFS's copy at the beginning of its part $n: not empty", 'unknown:none', $is('', 'auto', 'unsure'));
        }
        $blank();
        $b->write('sdc', 0, str_repeat("\0", 512));
        $b->kernel('sdc', [], 630 << 20);
        $b->write('sdc', 32768 + 64 * HIPPO_MIB, hippoWhySecond());
        same('hippo why against: … the same on a disk without a table', 'unknown:none', $is('', 'auto', 'unsure'));
        $blank();
        same('hippo why against: … a type is set in Unraid and his memory has it: zeros, and no word of empty', 'unknown:zero', $is('xfs', 'xfs'));

        // damaged: somebody else has to know that it is this one
        $blank();
        $b->write('sdc1', 64 * HIPPO_MIB, hippoWhySecond());
        same('hippo why against: only btrfs\'s old second copy: damaged when it was btrfs, never when it was something else or nobody knows', ['damaged', 'unknown:trace', 'unknown:trace', 'unknown:trace', 'unknown:trace'],
            [$is('btrfs'), $is('xfs'), $is('', 'xfs'), $is('luks:btrfs'), $is()]);
        foreach (['mdraid' => [4096, "\xfc\x4e\x2b\xa9"], 'swap' => [4086, 'SWAPSPACE2']] as $type => [$at, $mark]) {
            hippoWhyPut($b, 'sdc', 'xfs-bad-crc', $id, 1);
            $b->write('sdc1', $at, $mark);
            same("hippo why against: a broken XFS and the mark of $type: not «damaged»", 'unknown:marks', $is('xfs'));
            hippoWhyPut($b, 'sdc', 'xfs-over-zfs', $id, 1);
            $b->write('sdc1', $at, $mark);
            same("hippo why against: a live XFS, ZFS's old mark and the one of $type: not «an old mark»", 'unknown:marks', $is());
        }
        hippoWhyPut($b, 'sdc', 'xfs-bad-crc', $id, 1);
        same('hippo why against: a broken XFS alone: damaged when it was XFS, else only a trace', ['damaged', 'unknown:trace', 'unknown:trace'], [$is('xfs'), $is('btrfs'), $is()]);
        hippoWhyPut($b, 'sdc', 'xfs-over-zfs', $id, 1);
        same('hippo why against: an old mark beside a live XFS, but the place had btrfs: not the old mark', 'unknown:marks', $is('btrfs'));

        // the old mark is the cause only when the kernel says nothing else
        foreach (['Filesystem has duplicate UUID 7e3c6f8b-42b5-4a8e-90cf-f340ea045718 - can\'t mount', 'Superblock has unknown incompatible features (0x40) enabled.',
                  'Mounting V5 Filesystem 7e3c6f8b-42b5-4a8e-90cf-f340ea045718', 'Ending clean mount', 'some words nobody has heard yet'] as $i => $line) {
            hippoWhySyslog($b, ['md1p1' => ["XFS ({dev}): $line"]]);
            same('hippo why against: an old mark, but the kernel ' . ($i < 2 ? 'gives another reason: ' : 'has tried XFS already, and gave no reason he knows: ') . substr($line, 0, 30), [$i < 2 ? 'unknown:refused' : 'unknown:tried', 1], [$is(), count(hippoWhyKept()['disk1']['seen'][0]['log'])]);
        }
        unlink("{$b->tmp}/syslog");
        $errs = 'BTRFS info (device sdh1): bdev /dev/sdh1 errs: wr 0, rd 0, flush 0, corrupt 3, gen 0';
        $log = array_map(fn (string $l): string => str_replace('{dev}', 'sdh1', $l), HIPPO_Y_SAID['log']);
        same('hippo why against: btrfs had counted errors on that disk before: never «only the log»; those counters alone say nothing of today', ['log', 'other', null], [hippoWhySays($log), hippoWhySays([$errs, ...$log]), hippoWhySays([$errs])]);

        // no table: what lies there must be today's
        $shape = function (string $case = 'xfs') use ($b, $id): void {
            hippoWhyPut($b, 'sdc', $case, $id, 1);
            $b->write('sdc', 0, str_repeat("\0", 32768));
        };
        $shape();
        same('hippo why against: the table gone, XFS there: only if it is the one somebody knows; else the running server\'s layout is the last one there is', ['gone', 'gone', 'unknown:layout', 'unknown:layout', 'unknown:layout'], [$is('xfs'), $is('', 'xfs'), $is('btrfs'), $is('luks:xfs'), $is()]);
        $b->kernel('sdc', [], (int) filesize("{$b->tmp}/dev/sdc"));
        same('hippo why against: … and the server knows none either: what he saw', ['gone', 'gone', 'unknown:other', 'unknown:other', 'unknown:trace'], [$is('xfs'), $is('', 'xfs'), $is('btrfs'), $is('luks:xfs'), $is()]);
        $b->write('sdc', HIPPO_MIB, substr(hippoWhyImage('xfs-v4')['start'], 0, 300 << 10));
        same('hippo why against: … two places where one begins: not which', 'unknown:trace', $is('xfs'));
        $img = hippoWhyImage('xfs');
        $size = 2048 * 512 + $img['size'] + HIPPO_MIB;
        $gpt = function () use ($b, $id, $img, $size): void {
            $b->disk('sdc', hippoMakeGpt([[2048, 2048 + intdiv($img['size'], 512) - 1]], $size), [[1, HIPPO_MIB, $img['size']]], $id, $size);
            $b->md(1, 'sdc', HIPPO_MIB, $img['size']);
            $b->write('sdc1', 0, $img['start']);
        };
        $gpt();
        $b->write('sdc', 0, str_repeat("\0", 17408));
        same('hippo why against: only the table\'s beginning gone: the same', ['front', 'unknown:layout', 'unknown:layout'], [$is('xfs'), $is('btrfs'), $is()]);
        $b->kernel('sdc', [], $size);
        same('hippo why against: … the same', ['front', 'unknown:other', 'unknown:trace'], [$is('xfs'), $is('btrfs'), $is()]);
        $gpt();
        $b->write('sdc', 600, "\7\7");
        $b->write('sdc', $size - 512, str_repeat("\0", 512));
        $b->kernel('sdc', [], $size);
        same('hippo why against: the beginning of a GPT still stands, only broken: never «it is missing»', ['unknown:trace', true], [$is('xfs'), in_array('table_torn', $keys(), true)]);
        // … of another sector size, or for a longer disk: an adapter
        hippoWhyPut($b, 'sdc', 'xfs', $id, 1);
        $n = (int) filesize("{$b->tmp}/dev/sdc");
        $b->write('sdc', 0, substr(hippoMakeGpt([[256, 1000]], 630 << 20, 4096)[0], 0, 32768));
        $b->kernel('sdc', [], $n);
        same('hippo why against: a whole table for sectors of another size: never «it is missing»', ['unknown:adapter', ['table_odd']], [$is('xfs'), $keys()]);
        hippoWhyPut($b, 'sdc', 'xfs', $id, 1);
        $b->write('sdc', 0, substr(hippoMakeMbr(64, intdiv($n, 512) + 4096)[0], 0, 512));
        $b->kernel('sdc', [], $n);
        same('hippo why against: … nor one that only reaches beyond the disk\'s end', ['unknown:adapter', ['table_odd']], [$is('xfs'), $keys()]);

        // the running server has the right table, and the disk another one
        hippoWhyPut($b, 'sdc', 'xfs', $id, 1);
        $b->write('sdc', 0, substr(hippoMakeMbr(2048, 1000000)[0], 0, 512));
        same('hippo why against: the server\'s own partition has the file system, the table on the disk leads nowhere: no word of a restart, and where it lies is written down', ['unknown:layout', ['n' => 1, 'at' => 32768, 'bytes' => $img['size']]],
            [$is('xfs'), array_column(hippoWhyKept()['disk1']['seen'][0]['proof'], 1, 0)['kernel_part'] ?? null]);
        $b->write('sdc', HIPPO_MIB, substr(hippoWhyImage('xfs-v4')['start'], 0, 300 << 10));
        same('hippo why against: … the same when one begins at both places: nobody knows which one is today\'s', 'unknown:layout', $is('xfs'));
        $b->write('sdc', 32768, str_repeat("\0", 2 * HIPPO_MIB));
        same('hippo why against: … the same when he finds nothing at either place', 'unknown:layout', $is('xfs'));
        hippoWhyPut($b, 'sdc', 'xfs', $id, 1);
        $b->kernel('sdc', [[1, HIPPO_MIB, $n - 2 * HIPPO_MIB]], $n);
        same('hippo why against: a find the place\'s own type speaks against: no restart either', ['kernel', 'unknown:layout'], [$is('xfs'), $is('btrfs')]);

        // LUKS: alive only with its whole header
        $uuid = 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee';
        $luks = function (?string $change = null) use ($b, $uuid): void {
            hippoWhyPut($b, 'sdc', 'xfs', 'ata-MODEL_SERIAL-disk1', 1);
            $b->write('sdc1', 0, str_pad(hippoMakeLuks2($uuid), HIPPO_MIB, "\0"));
            foreach ($change === null ? [] : [5000, 16384 + 5000] as $at) {
                $b->write('sdc1', $at, $change);
            }
        };
        $luks();
        same('hippo why against: an encrypted disk, its header whole', ['unknown:closed', true], [$is('luks:xfs', 'luks:xfs'), in_array('luks_live', $keys(), true)]);
        $b->write('sdc', 0, str_repeat("\0", 32768));
        $x = hippoWhyRun($b, $as('luks:xfs'), 'disk1', was: 'luks:xfs');
        same('hippo why against: … its table gone: found by it', ['gone', 'luks'], [$x['kind'], $x['fs'] ?? null]);
        $luks('broken');
        same('hippo why against: … its header broken in both copies: that is what he says', ['unknown:head', true], [$is('luks:xfs', 'luks:xfs'), in_array('luks_torn', $keys(), true)]);
        $b->write('sdc', 0, str_repeat("\0", 32768));
        same('hippo why against: … and the table gone too: a broken header proves no place, and the running server still knows one', 'unknown:layout', $is('luks:xfs', 'luks:xfs'));
        // one of its two copies is enough to open it
        foreach (['the second' => [16384 + 5000, 'broken'], 'the first' => [5000, 'broken'], 'the first, its mark too' => [0, str_repeat("\0", 4096)]] as $what => [$at, $bytes]) {
            $luks();
            $b->write('sdc1', $at, $bytes);
            same("hippo why against: $what of the header's two copies broken: it still opens, and that is what he says", ['unknown:half', true], [$is('luks:xfs', 'luks:xfs'), in_array('luks_half', $keys(), true)]);
        }
        same('hippo why against: … the advice stays the one for a disk that is closed', false, isset(HIPPO_WHY_HOLD['half']) || isset(HIPPO_WHY_HOLD['closed']));
        hippoWhyPut($b, 'sdc', 'xfs', $id, 1);
        $b->write('sdc1', 16384, substr(hippoMakeLuks2($uuid), 16384, 16384));
        same('hippo why against: a live XFS over the rest of an old LUKS: no encrypted disk, and two kinds of signs', 'unknown:marks', $is('xfs'));
        $luks();
        mkdir("{$b->tmp}/lab/block/md1p1/holders/dm-0/dm", 0700, true);
        file_put_contents("{$b->tmp}/lab/block/md1p1/holders/dm-0/dm/uuid", 'CRYPT-LUKS2-' . str_replace('-', '', $uuid) . "-md1p1\n");
        @mkdir("{$b->tmp}/lab/block/dm-0", 0700, true);
        file_put_contents("{$b->tmp}/lab/block/dm-0/size", '1228000');
        same('hippo why against: an open one of the array: what is inside lies on the array\'s device and isn\'t read', ['unknown:inside', []], [$is('luks:xfs', 'luks:xfs'), array_values(preg_grep('/ (?:dm-|md)/', $b->asked) ?: [])]);
        $b->write('sdc1', 5000, 'broken');
        same('hippo why against: … one copy broken, and open: as before', 'unknown:inside', $is('luks:xfs', 'luks:xfs'));
        $b->write('sdc1', 16384 + 5000, 'broken');
        same('hippo why against: … both broken, and still open: that goes first, for once closed it never opens again', ['unknown:held', true], [$is('luks:xfs', 'luks:xfs'), in_array('luks_torn', $keys(), true)]);
        $b->write('sdc1', 0, str_repeat("\0", HIPPO_MIB));
        same('hippo why against: … nothing of the header left: the same', ['unknown:held', true], [$is('luks:xfs', 'luks:xfs'), in_array('luks_none', $keys(), true)]);
        $b->write('sdc', 0, str_repeat("\0", 32768));
        same('hippo why against: … the table gone as well: still that first', 'unknown:held', $is('luks:xfs', 'luks:xfs'));
        $part = array_column(hippoWhyBoard(['kind' => 'unknown', 'code' => 'held', 'fs' => '', 'disks' => []], ['name' => 'disk1', 'id' => 'S', 'fs' => ''], false, false), 0);
        same('hippo why against: … not restarting stands first, and the files are copied now', ['@why_hold', true], [$part[0], in_array('@why_copy', $part, true)]);

        // a pool's disk, and nobody knows which of the kernel's partitions is its own
        $ini = hippoBenchServer($b, ['tank' => HIPPO_Y_SHUT + ['uuid' => '', 'deviceSb' => '']]);
        unset($ini['tank2']);
        $size = hippoWhyPut($b, 'sdh', 'zfs', 'ata-MODEL_SERIAL-tank');
        $b->kernel('sdh', [[1, HIPPO_MIB, 64 * HIPPO_MIB], [2, 128 * HIPPO_MIB, 64 * HIPPO_MIB]], $size);
        $x = hippoWhyRun($b, $ini, 'tank');
        same('hippo why against: several partitions in the kernel, none known as this pool\'s: no word of a restart', ['unknown', 'layout'], [$x['kind'], $x['code'] ?? null]);
    } finally {
        $b->close();
    }
}

/** The disk's record afterwards: read from the disk itself, after the answer was kept, and never filled from a disk nobody saw running */
function testHippoWhyRecord(): void
{
    $b = new HippoBench(hardeningTmp('hippo-why-record'));
    try {
        $ini = hippoBenchServer($b, ['disk1' => ['fsType' => 'auto']]);
        $shut = array_replace_recursive($ini, ['disk1' => HIPPO_Y_SHUT]);
        hippoWhyPut($b, 'sdc', 'xfs-over-zfs', 'ata-MODEL_SERIAL-disk1', 1);
        $b->marks['md1p1'] = [[0, 4, '7e3c6f8b-42b5-4a8e-90cf-f340ea045718']];
        $b->ini($ini);
        $b->exam();
        $was = $b->entry('MODEL_SERIAL-disk1');
        $seen = null;
        $b->open['table sdc'] = function () use (&$seen): void { $seen = hippoWhyKept()['disk1']['kind'] ?? null; };
        $x = hippoWhyRun($b, $shut, 'disk1');
        $now = $b->entry('MODEL_SERIAL-disk1');
        same('hippo why record: a disk he knows: read anew, and nobody asked the array\'s device, which would wake all others', ['mark', true, []], [$x['kind'], in_array('table sdc', $b->asked, true), array_values(preg_grep('/ (?:dm-|md)/', $b->asked) ?: [])]);
        same('hippo why record: … his answer stood already when that began', 'mark', $seen);
        same('hippo why record: … its mark and number as they were', [[[0, '58465342']], $was['uuid'], null], [$now['marks'], $now['uuid'], $now['mark']]);
        $b->write('sdc1', 0, str_repeat("\0", HIPPO_MIB));
        $b->write('sdc1', 629095936 - HIPPO_MIB, str_repeat("\0", HIPPO_MIB));
        hippoWhyRun($b, $shut, 'disk1');
        same('hippo why record: … the mark gone: the good one stays, and that it is gone is known', [[[0, '58465342']], []], [$b->entry('MODEL_SERIAL-disk1')['marks'], $b->entry('MODEL_SERIAL-disk1')['mark']['marks'] ?? null]);
        // the folder for it full or gone
        hippoWhyPut($b, 'sdc', 'xfs-over-zfs', 'ata-MODEL_SERIAL-disk1', 1);
        $file = $GLOBALS['hippoFile'];
        $GLOBALS['hippoFile'] = "{$b->tmp}/nowhere/file.json";
        $x = hippoWhyRun($b, $shut, 'disk1');
        same('hippo why record: the record can\'t be written: his answer stands all the same, never «the disk doesn\'t answer»', ['mark', true], [$x['kind'], in_array('table sdc', $b->asked, true)]);
        $GLOBALS['hippoFile'] = $file;
        $f = hippoFile();
        $f['disks']['MODEL_SERIAL-disk1'] = ['sector' => 4096, 'uuid' => 'e254d34f-7e88-4236-9184-4cf7aab5ca31'] + $f['disks']['MODEL_SERIAL-disk1'];
        hippoFileKeep($f);
        hippoWhyPut($b, 'sdc', 'xfs', 'ata-MODEL_SERIAL-disk1', 1);
        $b->write('sdc', 0, str_repeat("\0", 32768));
        $x = hippoWhyRun($b, $shut, 'disk1');
        same('hippo why record: a table kept for sectors of another size isn\'t this disk\'s', ['gone', false], [$x['kind'], $x['record'] ?? null]);
        // an entry from before 2.1.2 doesn't say whether he ever saw the disk mounted: then its number alone proves nothing
        $had = $f['disks']['MODEL_SERIAL-disk1']['ran'] ?? null;
        $b->kernel('sdc', [], (int) filesize("{$b->tmp}/dev/sdc"));
        $old = function (bool $ran) use ($b, $shut): string {
            $f = hippoFile();
            $f['disks']['MODEL_SERIAL-disk1'] = ($ran ? ['ran' => true] : []) + array_diff_key($f['disks']['MODEL_SERIAL-disk1'], ['ran' => 1]);
            hippoFileKeep($f);
            $x = hippoWhyRun($b, $shut, 'disk1');
            return $x['kind'] . (isset($x['code']) ? ":{$x['code']}" : '');
        };
        same('hippo why record: the record speaks for a file system only when he saw the disk mounted', [true, 'gone', 'unknown:trace'], [$had, $old(true), $old(false)]);

        // the table is good and only the server needs a start, or an adapter shows the disk otherwise: the record isn't told that the table is gone
        $b->open = [];
        foreach (['kernel', 'adapter'] as $what) {
            @unlink($file);
            @unlink($GLOBALS['hippoFlashFile']);
            $size = hippoWhyPut($b, 'sdc', 'xfs', 'ata-MODEL_SERIAL-disk1', 1);
            $b->marks['md1p1'] = [[0, 4, 'e254d34f-7e88-4236-9184-4cf7aab5ca31']];
            $b->ini($ini);
            $b->exam();
            $b->kernel('sdc', $what === 'kernel' ? [[1, HIPPO_MIB, $size - 2 * HIPPO_MIB]] : [], $size);
            $what === 'adapter' && $b->write('sdc', 0, substr(hippoMakeGpt([[256, 1000]], 630 << 20, 4096)[0], 0, 32768));
            $x = hippoWhyRun($b, $shut, 'disk1');
            $e = $b->entry('MODEL_SERIAL-disk1');
            // (a server that works with an old table is asked for the good one all the same: that it stands there is what the record then knows)
            same("hippo why record: … $what: the record stays as it was", [$what, true, null, $what === 'kernel'], [$x['code'] ?? $x['kind'], is_array($e['table']), $e['gone'], in_array('table sdc', $b->asked, true)]);
        }

        // never seen running: nothing on it is taken for the good one
        foreach (['xfs-over-zfs' => 'auto', 'luks' => 'luks:xfs'] as $case => $type) {
            @unlink($file);
            @unlink($GLOBALS['hippoFlashFile']);
            exec('rm -rf ' . escapeshellarg($GLOBALS['hippoHeadsDir']));
            hippoWhyPut($b, 'sdc', 'xfs-over-zfs', 'ata-MODEL_SERIAL-disk1', 1);
            hippoFileKeep(['heads' => true] + hippoFile());
            $case === 'luks' && $b->write('sdc1', 0, str_pad(hippoMakeLuks2('aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee'), HIPPO_MIB, "\0"));
            $take = function (array $i) use ($b): array {
                $b->ini($i);
                hippoExamDisk('disk1', hippoFileDisks($i)['disk1'], 'ata-MODEL_SERIAL-disk1', "{$b->tmp}/lab/block");
                $e = $b->entry('MODEL_SERIAL-disk1') ?? [];
                return [is_array($e['table'] ?? null), $e['uuid'] ?? '', $e['marks'] ?? [], count(glob("{$GLOBALS['hippoHeadsDir']}/*") ?: []), $e['blind'] ?? false, $e['ran'] ?? false];
            };
            $typed = ['disk1' => ['fsType' => $type]];
            same("hippo why record: $case: a disk that could never be mounted here: no table, mark or number of it goes into the record as the good one, and that is said; a whole header is copied all the same, it may be the only one", [false, '', [], $case === 'luks' ? 1 : 0, true, false], $take(array_replace_recursive($shut, $typed)));
            same("hippo why record: … $case: a second time neither", [false, '', [], $case === 'luks' ? 1 : 0, true, false], $take(array_replace_recursive($shut, $typed)));
            same("hippo why record: … $case: once it runs: as ever", [true, false, true], (fn (array $x): array => [$x[0], $x[4], $x[5]])($take(array_replace_recursive($ini, $typed))));
        }
    } finally {
        $b->close();
    }
}

/** What the page gets: when the button is there, the title and board of a known cause, and when an answer is over; the button refused */
function testHippoWhyPage(): void
{
    $b = new HippoBench(hardeningTmp('hippo-why-page'));
    try {
        $now = time();
        $b->lab->facts = [];
        $ini = hippoBenchServer($b);
        hippoWhyPut($b, 'sdc', 'xfs-over-zfs', 'ata-MODEL_SERIAL-disk1', 1);
        $shut = array_replace_recursive($ini, ['disk1' => HIPPO_Y_SHUT + ['fsType' => 'auto']]);
        $look = fn (array $i, array $var = []): array => $b->lab->look($i, $now, var: $var)['disk1'];
        $case = fn (array $p): array => array_values(array_filter($p['cases'], fn (array $c): bool => in_array($c['sit'], ['lost', 'lost_place', 'unsure', 'emulated', 'retyped', 'locked'], true)))[0] ?? [];
        $keys = fn (array $c): array => array_column($c['board']['parts'] ?? [], 0);
        $look($ini);
        $c = $case($look($shut));
        same('hippo why: can\'t be mounted: the button, as the first step, and everything else as it was', [true, '@why_first', ['@diag_too', 'lost'], false], [$c['ask'] ?? false, $keys($c)[0], array_slice($keys($c), 1, 2), isset($c['why'])]);
        same('hippo why: a disk that is mounted: no button', [], array_filter($look($ini)['cases'], fn (array $c): bool => isset($c['ask'])));
        $c = $case($look(array_replace_recursive($shut, ['disk1' => ['status' => 'DISK_NP_DSBL', 'numErrors' => '0']])));
        same('hippo why: computed from parity: no button, it would wake every other disk', [false, false], [$c['ask'] ?? false, in_array('@why_first', $keys($c), true)]);
        $x = hippoWhyRun($b, $shut, 'disk1');
        $c = $case($look($shut));
        same('hippo why: found: its own board — nothing that deletes a mark, the type set to XFS', ['mark', ['@format', 'format', '@why_marks', '@diag_too', '@why_type', '@why_type_back'], false, true], [$c['why']['kind'] ?? null, $keys($c), $c['board']['calm'], $c['ask'] ?? false]);
        same('hippo why: … the type was changed since: looked for anew', false, isset($case($look(array_replace_recursive($shut, ['disk1' => ['fsType' => 'btrfs']])))['why']));
        same('hippo why: … another disk in its place: not about that one', false, isset($case($look(array_replace_recursive($shut, ['disk1' => ['id' => 'MODEL_SERIAL-else', 'idSb' => 'MODEL_SERIAL-else']])))['why']));
        $x = hippoWhyRun($b, $shut, 'disk1', 'lost', ['sbEvents' => '41']);
        same('hippo why: … the array was started anew since: looked for anew', [true, false], [isset($case($look($shut, ['sbEvents' => '41']))['why']), isset($case($look($shut, ['sbEvents' => '43']))['why'])]);
        // as on a real server (Unraid 7.4.1): a clean stop and start leaves the array's own counter and time as they are, only the office's event scripts say so
        file_put_contents(WATCH_ARRAY_EVENTS, "1798770627 stop\n1798770643 start\n");
        $x = hippoWhyRun($b, $shut, 'disk1', 'lost', ['sbEvents' => '51']);
        $one = isset($case($look($shut, ['sbEvents' => '51']))['why']);
        file_put_contents(WATCH_ARRAY_EVENTS, "1798770742 stop\n1798770757 start\n", FILE_APPEND);
        same('hippo why: … stopped and started without a trace in Unraid\'s own counter: looked for anew', [true, false], [$one, isset($case($look($shut, ['sbEvents' => '51']))['why'])]);
        unlink(WATCH_ARRAY_EVENTS);
        // a real ZFS with an old XFS mark, on a place that had XFS before: XFS's check is never the advice
        hippoWhyPut($b, 'sdc', 'zfs-over-xfs', 'ata-MODEL_SERIAL-disk1', 1);
        $x = hippoWhyRun($b, $shut, 'disk1');
        $c = $case($look($shut));
        same('hippo why: a real ZFS behind an old XFS mark: not known, and no step that would touch either', ['unknown', 'real', ['@format', 'format', '@why_marks', '@diag_too', '@why_ask']], [$c['why']['kind'] ?? null, $c['why']['code'] ?? null, $keys($c)]);
        // the boards, each by its keys
        $board = fn (string $kind, array $x = [], bool $many = false, bool $sheet = false): array => array_column(hippoWhyBoard($x + ['kind' => $kind, 'fs' => 'xfs', 'disks' => ['disk1']], ['name' => 'disk1', 'id' => 'S', 'fs' => 'xfs'], $many, $sheet), 0);
        same('hippo why: whatever it is, the Format button is warned of', [], array_values(array_filter(HIPPO_WHY, fn (string $k): bool => !in_array('format', $board($k), true))));
        same('hippo why: damaged: Unraid\'s own check; several at once: cables and power before it, and the diagnostics before both', [true, false, ['diag', '@why_cables']],
            [in_array('check', $board('damaged'), true), in_array('@why_cables', $board('damaged'), true), array_slice($d = $board('damaged', [], true), (int) array_search('diag', $d, true), 2)]);
        same('hippo why: the table gone: the record\'s sheet when it has the way back, else the forum', ['@sheet', '@why_ask'], [array_reverse($board('gone', [], false, true))[0], array_reverse($board('gone'))[0]]);
        same('hippo why: empty, and others can\'t be mounted either: those first', [true, false], [in_array('@why_others', $board('empty', [], true), true), in_array('@why_others', $board('empty'), true)]);
        same('hippo why: empty: he never says that formatting is right', false, in_array('format_only', $board('empty'), true));
        same('hippo why: the old mark inside an encrypted disk: the encrypted type; and both times what to do when Unraid still can\'t mount it', [['@why_type_luks', '@why_type_back'], ['@why_type', '@why_type_back']], [array_slice($board('mark', ['luks' => true]), -2), array_slice($board('mark'), -2)]);
        same('hippo why: only the running server knows the layout: leave it running; an adapter: connect it directly', [true, false, true], [in_array('@why_hold', $board('unknown', ['code' => 'layout']), true), in_array('@why_restart', $board('unknown', ['code' => 'layout']), true),
            in_array('@why_direct', $board('unknown', ['code' => 'adapter']), true)]);
        $pool = array_column(hippoWhyBoard(['kind' => 'log', 'fs' => 'btrfs', 'disks' => []], ['name' => 'tank', 'id' => 'S', 'fs' => 'btrfs'], false, false), 0);
        same('hippo why: btrfs\'s log: a pool keeps all its disks; an array disk is no pool', [true, false], [in_array('@why_members', $pool, true), in_array('@why_members', $board('log'), true)]);
        same('hippo why: btrfs\'s log: it stays until the files are copied, and copying them is the first step', [['@why_log', '@why_log_copy', '@diag_too'], false], [array_slice($pool, -3), in_array('@why_ask', $pool, true)]);
        foreach (['de', 'en', 'fr', 'it', 'es'] as $lang) {
            $l = langFile(OFFICE_WEB . "/desks/hippocrash/lang/$lang.json");
            same("hippo why: $lang: the type: back to «auto» when it doesn't help", true, str_contains($l['board.why_type_back'], '«auto»') && str_contains($l['board.why_type_back'], '«Unmountable»'));
            // what it means for the user, never what was measured in the lab
            same("hippo why: $lang: no sentence tells of our trials", [], array_keys(preg_grep('/\b(?:Labor|erprobt|im Versuch|in our trial|in the lab|was tried on|laboratoire|notre essai|été essayé|laboratorio|nostra prova|stato provato|nuestra prueba|Está probado)\b|7\.4\.\d|695/u', $l)));
        }
        // asked for
        $no = function (callable $f): string { try { $f(); return ''; } catch (Problem $e) { return $e->getMessage(); } };
        $began = [];
        $ask = function (string $place) use ($no, &$began): string { return $no(function () use ($place, &$began): void { hippoWhyAsk($place, function (string $p) use (&$began): void { $began[] = $p; }); }); };
        $b->ini($shut);
        same('hippo why: the button begins it for that place alone; a mounted one isn\'t read', ['', 'not_there', 'not_there', ['disk1']], [$ask('disk1'), $ask('tank'), $ask('nope'), $began]);
        $b->ini($shut, ['fsState' => 'Stopped']);
        same('hippo why: … not while the array is stopped', 'not_now_array', $ask('disk1'));
        $b->ini($shut);
        $lock = fopen(hippoExamLock(), 'c');
        flock($lock, LOCK_EX);
        same('hippo why: … nor beside an examination', 'exam_runs', $ask('disk1'));
        fclose($lock);
        // let go in between: nothing is kept
        hippoWhyKeep('disk1', null, $shut, hippoWhyStart([]));
        hippoWhyJob(['disk1'], $b->paths(), fn (): array => ['patients' => []], fn (): bool => false);
        same('hippo why: whoever doesn\'t work here looks at nothing', [], hippoWhyKept());
    } finally {
        $b->close();
    }
}

/** His words for it: every answer, every sign has its sentence, and every sentence its place in the code */
function testHippoWhyWords(): void
{
    $src = (string) file_get_contents(OFFICE_DIR . '/agent/desks/hippocrash-why.php');
    $js = (string) file_get_contents(OFFICE_WEB . '/desks/hippocrash/desk.js');
    $de = langFile(OFFICE_WEB . '/desks/hippocrash/lang/de.json');
    $of = fn (string $pre): array => array_map(fn (string $k): string => substr($k, strlen($pre)), array_values(array_filter(array_keys($de), fn (string $k): bool => str_starts_with($k, $pre))));
    same('hippo why words: a title and a text for every cause', [[], []], [array_values(array_diff(HIPPO_WHY, $of('found.title.'))), array_values(array_diff(HIPPO_WHY, $of('found.')))]);
    $loose = fn (string $pre, array $besides): array => array_values(array_filter(array_diff($of($pre), $besides), fn (string $k): bool => !str_contains($src, "'$k'")));
    same('hippo why words: every sign and every «I don\'t know» stands in the code', [[], []], [$loose('seen.', ['title', 'log']), $loose('found.code.', [])]);
    preg_match_all("/\\['(\\w+)', \\[/", $src, $m);
    preg_match_all("/(?:'code' => |\\\$no\\()'(\\w+)'/", $src, $n);
    $n[1] = [...$n[1], ...array_keys(HIPPO_WHY_HOLD)];               // (`none`: nothing was seen that could be said)
    same('hippo why words: … and every one in the code has its sentence', [[], []], [array_values(array_diff($m[1], $of('seen.'))), array_values(array_diff($n[1], $of('found.code.'), ['none']))]);
    same('hippo why words: he offers to mend nothing', [], array_values(array_filter(array_keys($de), fn (string $k): bool => preg_match('/^(?:found|seen)\./', $k) === 1 && preg_match('/reparier|heilen|beheben|operier/iu', implode(' ', (array) $de[$k])) === 1 && $k !== 'found.code.real')));
    // of a LUKS header only its first part carries a checksum: nobody may read there that all of it is right
    $head = ['de' => 'Kopf des Schlüsselbereichs', 'en' => 'beginning of the header', 'fr' => "début de l'en-tête", 'it' => "inizio dell'header", 'es' => 'principio de la cabecera'];
    foreach ($head as $lang => $part) {
        $l = langFile(OFFICE_WEB . "/desks/hippocrash/lang/$lang.json");
        same("hippo why words: $lang: he says which part of the header he means", [], array_values(array_filter(['seen.luks_live', 'seen.luks_torn', 'seen.luks_half'], fn (string $k): bool => !str_contains($l[$k], $part))));
    }
    check('hippo why words: the button asks for it', str_contains($js, "begin('why', 'why', { disk: p.name, id: p.id })"));
}
