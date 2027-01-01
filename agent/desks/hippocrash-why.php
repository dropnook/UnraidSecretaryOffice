<?php
declare(strict_types=1);

/*
 * «Investigate»: why can't this disk be mounted? Only on the user's click, one disk or pool at a time, and he only looks: every byte comes through hippoAsk() (`start` and `spot`: dd past the page
 * cache, HIPPO_ASKS), the rest from RAM — the kernel's partitions, its lines in the syslog, the pools ZFS has imported. Nothing is mounted, no tool that could mend anything is started, and he offers
 * to mend nothing: he says what it is, whether the files are probably still there, what to leave alone, and the next safe step.
 *
 * An array disk is read as itself (sdX), never through the array's device (mdXp1) nor through what is open on top of that: those compute what they can't read from all other disks, and would wake
 * them. That goes for bringing its record up to date afterwards, too. A disk with counted errors isn't read at all.
 *
 * What he knows (HIPPO_WHY). Each needs two signs that don't come from one another, and NOTHING may speak against it: no foreign mark, no second copy, no record, no type set in Unraid that names another
 * file system. Otherwise it is `unknown` — better «I don't know» once too often than advice that costs files. All recorded on images (tests/fixtures/hippowhy, Unraid 7.4.0, 2027-01-01):
 *   mark      a live XFS (superblock, both allocation headers and the root folder's entry read right), the type on «auto», and beside it the mark of a ZFS from before. Two marks alone say nothing: on a real
 *             ZFS disk an old XFS mark may stand in front (its root folder is gone then, and ZFS's first label reads right). The root folder must lie where ZFS's first label would: only one can be alive.
 *             And the kernel wrote no line of XFS's on it: otherwise it did take it for XFS, and something else stopped it
 *   kernel    the table on the disk is good and a file system lives where it says; the running server still works with another one, and nothing stands where that one points
 *   front     the table's beginning is damaged, its second copy at the disk's end reads right (GPT) · gone  no table at all. Both: and the file system lies there that Unraid, his memory, or the record of a disk he saw mounted know
 *   imported  ZFS runs this very disk already in a pool: the same number, and the disk among its devices. An encrypted disk of the array: ZFS names the device it is open as
 *   log       btrfs: the superblock reads right, every device is there, and the kernel stopped at the log of the last seconds, at nothing else
 *   damaged   the file system's own beginnings read wrong and somebody else knows that it is this one — or it is alive and the kernel says that it is broken
 *   reads     the disk or the way to it fails: errors counted, or it didn't answer
 *   empty     nothing but zeros at the beginning, at the end, where file systems keep second copies of their beginnings and at HIPPO_WHY_SPOTS places between, on a disk nobody knows a file system of
 *
 * The answer lies in RAM (hippoWhyFile()): place => {id, t, kind, …}. It holds as long as this disk is there, can't be mounted and the array wasn't started anew
 */

const HIPPO_WHY_JOB   = 'hippocrash-why';
const HIPPO_WHY       = ['mark', 'kernel', 'front', 'gone', 'imported', 'log', 'damaged', 'reads', 'empty'];
/** What he can't explain and the office's usual advice — stop the array, let Unraid check the file system — could make worse: code => what to leave alone or to do besides the diagnostics and the forum */
const HIPPO_WHY_HOLD  = ['real' => '@why_marks', 'marks' => '@why_marks', 'trace' => '@why_marks', 'other' => '@why_marks', 'zero' => '@why_table', 'layout' => '@why_hold', 'adapter' => '@why_direct', 'refused' => '', 'tried' => '@why_marks', 'head' => '@why_table', 'held' => '@why_hold'];
const HIPPO_WHY_WAIT  = 300;               // s: all of it
const HIPPO_WHY_SPOTS = 48;                // places of 64 KiB read before a disk is called empty
const HIPPO_WHY_LOG   = 4 << 20;           // bytes: so much of the syslog's end is read
const HIPPO_WHY_LINES = 8;                 // the kernel's lines kept as evidence
const HIPPO_ZFS_LABEL = 262144;            // bytes of one of ZFS's four labels: two at the beginning, two at the end
/** Marks at a fixed place: type => [[offset, bytes], …] (libblkid's own). XFS, ZFS, btrfs and LUKS are read, not only recognised */
const HIPPO_WHY_MARKS = ['ext' => [[1080, "\x53\xef"]], 'ntfs' => [[3, 'NTFS    ']], 'exfat' => [[3, 'EXFAT   ']], 'vfat' => [[82, 'FAT32   '], [54, 'FAT16   '], [54, 'FAT12   ']], 'reiserfs' => [[65588, 'ReIsEr']],
    'swap' => [[4086, 'SWAPSPACE2']], 'lvm' => [[512, 'LABELONE']], 'mdraid' => [[4096, "\xfc\x4e\x2b\xa9"], [0, "\xfc\x4e\x2b\xa9"]]];

// ===================================================================== what stands on it (pure: $read gives the bytes)

/** An XFS at $at: {sb: its superblock is there and right, sum: false — its checksum is wrong, ag: its allocation headers are there, root: where its root folder lies, live: that folder reads right, second: where its second allocation group begins, with a superblock of its own}; null: no sign of one */
function hippoWhyXfs(string $b, callable $read): ?array
{
    $sb = substr($b, 0, 4) === 'XFSB';
    $x = unpack('Nblock/Jblocks/x16/a16uuid/x8/Jroot/x20/Nagblocks/Nags/x8/nversion/nsector/ninode/x14/Cblog/Cslog/Cilog/Cplog/Caglog', substr($b, 4, 121));
    $sane = $sb && in_array($x['sector'], [512, 1024, 2048, 4096], true) && in_array($x['inode'], [256, 512, 1024, 2048], true) && $x['block'] === 1 << $x['blog'] && $x['block'] >= 512 && $x['block'] <= 65536 && $x['plog'] <= 8 && $x['aglog'] < 32;
    $ags = array_filter($sane ? [$x['sector']] : [512, 4096], fn (int $s): bool => substr($b, $s, 4) === 'XAGF' && substr($b, 2 * $s, 4) === 'XAGI');
    if (!$sb) {
        return $ags ? ['sb' => false, 'sum' => null, 'ag' => true, 'root' => null, 'live' => false, 'uuid' => ''] : null;
    }
    $new = $sane && ($x['version'] & 15) === 5;
    $sum = $new ? hexdec(hash('crc32c', substr_replace(substr($b, 0, $x['sector']), "\0\0\0\0", 224, 4))) === unpack('V', substr($b, 224, 4))[1] : null;
    $out = ['sb' => $sane, 'sum' => $sum, 'ag' => (bool) $ags, 'root' => null, 'live' => false, 'uuid' => bin2hex($x['uuid']), 'bytes' => $x['blocks'] * $x['block'], 'second' => $x['agblocks'] * $x['block']];
    if (!$sane || $sum === false || $x['root'] <= 0) {
        return $out;
    }
    $ag = $x['root'] >> ($x['aglog'] + $x['plog']);
    $block = $ag * $x['agblocks'] + (($x['root'] >> $x['plog']) & ((1 << $x['aglog']) - 1));
    $out['root'] = $block * $x['block'] + ($x['root'] & ((1 << $x['plog']) - 1)) * $x['inode'];
    if ($ag >= $x['ags'] || $block >= $x['blocks']) {
        return $out;
    }
    $from = intdiv($out['root'], 4096) * 4096;
    $i = substr($from + 4096 <= strlen($b) ? substr($b, $from, 4096) : (string) $read($from, 4096), $out['root'] - $from, $x['inode']);
    $out['live'] = strlen($i) === $x['inode'] && substr($i, 0, 2) === 'IN' && (unpack('n', substr($i, 2, 2))[1] & 0xf000) === 0x4000
        && (!$new || hexdec(hash('crc32c', substr_replace($i, "\0\0\0\0", 100, 4))) === unpack('V', substr($i, 100, 4))[1]);
    return $out;
}

/**
 * One of ZFS's labels, $at bytes into its device: {name, pool, dev: the pool's and this device's numbers, state} — only when its checksum speaks for it (SHA-256 with the place it belongs to in it);
 * null: none. ZFS writes all four with every change
 */
function hippoWhyLabel(string $label, int $at): ?array
{
    $b = substr($label, 16384, 114688);
    if (strlen($b) !== 114688 || substr($b, -40, 8) !== strrev("\x02\x10\xda\x7a\xb1\x0c\x7a\x11")) {
        return null;
    }
    $sum = hash('sha256', substr($b, 0, -32) . pack('PPPP', $at + 16384, 0, 0, 0), true);
    if (implode('', array_map('strrev', str_split($sum, 8))) !== substr($b, -32)) {
        return null;
    }
    // the list behind it: pairs of {size, size unpacked, name, type, count, value}, big endian, padded to 4 (XDR); the top level's are enough
    $out = ['name' => '', 'pool' => '', 'dev' => '', 'state' => null];
    $has = ['name' => 'name', 'pool_guid' => 'pool', 'guid' => 'dev', 'state' => 'state'];
    for ($i = 12; $i + 20 <= strlen($b) - 40; $i += $size) {
        $size = unpack('N', substr($b, $i, 4))[1];
        $long = unpack('N', substr($b, $i + 8, 4))[1];
        if ($size < 20 || $long > 256) {
            break;
        }
        $name = substr($b, $i + 12, $long);
        $from = $i + 12 + intdiv($long + 3, 4) * 4;
        $type = unpack('N', substr($b, $from, 4))[1];
        if (isset($has[$name]) && $type === 8) {
            $out[$has[$name]] = sprintf('%u', unpack('J', substr($b, $from + 8, 8))[1]);
        } elseif (isset($has[$name]) && $type === 9) {
            $out[$has[$name]] = substr($b, $from + 12, min(255, unpack('N', substr($b, $from + 8, 4))[1]));
        }
    }
    // how long it is stands one level down, with the disk; the sum above holds for all of it. Its labels come to that: 4 MiB before, 512 KiB behind
    $asize = strpos($b, pack('N', 5) . "asize\0\0\0" . pack('NN', 8, 1));
    $out['bytes'] = $asize === false ? null : unpack('J', substr($b, $asize + 20, 8))[1] + 18 * HIPPO_ZFS_LABEL;
    return $out['pool'] === '' || $out['pool'] === '0' ? null : $out;
}

/** The superblock of a btrfs (4 KiB that stand $at bytes into its device): {good: its checksum is right — null: one of a kind not reckoned here, log: is there a log of the last seconds, devices, uuid}; null: none */
function hippoWhyBtrfs(string $b, int $at = 65536): ?array
{
    if (strlen($b) !== 4096 || substr($b, 0x40, 8) !== '_BHRfS_M') {
        return null;
    }
    $sum = match (unpack('v', substr($b, 0xc4, 2))[1]) {
        0 => strrev(hash('crc32c', substr($b, 32), true)),
        1 => strrev(hash('xxh64', substr($b, 32), true)),
        2 => hash('sha256', substr($b, 32), true),
        default => null,
    };
    return ['good' => $sum === null ? null : str_starts_with($b, $sum) && unpack('P', substr($b, 0x30, 8))[1] === $at, 'log' => unpack('P', substr($b, 0x60, 8))[1] !== 0,
            'devices' => unpack('P', substr($b, 0x88, 8))[1], 'uuid' => bin2hex(substr($b, 0x20, 16)), 'bytes' => unpack('P', substr($b, 0x70, 8))[1]];
}

/**
 * What stands on $size bytes, $read(offset, count) gives them: {xfs, zfs: label number => hippoWhyLabel(), btrfs, spare: btrfs's second superblock when the first is gone, luks, marks: [[type, offset], …]
 * all that could be taken for a file system, zero: is there nothing but zeros at its beginning and end}. Null: the disk didn't answer
 */
function hippoWhyStands(callable $read, int $size): ?array
{
    if ($size < 4 * HIPPO_MIB) {
        return null;
    }
    $from = intdiv($size - HIPPO_MIB, 4096) * 4096;
    $a = $read(0, HIPPO_MIB);
    $z = $a === null ? null : $read($from, intdiv($size - $from, 4096) * 4096);
    if ($a === null || $z === null) {
        return null;
    }
    $marks = $zfs = [];
    $all = intdiv($size, HIPPO_ZFS_LABEL) * HIPPO_ZFS_LABEL;
    foreach ([0, HIPPO_ZFS_LABEL, $all - 2 * HIPPO_ZFS_LABEL, $all - HIPPO_ZFS_LABEL] as $n => $at) {
        $bytes = $at < HIPPO_MIB ? substr($a, $at, HIPPO_ZFS_LABEL) : substr($z, $at - $from, HIPPO_ZFS_LABEL);
        $zfs[$n] = hippoWhyLabel($bytes, $at);
        // what others take for ZFS: one of its uberblocks (their magic, 1 KiB apart from the label's middle on)
        for ($i = 131072; $i < HIPPO_ZFS_LABEL; $i += 1024) {
            if (in_array(substr($bytes, $i, 8), ["\x0c\xb1\xba\0\0\0\0\0", "\0\0\0\0\0\xba\xb1\x0c"], true)) {
                $marks[] = ['zfs', $at + $i];
                break;
            }
        }
    }
    $xfs = hippoWhyXfs($a, $read);
    $btrfs = hippoWhyBtrfs(substr($a, 65536, 4096));
    $spare = ($btrfs['good'] ?? null) !== true && $size > 65 * HIPPO_MIB ? $read(64 * HIPPO_MIB, 4096) : '';
    $luks = hippoWhyLuks($a, $read);
    if ($spare === null || $luks === null) {
        return null;
    }
    $luks = $luks ?: null;
    array_push($marks, ...($xfs !== null && substr($a, 0, 4) === 'XFSB' ? [['xfs', 0]] : []), ...($btrfs !== null ? [['btrfs', 65536]] : []), ...($luks !== null ? [['luks', $luks['at']]] : []));
    foreach (HIPPO_WHY_MARKS as $type => $places) {
        foreach ($places as [$at, $bytes]) {
            if (substr($a, $at, strlen($bytes)) === $bytes) {
                $marks[] = [$type, $at];
            }
        }
    }
    return ['xfs' => $xfs, 'zfs' => array_filter($zfs), 'btrfs' => $btrfs, 'spare' => hippoWhyBtrfs($spare, 64 * HIPPO_MIB), 'luks' => $luks, 'marks' => $marks, 'zero' => trim($a, "\0") === '' && trim($z, "\0") === ''];
}

/**
 * A LUKS header in the first bytes $a: {whole: every part of it that carries a checksum is right (hippoHead()), half: one of LUKS2's two copies is, and that is enough to open it (hippoHeadHalf()), uuid,
 * at: where its first mark stands}; []: none · null: the disk didn't answer
 */
function hippoWhyLuks(string $a, callable $read): ?array
{
    $at = substr($a, 0, 6) === "LUKS\xba\xbe" ? 0 : null;
    for ($i = 0; $at === null && $i <= 5; $i++) {
        $at = substr($a, 16384 << $i, 8) === "SKUL\xba\xbe\0\2" ? 16384 << $i : null;
    }
    if ($at === null) {
        return [];
    }
    $uuid = $at === 0 ? rtrim(substr($a, 168, 40), "\0") : '';
    $head = $half = null;
    for ($i = 0; $i < 4; $i++) {
        $head = hippoHead($a);
        $half = $head === null ? hippoHeadHalf($a) : null;
        $need = $head['need'] ?? $half['need'] ?? null;
        if ($need === null) {
            break;
        }
        $a = $read(0, intdiv(min($need, HIPPO_HEAD_MAX) + HIPPO_MIB - 1, HIPPO_MIB) * HIPPO_MIB);
        if ($a === null) {
            return null;
        }
    }
    return ['whole' => isset($head['uuid']), 'half' => isset($half['uuid']), 'uuid' => $head['uuid'] ?? $half['uuid'] ?? (hippoUuid($uuid) ? $uuid : ''), 'at' => $at];
}

/** Does a LUKS begin there that opens with its key: whole, or with one of its two copies */
function hippoWhyOpens(?array $s): bool
{
    return !empty($s['luks']['whole']) || !empty($s['luks']['half']);
}

/** The one file system that certainly lives there: xfs | zfs | btrfs | luks, null: none, or nobody can say which */
function hippoWhyLives(?array $s): ?string
{
    $x = $s['xfs'] ?? null;
    $first = isset($s['zfs'][0]);
    // both can't be: XFS's root folder lies in the middle of ZFS's first label
    $under = $x !== null && $x['live'] && $x['ag'] && ($x['root'] >= 16384 && $x['root'] < HIPPO_ZFS_LABEL || !in_array('zfs', array_column($s['marks'], 0), true) && !$s['zfs']);
    $is = array_keys(array_filter(['xfs' => $under && !$first, 'zfs' => $first && !($x !== null && $x['live']), 'btrfs' => ($s['btrfs']['good'] ?? null) === true && !$first && !($x !== null && $x['live']), 'luks' => !empty($s['luks']['whole'])]));
    return count($is) === 1 ? $is[0] : null;
}

/** Every kind of file system something of which stands there, whether alive or not: a mark, a label, a second copy, a part of one */
function hippoWhySigns(?array $s): array
{
    return $s === null ? [] : array_values(array_unique([...array_column($s['marks'], 0), ...($s['xfs'] !== null ? ['xfs'] : []), ...($s['zfs'] ? ['zfs'] : []), ...($s['btrfs'] !== null || $s['spare'] !== null ? ['btrfs'] : [])]));
}

/** … and only those that begin there: what a file system that is long gone leaves behind farther in is none of them */
function hippoWhyBegins(?array $s): array
{
    $begins = ['xfs' => !empty($s['xfs']['sb']) && $s['xfs']['sum'] !== false, 'zfs' => isset($s['zfs'][0]), 'btrfs' => isset($s['btrfs']) && $s['btrfs']['good'] !== false, 'luks' => isset($s['luks'])];
    return array_values(array_filter(hippoWhySigns($s), fn (string $fs): bool => $begins[$fs] ?? true));
}

/** The number a file system there goes by, as the server writes it: small letters and digits alone; '' not known */
function hippoWhyUuid(?array $s, ?string $fs): string
{
    return hippoWhyPlain((string) match ($fs) {
        'xfs' => $s['xfs']['uuid'] ?? '', 'btrfs' => $s['btrfs']['uuid'] ?? $s['spare']['uuid'] ?? '', 'zfs' => $s['zfs'] ? reset($s['zfs'])['pool'] : '', 'luks' => $s['luks']['uuid'] ?? '', default => '',
    });
}

function hippoWhyPlain(string $uuid): string
{
    return (string) preg_replace('/[^0-9a-z]/', '', strtolower($uuid));
}

/** How many bytes from the partition's beginning on this file system takes, as it says itself; null: it doesn't say — an encrypted one never does */
function hippoWhyBytes(?array $s, ?string $fs): ?int
{
    $n = match ($fs) {
        'xfs' => $s['xfs']['bytes'] ?? null, 'btrfs' => $s['btrfs']['bytes'] ?? null, 'zfs' => in_array(null, $all = array_column($s['zfs'] ?? [], 'bytes'), true) || !$all ? null : max($all), default => null,
    };
    return is_int($n) && $n > 0 ? $n : null;
}

/**
 * What others know of the file system on a disk: {on: on the disk itself, in: inside, when it is encrypted — each a list of names, uuid: by the record; by: those of `on` and `in` that count as a second
 * sign, sure: does the record's number}. $type: set in Unraid, $e: the disk's entry in the disk file, $was: what it was mounted with here («luks:xfs»: encrypted). Whatever contradicts is heard; but the
 * record speaks FOR a file system only when he saw the disk mounted himself (`ran`; entries from before 2.1.2 don't say)
 */
function hippoWhyNamed(string $type, ?array $e, string $was): array
{
    $out = ['on' => [], 'in' => [], 'uuid' => hippoWhyPlain((string) ($e['uuid'] ?? '')), 'by' => ['on' => [], 'in' => []], 'sure' => !empty($e['ran'])];
    $of = ($e['uuid'] ?? '') !== '' || !empty($e['marks']) ? (!empty($e['luks']) ? 'luks:' : '') . diskstatePlain((string) ($e['fs'] ?? '')) : '';
    foreach ([[$type, true], [$of, $out['sure']], [$was, true]] as [$fs, $counts]) {
        $plain = diskstatePlain($fs);
        $known = !in_array($plain, ['', 'auto'], true) ? [$plain] : [];
        foreach (['on' => str_starts_with(strtolower($fs), 'luks:') ? ['luks'] : $known, 'in' => $known] as $where => $names) {
            $out[$where] = array_values(array_unique([...$out[$where], ...$names]));
            $out['by'][$where] = $counts ? [...$out['by'][$where], ...$names] : $out['by'][$where];
        }
    }
    return $out;
}

/**
 * Does anybody else say that it is this file system? true: yes, and nobody otherwise · false: somebody names another one · null: nobody says anything that counts. $names: hippoWhyNamed(), $where: on the
 * disk itself, or in the encrypted one
 */
function hippoWhyBacked(array $names, string $where, ?string $fs, string $uuid = ''): ?bool
{
    $known = $where === 'on' ? $names['uuid'] : '';
    if ($fs === null || $known !== '' && $uuid !== '' && $known !== $uuid || $names[$where] !== [] && $names[$where] !== [$fs]) {
        return false;
    }
    return $names['by'][$where] !== [] || $names['sure'] && $known !== '' && $uuid !== '' ? true : null;
}

/**
 * A disk without a table the kernel would take: why there may be one all the same. adapter: it is whole, for sectors of another size or a longer disk — a USB case or an adapter shows the disk otherwise than
 * it is · torn: the beginning of a GPT stands there · null: there is none
 */
function hippoWhyOdd(string $start, string $end, int $size, int $sector): ?string
{
    $other = $sector === 512 ? 4096 : 512;
    $from = $size - strlen($end);
    if (hippoGpt($start, 0, $other, $other) !== null || hippoGpt($end, $from, $size - $other, $other) !== null || array_filter(hippoGpt($start, 0, $sector, $sector)['parts'] ?? [], fn (array $p): bool => $p[1] + $p[2] > $size)) {
        return 'adapter';
    }
    if (substr($start, 510, 2) === "\x55\xaa") {
        for ($i = 0; $i < 4; $i++) {
            $p = unpack('Cboot/x3/Ctype/x3/Vfirst/Vcount', substr($start, 446 + 16 * $i, 16));
            if (!in_array($p['type'], [0, 0xEE], true) && in_array($p['boot'], [0, 0x80], true) && $p['first'] > 0 && $p['count'] > 0 && ($p['first'] + $p['count']) * $sector > $size) {
                return 'adapter';
            }
        }
    }
    return in_array('EFI PART', [substr($start, 512, 8), substr($start, 4096, 8)], true) ? 'torn' : null;
}

/**
 * Where file systems keep further copies of their beginnings: [[offset, bytes], …], to be read before a disk is called empty. XFS: one in each of its parts, of which there are 4, or as many as it takes at 1 TiB
 * each (mkfs.xfs) · btrfs: at 64 MiB and 256 GiB · ext: at 128 MiB. $from, $size: the partition; $loose: nobody knows where it began, so a little more around each
 */
function hippoWhyCopies(int $from, int $size, bool $loose): array
{
    $ag = intdiv(intdiv($size, 4096) + 3, 4) * 4096;
    $big = 268435455 * 4096;
    [$before, $n] = $loose ? [HIPPO_MIB, 4 * HIPPO_MIB] : [65536, 262144];
    $out = [];
    foreach ([64 * HIPPO_MIB, 128 * HIPPO_MIB, 256 << 30, $ag, 2 * $ag, 3 * $ag, $big, 2 * $big, 3 * $big] as $at) {
        if ($at >= $n && $at + $n <= $size) {
            $out[] = [intdiv($from + $at - $before, 4096) * 4096, $n];
        }
    }
    return $out;
}

// ===================================================================== what the server knows of it (RAM)

/**
 * The kernel's lines on these devices since Unraid last mounted the disks: {log: about their file systems, io: does it say that $disk can't be read}. $text: the syslog's end
 *
 * @param list<string> $devs the names a file system on it may be mounted by: md1p1, sde1, dm-0
 * @return array{log: list<string>, io: bool}
 */
function hippoWhyLines(string $text, array $devs, string $disk): array
{
    $from = strripos($text, 'emhttpd: Mounting disks...');
    $names = implode('|', array_map(fn (string $d): string => preg_quote($d, '/'), $devs));
    $log = [];
    $io = false;
    foreach (explode("\n", $from === false ? $text : substr($text, $from)) as $line) {
        if (!preg_match('/ kernel: (.*)$/D', $line, $m)) {
            continue;
        }
        $said = trim((string) preg_replace('/^\[[ \d.]+\] /', '', $m[1]));
        if ($names !== '' && preg_match("/^(?:XFS|BTRFS)[a-z ]*\((?:device )?(?:$names)(?: state \w+)?\)/", $said)) {
            $log[] = mb_substr(mb_scrub($said), 0, 200);
        }
        $io = $io || preg_match('/(?:I\/O|critical (?:medium|target)) error, dev ' . preg_quote($disk, '/') . '\b/', $said) === 1;
    }
    return ['log' => $log, 'io' => $io];
}

/**
 * The lines that are about this very file system ($uuid: hippoWhyUuid(), '' not known: all of them). The kernel writes down a device's name, and another disk may have had that name before: from a line on that
 * says which one it mounts, they are about that one
 */
function hippoWhyOurs(array $lines, string $uuid): array
{
    $ours = true;
    $out = [];
    foreach ($lines as $l) {
        if (preg_match('/(?:Mounting V\d+ Filesystem|mount of filesystem) ([0-9a-f-]{36})/i', $l, $m)) {
            $ours = $uuid === '' || hippoWhyPlain($m[1]) === $uuid;
        }
        if ($ours) {
            $out[] = $l;
        }
    }
    return $out;
}

/** What the kernel's lines say of the file system: log — it stopped at btrfs's log and at nothing else · bad — it is damaged · other — it refused it for a reason of its own, or the log isn't all · null: nothing of that kind */
function hippoWhySays(array $lines): ?string
{
    $all = implode("\n", $lines);
    if (preg_match('/missing|duplicate UUID|incompat|unsupported/i', $all)) {
        return 'other';                     // a device is missing, a copy of it is mounted, or it is newer than this kernel: another matter
    }
    $log = preg_match('/failed to (?:read|recover) log tree|btrfs_replay_log|btrfs_recover_log_trees|replay_one_buffer/i', $all) === 1;
    $tries = explode('start tree-log replay', $all);
    $other = '/tree root|chunk root|chunk tree|transid|csum mismatch|checksum verify|corrupt leaf|corrupt node/i';
    if ($log && preg_match('/\bbdev \S+ errs: /', $all)) {
        return 'other';                     // btrfs had counted errors there before: then it isn't the log alone. Without more those counters say nothing of today
    }
    if ($log) {
        return count($tries) > 1 && !preg_match($other, $all) && !str_contains($tries[0], 'bad tree block') ? 'log' : 'bad';
    }
    return preg_match('/couldn\'t read tree root|failed to read (?:chunk|tree|block|root)|failed to read root inode|corrupt leaf|corrupt node|bad tree block|transid verify failed|metadata corruption|metadata CRC error|run xfs_repair|SB validate failed|log mount\/recovery failed|failed to recover/i', $all) ? 'bad' : null;
}

/** The pools ZFS has imported right now, their number => their name (/proc: no device asked) */
function hippoWhyPools(string $dir = '/proc/spl/kstat/zfs'): array
{
    $out = [];
    foreach (glob("$dir/*/guid") ?: [] as $f) {
        $guid = trim((string) @file_get_contents($f, false, null, 0, 64));
        if (preg_match('/^\d{1,20}$/D', $guid)) {
            $out[$guid] = basename(dirname($f));
        }
    }
    return $out;
}

/**
 * The name this very device goes by in an imported pool, false: it isn't one of that pool's. null: ZFS didn't say, or it wasn't asked — a disk of the pool may sleep, and nobody wakes it. $guid: the device's number by its label, $names: what the device
 * goes by, $mine: the disks looked at
 */
function hippoWhyMember(string $pool, string $guid, array $names, array $paths, array $mine): string|false|null
{
    $may = array_filter([...readCfg((string) $paths['disks_ini'], true), ...array_values(readCfg((string) ($paths['devs_ini'] ?? ''), true))],
        fn ($d): bool => is_array($d) && diskAsleep($d) && !in_array(hippoOnDisk((string) ($d['device'] ?? '')), $mine, true) && !in_array($d['type'] ?? '', ['Data', 'Parity'], true));
    if ($may || !preg_match('/^[A-Za-z][\w.:-]{0,63}$/D', $pool)) {
        return null;
    }
    $json = diskstateZpoolStatus((string) $paths['zpool'], [$pool], DISKLOOK_TIMEOUT);
    if ($json === null) {
        return null;
    }
    $has = diskstateZfsPaths($json, true);
    $on = array_map(fn (string $p): string => hippoOnDisk(basename((string) (realpath($p) ?: $p))), array_filter($has));
    return isset($has[$guid]) && $has[$guid] !== '' ? (in_array($on[$guid], $names, true) ? $on[$guid] : false) : (array_values(array_intersect($on, $names))[0] ?? false);
}

// ===================================================================== one disk read

/**
 * What there is to know of one disk, for hippoWhyJudge(). It stops at the first question the disk doesn't answer. $d: hippoFileDisks(), $e: its entry in the disk file, $about: {text: the syslog's end,
 * pools: hippoWhyPools(), places: the names of Unraid's other places, type: set in Unraid for the place, fs: what it was mounted with here, '' — nobody saw that, was: may there have been a file system on it, mine: the devices looked at}
 */
function hippoWhyRead(string $name, array $d, ?array $e, array $paths, array $about): array
{
    $sys = (string) ($paths['block'] ?? '/sys/class/block');
    $k = hippoKernel(basename((string) $d['device']), $sys);
    $array = ($d['type'] ?? '') === 'Data';
    $x = ['name' => $name, 'place' => $d['pool'] ?? $name, 'dev' => $k['dev'] ?? '', 'type' => $about['type'], 'errors' => num((string) ($d['numErrors'] ?? '0')), 'was' => $about['was'] || ($e['uuid'] ?? '') !== '' || !empty($e['marks']),
          'named' => hippoWhyNamed($about['type'], $e, $about['fs']), 'record' => false, 'silent' => $k === null, 'io' => false, 'log' => [], 'open' => null, 'inside' => false, 'raw' => null, 'held' => false];
    if ($k === null || $k['size'] < 8 * HIPPO_MIB) {
        return ['silent' => true] + $x;
    }
    $x['record'] = is_array($e['table'] ?? null) && ($e['size'] ?? null) === $k['size'] && ($e['sector'] ?? null) === $k['sector'];
    $data = hippoDataPart($name, $d, $k, $sys, $e ?? []);
    $part = $k['parts'][$data['nr'] ?? ($array ? 1 : 0)] ?? null;
    $x['held'] = $data !== null && hippoOpenWith($data['dev'], $sys) !== null;
    $x['adrift'] = $k['parts'] !== [] && $part === null;          // nobody knows which of the kernel's partitions is this place's
    $dm = array_map(fn (string $f): string => basename(dirname($f, 2)), $data === null ? [] : (glob("$sys/{$data['dev']}/holders/dm-*/dm/uuid") ?: []));
    ['log' => $x['log'], 'io' => $x['io']] = hippoWhyLines($about['text'], array_values(array_unique(array_filter([$data['dev'] ?? '', $data['md'] ?? '', $part['dev'] ?? '', ...$dm]))), $k['dev']);
    if ($x['errors'] > 0 || $x['io'] || hippoExamOut($d)) {
        return $x;                          // whoever reads a dying disk only takes from it
    }
    $dead = false;
    $ask = function (string $dev, int $at, int $n) use (&$dead): ?string {
        [$exit, $out] = $dead ? [1, ''] : hippoAsk('spot', $dev, ['at' => $at, 'n' => $n]);
        $dead = $exit !== 0 || strlen($out) !== $n;
        return $dead ? null : $out;
    };
    $on = fn (string $dev, int $start): callable => fn (int $at, int $n): ?string => $ask($dev, $start + $at, $n);
    $start = $ask($k['dev'], 0, HIPPO_MIB);
    $end = $ask($k['dev'], $k['size'] - HIPPO_MIB, HIPPO_MIB);
    if ($start === null || $end === null) {
        return ['silent' => true] + $x;
    }
    $x['table'] = hippoTable($start, $end, $k['size'], $k['sector']);
    $x['odd'] = $x['table'] === null ? hippoWhyOdd($start, $end, $k['size'], $k['sector']) : null;
    $spare = $x['table'] === null ? hippoGpt($end, $k['size'] - HIPPO_MIB, $k['size'] - $k['sector'], $k['sector']) : null;
    $x['spare'] = ($spare['parts'] ?? []) !== [] ? $spare['parts'] : null;
    $x['same'] = $x['table'] === null || ($k['parts'] !== [] && hippoKernelHas($k['parts'], $x['table']));
    $x['kernel'] = array_map(fn (int $n, array $p): array => [$n, $p['start'], $p['size']], array_keys($k['parts']), $k['parts']);
    $x['here'] = $part === null ? null : hippoWhyStands($on($k['dev'], $part['start']), ($data['size'] ?? 0) > 0 ? min($data['size'], $part['size']) : $part['size']);
    if (!$dead && hippoWhyOpens($x['here']) && $dm !== [] && preg_match('/^dm-\d+$/D', $dm[0])) {
        // it is open: what is inside is what can't be mounted. An array disk's lies on the array's own device: whoever reads that may wake all others
        $x['inside'] = $array;
        $inner = $array ? 0 : num(trim((string) @file_get_contents("$sys/$dm[0]/size"))) * 512;
        $x['open'] = $inner > 0 ? hippoWhyStands($on($dm[0], 0), $inner) : null;
    }
    if (!$dead && $array && $part !== null) {
        $fs = count(hippoWhySigns($x['here'])) === 1 ? hippoWhySigns($x['here'])[0] : null;
        $x['raw'] = ['dev' => $part['dev'], 'bare' => ($x['here']['marks'] ?? null) === [], 'uuid' => hippoWhyUuid($x['here'], $fs)];
    }
    // where the table on the disk, its second copy, the record or Unraid's habit has the data
    $nr = $data['nr'] ?? 1;
    $lay = $x['table']['parts'] ?? $x['spare'] ?? [];
    $of = $x['record'] ? array_column($e['table']['parts'], null, 0)[(int) ($e['part'] ?? 1)] ?? null : null;
    $try = array_values(array_filter($lay, fn (array $p): bool => $p[0] === $nr || count($lay) === 1));
    if ($x['table'] === null) {
        array_push($try, ...($of !== null ? [$of] : []), ...($part !== null ? [[$nr, $part['start'], $part['size']]] : []), ...array_map(fn (int $at): array => [1, $at, $k['size'] - $at], $k['sector'] === 512 ? [32768, HIPPO_MIB, 32256] : [32768, HIPPO_MIB]));
    }
    $x['lies'] = [];
    $x['traces'] = false;
    foreach (!$dead && $x['odd'] !== 'adapter' && ($x['table'] === null || !$x['same']) ? $try : [] as [, $at, $size]) {
        // without a table nobody knows where the partition ended: what stands at its end says nothing then
        $s = isset($x['lies'][$at]) || $at % $k['sector'] !== 0 || $at + $size > $k['size'] ? null : hippoWhyStands($on($k['dev'], $at), intdiv($size, $k['sector']) * $k['sector']);
        $fs = hippoWhyLives($s);
        if ($fs !== null) {
            $x['lies'][$at] = ['at' => $at, 'fs' => $fs, 'uuid' => hippoWhyUuid($s, $fs), 'besides' => array_values(array_diff(hippoWhySigns($s), [$fs]))];
        } else {
            $x['traces'] = $x['traces'] || array_diff(hippoWhySigns($s), ['zfs']) !== [];         // (ZFS's labels at the end are seen from every beginning)
        }
    }
    $known = array_filter($x['lies'], fn (array $l): bool => $x['named']['uuid'] !== '' && $l['uuid'] === $x['named']['uuid']);
    // the one the record knows by its number; else the only one, when nothing else stands at another beginning and the running server doesn't know one somewhere else
    $x['there'] = count($known) === 1 ? reset($known)
        : (count($x['lies']) === 1 && !$x['traces'] && ($x['table'] !== null || $x['kernel'] === [] || in_array(array_key_first($x['lies']), array_column($x['kernel'], 1), true)) ? reset($x['lies']) : null);
    $zero = $x['table'] === null ? trim($start, "\0") === '' && trim($end, "\0") === '' : !empty($x['here']['zero']) && $x['here']['spare'] === null;
    [$from, $size] = $x['table'] === null || $part === null ? [0, $k['size']] : [$part['start'], $part['size']];
    $spots = array_map(fn (int $i): array => [$from + intdiv(intdiv($size, HIPPO_WHY_SPOTS + 1) * $i, 65536) * 65536, 65536], range(1, HIPPO_WHY_SPOTS));
    foreach ([...hippoWhyCopies($from, $size, $x['table'] === null), ...$spots] as [$at, $n]) {
        $zero = $zero && !$dead && trim((string) $ask($k['dev'], $at, $n), "\0") === '';
    }
    $x['zero'] = $zero && !$dead;
    $stands = $x['open'] ?? $x['here'];
    $label = $stands['zfs'][0] ?? null;
    $as = $label === null ? null : $about['pools'][$label['pool']] ?? null;
    $mine = $as === null ? null : hippoWhyMember($as, $label['dev'], [$k['dev'], $data['dev'] ?? '', ...$dm], $paths, $about['mine']);
    $x['in'] = $as === null ? null : ['pool' => $as, 'mine' => is_string($mine), 'past' => $array && $mine === $k['dev']];
    foreach ($x['inside'] && !$dead ? array_diff($about['pools'], $about['places']) : [] as $pool) {
        // nobody looks inside, but ZFS says itself which devices it runs: a pool of no place of Unraid's own
        $x['in'] ??= is_string(hippoWhyMember((string) $pool, '', [$data['dev'] ?? '', ...$dm], $paths, $about['mine'])) ? ['pool' => (string) $pool, 'mine' => true, 'past' => false] : null;
    }
    return ['silent' => $dead] + $x;
}

// ===================================================================== the judgement (pure)

/** One disk: {kind: HIPPO_WHY, fine — its part of a pool reads right — or unknown, code: which unknown, proof: [[key, params], …], …}. $x: hippoWhyRead() */
function hippoWhyJudge(array $x): array
{
    $proof = [];
    $say = function (string $kind, array $more = []) use (&$proof, &$x): array {
        return ['kind' => $kind, 'name' => $x['name'], 'proof' => $proof, 'log' => array_slice($x['log'], -HIPPO_WHY_LINES)] + $more;
    };
    $no = fn (string $code, array $more = []): array => $say('unknown', ['code' => $code] + $more);
    if ($x['errors'] > 0 || $x['io'] || $x['silent']) {
        $proof[] = $x['errors'] > 0 ? ['errors', ['n' => $x['errors']]] : [$x['io'] ? 'io' : 'silent', []];
        return $say('reads');
    }
    if (!array_key_exists('table', $x)) {
        return $say('unknown');             // Unraid itself doesn't call it well: not read
    }
    $names = $x['named'];
    $proof[] = match (true) {
        $x['table'] !== null => [$x['same'] ? 'table_ok' : 'table_kernel', []],
        $x['odd'] === 'adapter' => ['table_odd', []],
        $x['spare'] !== null => ['table_front', []],
        $x['odd'] === 'torn' => ['table_torn', []],
        default => ['table_none', []],
    };
    if ($x['held'] && $x['here'] !== null && !hippoWhyOpens($x['here'])) {
        // open with a key that is nowhere on the disk any more: once closed, nobody opens it again. That goes before everything else
        array_push($proof, ...($x['here']['luks'] === null ? [['luks_none', []]] : []), ...hippoWhyProof($x['here']));
        return $no('held');
    }
    foreach ($x['lies'] as $l) {
        $proof[] = ['lies', ['fs' => $l['fs'], 'at' => $l['at']]];
    }
    if ($x['table'] === null || !$x['same']) {
        // the layout the server works with is nowhere on the disk any more: after a restart nobody knows it
        foreach ($x['kernel'] as [$n, $at, $size]) {
            $proof[] = ['kernel_part', ['n' => $n, 'at' => $at, 'bytes' => $size]];
        }
        if ($x['odd'] === 'adapter') {
            return $no('adapter');
        }
        $here = hippoWhySigns($x['here']);
        if ($x['table'] !== null && $here !== []) {
            array_push($proof, ...hippoWhyProof($x['here']));
            return $no('layout');
        }
        $t = $x['there'];
        $backed = $t === null ? false : hippoWhyBacked($names, 'on', $t['fs'], $t['uuid']);
        $clear = $t !== null && $t['besides'] === [];
        $more = ['fs' => $t['fs'] ?? null, 'record' => $x['record']];
        return match (true) {
            $x['table'] !== null && $clear && $backed !== false && !$x['adrift'] => $say('kernel', $more),
            $x['table'] === null && $x['spare'] !== null && $clear && $backed === true && in_array($t['at'], array_column($x['spare'], 1), true) => $say('front', $more),
            $x['table'] === null && $x['spare'] === null && $x['odd'] === null && $clear && $backed === true => $say('gone', $more),
            // before anything else he may have seen: the running server's layout is gone with the next start
            $x['kernel'] !== [] && !($x['table'] === null && $x['zero'] && $x['was']) => $no('layout'),
            $clear && $backed === false => $no('other', ['fs' => $t['fs']]),
            $x['lies'] !== [] => $no('trace'),
            $x['zero'] && $x['table'] === null && $x['odd'] === null && $x['spare'] === null => hippoWhyEmpty($x, $proof, $say),
            default => $no('none'),
        };
    }
    if ($x['here'] === null) {
        return $no('none');
    }
    if ($x['zero']) {
        return hippoWhyEmpty($x, $proof, $say);
    }
    // the table is right: what stands in its partition
    $s = $x['open'] ?? $x['here'];
    array_push($proof, ...hippoWhyProof($s));
    $signs = hippoWhySigns($s);
    if ($x['inside'] && $x['in'] !== null) {
        $proof[] = ['in_dev', ['pool' => $x['in']['pool']]];
        return $x['in']['pool'] === $x['place'] ? $no('runs') : $say('imported', ['other' => $x['in']['pool'], 'past' => false]);
    }
    if ($x['inside'] || $s['luks'] !== null && ($s['luks']['at'] === 0 || $signs === ['luks'])) {
        return $no(match (true) { $x['inside'] => 'inside', $s['luks']['whole'] => 'closed', $s['luks']['half'] => 'half', default => 'head' });
    }
    $where = $x['open'] !== null ? 'in' : 'on';
    $lives = hippoWhyLives($s);
    $besides = array_values(array_diff($signs, [$lives]));
    $backed = hippoWhyBacked($names, $where, $lives, hippoWhyUuid($s, $lives));
    $x['log'] = hippoWhyOurs($x['log'], hippoWhyUuid($s, $lives));
    $says = hippoWhySays($x['log']);
    if ($lives === 'zfs') {
        if ($x['in'] !== null) {
            $proof[] = ['in', ['pool' => $x['in']['pool']]];
            return match (true) {
                !$x['in']['mine'] => $no('number', ['other' => $x['in']['pool']]),
                $x['in']['pool'] === $x['place'] => $no('runs'),
                default => $say('imported', ['other' => $x['in']['pool'], 'past' => $x['in']['past']]),
            };
        }
        return $besides === [] ? $say('fine', ['fs' => 'zfs']) : $no($besides === ['xfs'] ? 'real' : 'marks', ['old' => $signs]);
    }
    if ($says === 'other') {
        return $no('refused');
    }
    if ($lives === 'xfs' && $besides === ['zfs'] && $backed !== false) {
        $plain = diskstatePlain($x['type']);
        return match (true) {
            $says !== null => $no('refused'),
            preg_grep('/^XFS/', $x['log']) !== [] => $no('tried'),          // the kernel took it for XFS already (even if all went well: a mount by hand says nothing of Unraid's): so the old mark may not be what stops it
            in_array($plain, ['', 'auto'], true) => $say('mark', ['fs' => 'xfs', 'old' => $besides, 'luks' => $x['open'] !== null]),
            default => $no('whole'),                // Unraid is told to take XFS: then the old mark is in nobody's way
        };
    }
    if ($lives !== null && $besides === [] && $backed !== false) {
        $of = ['fs' => $lives] + ($lives === 'btrfs' ? ['uuid' => $s['btrfs']['uuid'], 'devices' => $s['btrfs']['devices']] : []);
        return match (true) {
            $says === 'log' && $lives === 'btrfs' && $s['btrfs']['log'] => $say('log', $of),
            $says !== null => $say('damaged', $of),
            default => $say('fine', $of),
        };
    }
    if ($lives !== null && $besides === []) {
        return $no('other', ['fs' => $lives]);
    }
    if ($lives !== null || count($signs) > 1) {
        return $no('marks', ['old' => $signs]);
    }
    // one kind alone, and its beginnings read wrong: damaged only if somebody else knows that this one is it. (Its number counts only out of a superblock whose checksum is right)
    $fs = $signs[0] ?? null;
    $uuid = match ($fs) {
        'xfs' => $s['xfs']['sb'] && $s['xfs']['sum'] !== false ? hippoWhyUuid($s, 'xfs') : '',
        'btrfs' => hippoWhyPlain((string) ($s['spare']['uuid'] ?? '')),
        default => '',
    };
    return match (true) {
        $fs === null => $no('none'),
        in_array($fs, ['xfs', 'btrfs'], true) && !($s['btrfs'] !== null && $s['btrfs']['good'] === null) && hippoWhyBacked($names, $where, $fs, $uuid) === true
            => $say('damaged', ['fs' => $fs] + ($fs === 'btrfs' ? ['devices' => $s['spare']['devices'] ?? 0] : [])),
        default => $no('trace'),
    };
}

/** Nothing but zeros wherever he looked: empty only when nobody ever saw anything on it */
function hippoWhyEmpty(array $x, array &$proof, callable $say): array
{
    $proof[] = ['zero', ['n' => HIPPO_WHY_SPOTS]];
    return $x['was'] ? $say('unknown', ['code' => 'zero']) : $say('empty');
}

/** What was read of a file system, for the evidence */
function hippoWhyProof(array $s): array
{
    $x = $s['xfs'];
    $b = $s['btrfs'];
    $out = [];
    if ($x !== null) {
        $out[] = [match (true) { !$x['sb'] => 'xfs_head', $x['sum'] === false => 'xfs_sum', !$x['live'] => 'xfs_root', !$x['ag'] => 'xfs_ag', default => 'xfs_live' }, []];
    }
    if ($s['zfs']) {
        $out[] = [isset($s['zfs'][0]) ? 'zfs_live' : 'zfs_old', ['n' => count($s['zfs']), 'pool' => (string) reset($s['zfs'])['name']]];
    }
    if ($b !== null || $s['spare'] !== null) {
        $out[] = [$b === null || $b['good'] === false ? 'btrfs_sum' : ($b['good'] === null ? 'btrfs_kind' : 'btrfs_live'), []];
    }
    if ($s['luks'] !== null) {
        $out[] = [$s['luks']['whole'] ? 'luks_live' : ($s['luks']['half'] ? 'luks_half' : 'luks_torn'), []];
    }
    if ($s['marks']) {
        $out[] = ['marks', ['list' => array_slice($s['marks'], 0, 12)]];
    }
    return $out;
}

/**
 * The disks of one place put together: the same cause at one or more of them and nothing against it at the others — else nobody knows. $all: hippoWhyJudge() of each, $mates: how many disks the pool has.
 * lacks: not all of them are there
 */
function hippoWhyAll(array $all, int $mates): array
{
    $lacks = count($all) < max([$mates, ...array_column($all, 'devices')]);          // (btrfs writes down how many it has)
    $kinds = array_values(array_unique(array_column($all, 'kind')));
    $off = array_values(array_diff($kinds, ['fine']));
    $kind = match (true) {
        in_array('reads', $kinds, true) => 'reads',
        $off === [] => 'unknown',
        count($off) > 1 => 'unknown',
        $off === ['empty'] && $kinds !== ['empty'] => 'unknown',
        default => $off[0],
    };
    $by = array_values(array_filter($all, fn (array $x): bool => $x['kind'] === $kind));
    if ($kind === 'log') {
        // every disk of the pool has to be there, with the same file system: else it could be more than the log
        $same = array_filter($all, fn (array $x): bool => ($x['uuid'] ?? '') === $by[0]['uuid']);
        $kind = count($same) === count($all) && count($all) === $by[0]['devices'] ? 'log' : 'unknown';
    }
    if ($kind === 'empty' && $lacks) {
        $kind = 'unknown';
    }
    $first = $by[0] ?? [];
    $out = ['kind' => $kind, 'disks' => $kind === 'unknown' ? [] : array_column($by, 'name'), 'lacks' => $lacks] + array_intersect_key($first, ['fs' => 1, 'old' => 1, 'luks' => 1, 'other' => 1, 'past' => 1, 'record' => 1]);
    if ($kind === 'unknown') {
        $code = $first['code'] ?? 'none';
        $out['code'] = match (true) {
            $off === [] => $lacks ? 'missing' : 'whole',
            count($off) > 1 => 'mixed',
            $lacks && in_array($code, ['none', 'refused'], true) => 'missing',
            default => $code,
        };
    }
    return $out + ['seen' => array_map(fn (array $x): array => ['name' => $x['name'], 'proof' => $x['proof'], 'log' => $x['log']], $all)];
}

// ===================================================================== started, and kept

function hippoWhyFile(): string
{
    return RUN_DIR . '/hippocrash-why.json';
}

/** What he found, by place, in exactly his shape */
function hippoWhyKept(): array
{
    return array_filter(readJson(hippoWhyFile()) ?? [], fn ($x): bool => is_array($x) && is_string($x['id'] ?? null) && is_int($x['t'] ?? null) && in_array($x['kind'] ?? null, [...HIPPO_WHY, 'unknown'], true) && is_array($x['seen'] ?? null));
}

/** One place's answer kept (null: it goes), the others only as long as their disk is there and still can't be mounted. $disks: disks.ini, $start: hippoWhyStart() */
function hippoWhyKeep(string $place, ?array $found, array $disks, string $start): void
{
    $all = array_filter([$place => $found] + hippoWhyKept());
    foreach ($all as $n => $x) {
        if (hippoWhyIds((string) $n, $disks, $start) !== $x['id'] || !hippoWhyShut($disks, (string) $n)) {
            unset($all[$n]);
        }
    }
    if ($all) {
        writeAtomic(hippoWhyFile(), jsonEncode($all), 0600, 0, 0);
    } else {
        @unlink(hippoWhyFile());
    }
}

/**
 * This start of the array, as far as RAM tells it apart from the one before: the server's own start and the last line of the office's event scripts (WATCH_ARRAY_EVENTS: «<time> stop|start»). Unraid's own
 * sbEvents and sbUpdated stay as they are over a clean stop and start (Unraid 7.4.1, 2027-01-01); they move on when something happens to the array, the beginning of a parity check too: then he looks
 * once more than he had to
 */
function hippoWhyStart(array $var): string
{
    $lines = preg_split('/\n/', trim((string) @file_get_contents(WATCH_ARRAY_EVENTS, false, null, 0, 8192)));
    return implode(' ', [hippoBoot(), (string) end($lines), (string) ($var['sbEvents'] ?? ''), (string) ($var['sbUpdated'] ?? '')]);
}

/** What his answer is about: the serials of a place's disks, what Unraid says of it, the type set there and this start of the array. Any of it another one, and it has to be looked for anew */
function hippoWhyIds(string $place, array $disks, string $start): string
{
    $d = hippoWhyPlace($place, $disks);
    return implode(' ', array_map('diskstateId', hippoWhyDisks($place, hippoFileDisks($disks)))) . '|' . ($d['fsType'] ?? '') . '|' . ($d['fsStatus'] ?? '') . "|$start";
}

/** A place's own entry in disks.ini: an array disk's, a pool's first disk's */
function hippoWhyPlace(string $place, array $disks): array
{
    return array_values(array_filter($disks, fn (array $d, $n): bool => (string) ($d['name'] ?? $n) === $place, ARRAY_FILTER_USE_BOTH))[0] ?? [];
}

/** An array disk itself, or all disks of a pool: place => hippoFileDisks() */
function hippoWhyDisks(string $place, array $all): array
{
    return array_filter($all, fn (array $d, $n): bool => $d['place'] === 'data' && (string) $n === $place || $d['place'] === 'pool' && $d['pool'] === $place, ARRAY_FILTER_USE_BOTH);
}

/** Does Unraid say of this place that it can't be mounted */
function hippoWhyShut(array $disks, string $place): bool
{
    foreach ($disks as $section => $d) {
        if ((string) ($d['name'] ?? $section) === $place) {
            return str_starts_with((string) ($d['fsStatus'] ?? ''), 'Unmountable');
        }
    }
    return false;
}

/**
 * Why a place can't be investigated, null: it can. emulated: parity computes its content, and reading it would wake every other disk · gone: no disk of it is there · unsure: another one says the same serial
 */
function hippoWhyNot(string $place, array $disks, string $sys): ?string
{
    $all = hippoFileDisks($disks);
    $mine = hippoWhyDisks($place, $all);
    return match (true) {
        !$mine || array_filter($mine, fn (array $d): bool => hippoKernel(basename((string) $d['device']), $sys) === null) !== [] => 'gone',
        array_filter($mine, fn (array $d): bool => $d['twin']) !== [] => 'unsure',
        array_filter($mine, fn (array $d): bool => $d['place'] === 'data' && in_array((string) ($d['status'] ?? ''), DISKSTATE_EMULATED, true)) !== [] => 'emulated',
        default => null,
    };
}

/** «Investigate»: started, or refused with the reason */
function hippoWhyAsk(string $place, ?callable $start = null): void
{
    $paths = hippoPaths();
    $disks = readCfg((string) $paths['disks_ini'], true);
    if (!hippoWhyShut($disks, $place) || hippoWhyNot($place, $disks, (string) ($paths['block'] ?? '/sys/class/block')) !== null) {
        throw new Problem('not_there');
    }
    if ($GLOBALS['hippoExam'] !== null || hippoExamRuns() !== null) {
        throw new Problem('exam_runs');
    }
    $why = hippoHolds(readCfg((string) $paths['var_ini']), $disks, [], false);
    if (in_array($why, ['array', 'building'], true)) {
        throw new Problem("not_now_$why");
    }
    ($start ?? function (string $place): void {
        $GLOBALS['hippoExam'] = hippoStart(HIPPO_WHY_JOB, [$place], true, HIPPO_WHY_WAIT);
        if ($GLOBALS['hippoExam'] === null) {
            throw new Problem('exam_start');
        }
        $GLOBALS['hippoExam']['one'] = true;
    })($place);
}

/** The job `hippocrash-why <place>`, a process of its own under the examination's lock: one place read, and what he found kept in RAM. $scan: the look before it, $hired: the tests' */
function hippoWhyJob(array $args, ?array $paths = null, ?callable $scan = null, ?callable $hired = null): int
{
    $paths ??= hippoPaths();
    $hired ??= fn (): bool => deskHired('hippocrash');
    $place = (string) ($args[0] ?? '');
    $sys = (string) ($paths['block'] ?? '/sys/class/block');
    $lock = @fopen(hippoExamLock(), 'ce');
    if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
        return 0;
    }
    @unlink(hippoExamStopped());
    $disks = readCfg((string) $paths['disks_ini'], true);
    $since = hippoWhyStart(readCfg((string) $paths['var_ini']));
    $ids = hippoWhyIds($place, $disks, $since);
    $mine = hippoWhyDisks($place, hippoFileDisks($disks));
    if (!$hired() || !hippoWhyShut($disks, $place) || hippoWhyNot($place, $disks, $sys) !== null) {
        return 0;
    }
    writeAtomic(hippoExamSaid(), jsonEncode(['n' => 1, 'of' => 1, 'name' => $place, 'one' => true, 'why' => true]), 0600, 0, 0);
    try {
        // should it never come to an end, that is what stays of it
        hippoWhyKeep($place, ['id' => $ids, 't' => time(), 'kind' => 'unknown', 'code' => 'hung', 'open' => true, 'disks' => [], 'seen' => []], $disks, $since);
        $state = ($scan ?? fn (): array => hippoScan(true))();
        $patients = is_array($state['patients'] ?? null) ? $state['patients'] : [];
        // what his memory has of it. Only his own word «I have never seen it running here» lets a disk count as one nobody knows a file system of
        $cases = array_merge(...array_column(array_filter($patients, fn (array $p): bool => $p['name'] === $place), 'cases'));
        $was = (string) (array_column(array_filter($cases, fn (array $c): bool => ($c['sit'] ?? '') === 'lost'), 'p')[0]['was'] ?? '');
        $file = hippoFile()['disks'];
        $log = (string) ($paths['syslog'] ?? '/var/log/syslog');
        $about = ['text' => (string) @file_get_contents($log, false, null, max(0, (int) @filesize($log) - HIPPO_WHY_LOG)), 'pools' => hippoWhyPools((string) ($paths['kstat'] ?? '/proc/spl/kstat/zfs')),
                  'type' => (string) (hippoWhyPlace($place, $disks)['fsType'] ?? ''), 'fs' => $was, 'was' => !in_array('unsure', array_column($cases, 'sit'), true),
                  'places' => array_values(array_diff(array_map(fn ($d, $n): string => (string) ($d['name'] ?? $n), $disks, array_keys($disks)), [$place])),
                  'mine' => array_values(array_map(fn (array $d): string => hippoOnDisk((string) $d['device']), $mine))];
        $all = $raw = [];
        foreach ($mine as $n => $d) {
            if (!$hired() || is_file(hippoExamStopped())) {
                hippoWhyKeep($place, null, $disks, $since);
                return 0;                   // let go, or cancelled
            }
            $x = hippoWhyRead((string) $n, $d, $file[diskstateId($d)] ?? null, $paths, $about);
            $raw[$n] = $x['raw'];
            $all[] = hippoWhyJudge($x);
        }
        $found = hippoWhyAll($all, max(array_column($mine, 'mates')));
        // first the answer, then the record: whatever becomes of that, the answer stands
        $now = readCfg((string) $paths['disks_ini'], true);
        hippoWhyKeep($place, $hired() ? ['id' => $ids, 't' => time()] + $found : null, $now, hippoWhyStart(readCfg((string) $paths['var_ini'])));
        // the disk is only shown otherwise than it is: an examination would take that for a table that is gone
        $mine = array_filter($mine, fn ($n): bool => !in_array((string) $n, array_column(array_filter($all, fn (array $x): bool => ($x['code'] ?? '') === 'adapter'), 'name'), true), ARRAY_FILTER_USE_KEY);
        if ($found['kind'] !== 'reads' && $hired()) {
            hippoWhyRecord($mine, $raw, hippoExamIll($disks, $patients, $sys, $file), $sys);
        }
    } finally {
        @unlink(hippoExamSaid());
        @unlink(hippoExamStopped());
    }
    return 0;
}

/** His record of these disks brought up to date by the examination's own rules: a table, a mark or a header that is gone has a way back there. $raw: an array disk's, as it was read (hippoWhyRead()) */
function hippoWhyRecord(array $mine, array $raw, array $ill, string $sys): void
{
    foreach ($mine as $n => $d) {
        if (in_array((string) $n, $ill, true) || ($byid = hippoSureName($d, $sys)) === '') {
            continue;
        }
        try {
            hippoExamDisk((string) $n, $d, $byid, $sys, $d['place'] === 'data' ? $raw[$n] ?? ['dev' => null, 'bare' => false, 'uuid' => ''] : null);
        } catch (RuntimeException $e) {
            logLine('Dr. Hippocrash: his disk file could not be written - ' . $e->getMessage());
            return;
        }
    }
}

// ===================================================================== his judgement with it

/**
 * A patient's cases with what «Investigate» found: `ask` — its button can be offered —, `why` — the answer. A known cause has a title and a board of its own. What the disk file says goes first (hippoOneAdvice()): there
 * only the evidence is added. $all: the names of all places that can't be mounted now
 */
function hippoWhyCases(array $f, string $name, array $cases, array $all): array
{
    foreach ($cases as $i => $c) {
        $shut = in_array($c['sit'], [...HIPPO_CLOSED, 'retyped'], true);
        if (!$shut && empty($c['p']['shut']) || $c['level'] === 'wait') {
            continue;
        }
        $may = $shut && $f['ready'] && !$f['building'] && hippoWhyNot($name, $f['disks'], (string) ($f['paths']['block'] ?? '')) === null;
        $x = $f['why'][$name] ?? null;
        $x = $x !== null && $x['id'] === hippoWhyIds($name, $f['disks'], $f['why_start']) && (empty($x['open']) || empty($f['why_runs'])) ? $x : null;
        $cases[$i] += $may ? ['ask' => true] : [];
        if ($x === null) {
            // his first step — unless the examination is it already (hippoExamFirst()): there this button stands too, for the same click brings the disk's record up to date
            if ($may && $c['sit'] !== 'retyped' && is_array($c['board']) && !in_array('@exam_first', array_column($c['board']['parts'], 0), true)) {
                $cases[$i]['board']['parts'] = [['@why_first', HIPPO_PARTS['why_first']], ...array_map(fn (array $p): array => $p[0] === 'diag' ? ['@diag_too', HIPPO_PARTS['diag_too']] : $p, $c['board']['parts'])];
            }
            continue;
        }
        $with = array_values(array_diff($all, [$name]));
        $cases[$i]['why'] = array_diff_key($x, ['id' => 1, 'open' => 1]) + ['with' => $with];
        if (($x['kind'] !== 'unknown' || isset(HIPPO_WHY_HOLD[$x['code'] ?? ''])) && $shut && $c['sit'] !== 'retyped' && is_array($c['board'])) {
            $cases[$i]['board'] = ['calm' => false, 'parts' => hippoWhyBoard($x, $c['p'], $with !== [], ($x['disks'] ?? []) === [$name] && !empty($f['file'][$name]['way']['table']))];
        }
    }
    return $cases;
}

/** What to leave alone and the next safe step, by what he found. $p: the case's, $many: more places can't be mounted, $sheet: the disk's record has the way back for its table */
function hippoWhyBoard(array $x, array $p, bool $many, bool $sheet): array
{
    if ($x['kind'] === 'damaged') {
        // the office's tested advice for a file system that was there: Unraid's own check, or whom to ask. Several places at once: that is seldom the disks
        $parts = diskstateBoardParts(diskstateBoard(['sit' => 'lost', 'was' => (string) $x['fs']] + $p) ?? ['calm' => false, 'say' => [], 'more' => []]);
        // … but never before the diagnostics are kept: switched off, the server forgets what it has written down
        $at = (int) array_search('diag', array_column($parts, 0), true) + 1;
        return $many ? [...array_slice($parts, 0, $at), ['@why_cables', HIPPO_PARTS['why_cables']], ...array_slice($parts, $at)] : $parts;
    }
    $hold = array_filter([HIPPO_WHY_HOLD[$x['code'] ?? ''] ?? '']);
    $say = match ($x['kind']) {
        'unknown'       => $x['code'] === 'held' ? [...$hold, '@format', 'format', '@why_copy', '@diag_too', '@why_ask'] : ($x['code'] === 'adapter' ? ['@format', 'format', '@diag_too', ...$hold, '@why_ask'] : ['@format', 'format', ...$hold, '@diag_too', '@why_ask']),
        'mark'          => ['@format', 'format', '@why_marks', '@diag_too', !empty($x['luks']) ? '@why_type_luks' : '@why_type', '@why_type_back'],
        'kernel'        => ['@format', 'format', '@diag_too', '@why_restart', 'always'],
        'front', 'gone' => ['@format', 'format', '@why_table', '@diag_too', $sheet ? '@sheet' : '@why_ask'],
        'imported'      => ['@format', 'format', '@diag_too', '@why_free', 'always'],
        'log'           => ['@format', 'format', ...(preg_match('/^disk\d+$/D', (string) ($p['name'] ?? '')) === 1 ? [] : ['@why_members']), '@why_log', '@why_log_copy', '@diag_too'],
        'reads'         => ['@format', 'format', '@diag_too', $many ? '@why_cables' : '@why_cable', 'always'],
        default         => ['emptied', 'format', ...($many ? ['@why_others'] : []), '@why_empty', 'always'],
    };
    return array_map(fn (string $k): array => [$k, $k[0] === '@' ? HIPPO_PARTS[substr($k, 1)] : DISKSTATE_PARTS[$k]], $say);
}
