<?php
declare(strict_types=1);

/*
 * «Investigate»: why can't this disk be mounted? Only on the user's click, one disk or pool at a time, and he only looks: every byte comes through hippoAsk() (`start` and `spot`: dd past the page
 * cache, HIPPO_ASKS), the rest from RAM — the kernel's partitions, its lines in the syslog, the pools ZFS has imported. Nothing is mounted, no tool that could mend anything is started, and he offers
 * to mend nothing: he says what it is, whether the files are probably still there, what to leave alone, and the next safe step.
 *
 * An array disk is read as itself (sdX), never through the array's device (mdXp1): that one computes what it can't read from all other disks, and would wake them. A disk with counted errors isn't
 * read at all.
 *
 * What he knows (HIPPO_WHY), each only by signs that leave no doubt, all recorded on images (tests/fixtures/hippowhy, Unraid 7.4.0, 2027-01-01) — else `unknown`:
 *   mark      a live XFS (superblock, both allocation headers and the root folder read right) and beside it the mark of a file system from before. Two marks alone say nothing: on a real ZFS disk an old
 *             XFS mark may stand in front (its root folder is gone then, and ZFS's first label reads right). The root folder must lie where ZFS's first label would: only one of the two can be alive
 *   kernel    the table on the disk is good, and the running server still works with another one
 *   front     the table's beginning is damaged, its second copy at the disk's end reads right (GPT) · gone  no table at all, and a file system where Unraid puts one or where the record has it
 *   imported  ZFS runs this very disk already in a pool: the same number, and the disk among its devices
 *   log       btrfs: the superblock reads right, every device is there, and the kernel stopped at the log of the last seconds, at nothing else
 *   damaged   the file system's own beginnings read wrong, or the kernel says so
 *   reads     the disk or the way to it fails: errors counted, or it didn't answer
 *   empty     nothing but zeros at the beginning, at the end and at HIPPO_WHY_SPOTS places between, on a disk nobody knows a file system of
 *
 * The answer lies in RAM (hippoWhyFile()): place => {id, t, kind, …}. It holds as long as this disk is there and can't be mounted; after a restart of the server it has to be looked for anew
 */

const HIPPO_WHY_JOB   = 'hippocrash-why';
const HIPPO_WHY       = ['mark', 'kernel', 'front', 'gone', 'imported', 'log', 'damaged', 'reads', 'empty'];
const HIPPO_WHY_WAIT  = 300;               // s: all of it
const HIPPO_WHY_SPOTS = 48;                // places of 64 KiB read before a disk is called empty
const HIPPO_WHY_LOG   = 4 << 20;           // bytes: so much of the syslog's end is read
const HIPPO_WHY_LINES = 8;                 // the kernel's lines kept as evidence
const HIPPO_ZFS_LABEL = 262144;            // bytes of one of ZFS's four labels: two at the beginning, two at the end
/** Marks at a fixed place: type => [[offset, bytes], …] (libblkid's own). XFS, ZFS, btrfs and LUKS are read, not only recognised */
const HIPPO_WHY_MARKS = ['ext' => [[1080, "\x53\xef"]], 'ntfs' => [[3, 'NTFS    ']], 'exfat' => [[3, 'EXFAT   ']], 'vfat' => [[82, 'FAT32   ']], 'reiserfs' => [[65588, 'ReIsEr']],
    'swap' => [[4086, 'SWAPSPACE2']], 'lvm' => [[512, 'LABELONE']], 'mdraid' => [[4096, "\xfc\x4e\x2b\xa9"], [0, "\xfc\x4e\x2b\xa9"]]];

// ===================================================================== what stands on it (pure: $read gives the bytes)

/** An XFS at $at: {sb: its superblock is there and right, sum: false — its checksum is wrong, ag: its allocation headers are there, root: where its root folder lies, live: that folder reads right}; null: no sign of one */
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
    $out = ['sb' => $sane, 'sum' => $sum, 'ag' => (bool) $ags, 'root' => null, 'live' => false, 'uuid' => bin2hex($x['uuid'])];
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
            'devices' => unpack('P', substr($b, 0x88, 8))[1], 'uuid' => bin2hex(substr($b, 0x20, 16))];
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
    $spare = $btrfs === null && $size > 65 * HIPPO_MIB ? $read(64 * HIPPO_MIB, 4096) : '';
    if ($spare === null) {
        return null;
    }
    $luks = substr($a, 0, 6) === "LUKS\xba\xbe";
    array_push($marks, ...($xfs !== null && substr($a, 0, 4) === 'XFSB' ? [['xfs', 0]] : []), ...($btrfs !== null ? [['btrfs', 65536]] : []), ...($luks ? [['luks', 0]] : []));
    foreach (HIPPO_WHY_MARKS as $type => $places) {
        foreach ($places as [$at, $bytes]) {
            if (substr($a, $at, strlen($bytes)) === $bytes && !($type === 'ext' && $xfs !== null)) {
                $marks[] = [$type, $at];
            }
        }
    }
    return ['xfs' => $xfs, 'zfs' => array_filter($zfs), 'btrfs' => $btrfs, 'spare' => hippoWhyBtrfs($spare, 64 * HIPPO_MIB), 'luks' => $luks, 'marks' => $marks, 'zero' => trim($a, "\0") === '' && trim($z, "\0") === ''];
}

/** The one file system that certainly lives there: xfs | zfs | btrfs | luks, null: none, or nobody can say which */
function hippoWhyLives(?array $s): ?string
{
    $x = $s['xfs'] ?? null;
    $first = isset($s['zfs'][0]);
    // both can't be: XFS's root folder lies in the middle of ZFS's first label
    $under = $x !== null && $x['live'] && $x['ag'] && ($x['root'] >= 16384 && $x['root'] < HIPPO_ZFS_LABEL || !in_array('zfs', array_column($s['marks'], 0), true) && !$s['zfs']);
    $is = array_keys(array_filter(['xfs' => $under && !$first, 'zfs' => $first && !($x !== null && $x['live']), 'btrfs' => ($s['btrfs']['good'] ?? null) === true && !$first && !($x !== null && $x['live']), 'luks' => !empty($s['luks'])]));
    return count($is) === 1 ? $is[0] : null;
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

/** What the kernel's lines say of the file system: log — it stopped at btrfs's log and at nothing else · bad — it is damaged · null: nothing of that kind */
function hippoWhySays(array $lines): ?string
{
    $all = implode("\n", $lines);
    if (preg_match('/missing/i', $all)) {
        return null;                        // btrfs lacks one of its devices: that is another matter
    }
    $log = preg_match('/failed to (?:read|recover) log tree|btrfs_replay_log|btrfs_recover_log_trees|replay_one_buffer/i', $all) === 1;
    $tries = explode('start tree-log replay', $all);
    $other = '/tree root|chunk root|chunk tree|transid|csum mismatch|checksum verify|corrupt leaf|corrupt node/i';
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
 * Is this very device one of an imported pool's? null: ZFS didn't say, or it wasn't asked — a disk of the pool may sleep, and nobody wakes it. $guid: the device's number by its label, $names: what the device
 * goes by, $mine: the disks looked at
 */
function hippoWhyMember(string $pool, string $guid, array $names, array $paths, array $mine): ?bool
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
    return isset($has[$guid]) && $has[$guid] !== '' ? in_array($on[$guid], $names, true) : array_intersect($on, $names) !== [];
}

// ===================================================================== one disk read

/**
 * What there is to know of one disk, for hippoWhyJudge(). It stops at the first question the disk doesn't answer. $d: hippoFileDisks(), $e: its entry in the disk file, $about: {text: the syslog's end,
 * pools: hippoWhyPools(), was: did anybody see a file system on it, mine: the devices looked at}
 */
function hippoWhyRead(string $name, array $d, ?array $e, array $paths, array $about): array
{
    $sys = (string) ($paths['block'] ?? '/sys/class/block');
    $k = hippoKernel(basename((string) $d['device']), $sys);
    $x = ['name' => $name, 'place' => $d['pool'] ?? $name, 'dev' => $k['dev'] ?? '', 'type' => (string) ($d['fsType'] ?? ''), 'errors' => num((string) ($d['numErrors'] ?? '0')), 'was' => $about['was'] || ($e['uuid'] ?? '') !== '' || !empty($e['marks']),
          'record' => false, 'silent' => $k === null, 'io' => false, 'log' => [], 'open' => null];
    if ($k === null || $k['size'] < 8 * HIPPO_MIB) {
        return ['silent' => true] + $x;
    }
    $x['record'] = is_array($e['table'] ?? null) && ($e['size'] ?? null) === $k['size'];
    $data = hippoDataPart($name, $d, $k, $sys, $e ?? []);
    $part = $k['parts'][$data['nr'] ?? 0] ?? null;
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
    $spare = $x['table'] === null ? hippoGpt($end, $k['size'] - HIPPO_MIB, $k['size'] - $k['sector'], $k['sector']) : null;
    $x['spare'] = ($spare['parts'] ?? []) !== [] ? $spare['parts'] : null;
    $x['same'] = $x['table'] === null || ($k['parts'] !== [] && hippoKernelHas($k['parts'], $x['table']));
    $x['here'] = $part === null ? null : hippoWhyStands($on($k['dev'], $part['start']), ($data['size'] ?? 0) > 0 ? min($data['size'], $part['size']) : $part['size']);
    if (!$dead && !empty($x['here']['luks']) && $dm !== [] && preg_match('/^dm-\d+$/D', $dm[0])) {
        // it is open: what is inside is what can't be mounted
        $inner = num(trim((string) @file_get_contents("$sys/$dm[0]/size"))) * 512;
        $x['open'] = $inner > 0 ? hippoWhyStands($on($dm[0], 0), $inner) : null;
    }
    // where the table on the disk, its second copy, the record or Unraid's habit has the data
    $nr = $data['nr'] ?? 1;
    $lay = $x['table']['parts'] ?? $x['spare'];
    $of = $x['record'] ? array_column($e['table']['parts'], null, 0)[(int) ($e['part'] ?? 1)] ?? null : null;
    $try = match (true) {
        $lay !== null => array_values(array_filter($lay, fn (array $p): bool => $p[0] === $nr || count($lay) === 1)),
        default => [...($of !== null ? [$of] : []), ...array_map(fn (int $at): array => [1, $at, $k['size'] - $at], $k['sector'] === 512 ? [32768, HIPPO_MIB, 32256] : [32768, HIPPO_MIB])],
    };
    $x['there'] = null;
    $found = [];
    foreach (!$dead && ($x['table'] === null || !$x['same']) ? $try : [] as [, $at, $size]) {
        // without a table nobody knows where the partition ended: what stands at its end says nothing then
        $s = $at % $k['sector'] !== 0 || $at + $size > $k['size'] ? null : hippoWhyStands($on($k['dev'], $at), intdiv($size, $k['sector']) * $k['sector']);
        if (hippoWhyLives($s) !== null) {
            $found[$at] = ['at' => $at, 'fs' => hippoWhyLives($s)];
        }
    }
    $x['there'] = $found[$of[1] ?? -1] ?? (count($found) === 1 ? reset($found) : null);         // two of them, from two layouts: nobody can say which one holds
    $zero = $x['table'] === null ? trim($start, "\0") === '' && trim($end, "\0") === '' : !empty($x['here']['zero']);
    [$from, $size] = $x['table'] === null || $part === null ? [0, $k['size']] : [$part['start'], $part['size']];
    for ($i = 1; $zero && !$dead && $i <= HIPPO_WHY_SPOTS; $i++) {
        $zero = trim((string) $ask($k['dev'], $from + intdiv(intdiv($size, HIPPO_WHY_SPOTS + 1) * $i, 65536) * 65536, 65536), "\0") === '';
    }
    $x['zero'] = $zero && !$dead;
    $stands = $x['open'] ?? $x['here'];
    $label = $stands['zfs'][0] ?? null;
    $as = $label === null ? null : $about['pools'][$label['pool']] ?? null;
    $x['in'] = $as === null ? null : ['pool' => $as, 'mine' => hippoWhyMember($as, $label['dev'], [$k['dev'], $data['dev'] ?? '', ...$dm], $paths, $about['mine'])];
    return ['silent' => $dead] + $x;
}

// ===================================================================== the judgement (pure)

/** One disk: {kind: HIPPO_WHY, fine — its part of a pool reads right — or unknown, code: which unknown, proof: [[key, params], …], …}. $x: hippoWhyRead() */
function hippoWhyJudge(array $x): array
{
    $proof = [];
    $say = function (string $kind, array $more = []) use (&$proof, $x): array {
        return ['kind' => $kind, 'name' => $x['name'], 'proof' => $proof, 'log' => array_slice($x['log'], -HIPPO_WHY_LINES)] + $more;
    };
    if ($x['errors'] > 0 || $x['io'] || $x['silent']) {
        $proof[] = $x['errors'] > 0 ? ['errors', ['n' => $x['errors']]] : [$x['io'] ? 'io' : 'silent', []];
        return $say('reads');
    }
    if (!isset($x['here']) && !array_key_exists('table', $x)) {
        return $say('unknown');             // Unraid itself doesn't call it well: not read
    }
    $s = $x['open'] ?? $x['here'];
    $lives = hippoWhyLives($s);
    $proof[] = match (true) {
        $x['table'] !== null => [$x['same'] ? 'table_ok' : 'table_kernel', []],
        $x['spare'] !== null => ['table_front', []],
        default => ['table_none', []],
    };
    if ($x['there'] !== null) {
        $proof[] = ['lies', ['fs' => $x['there']['fs'], 'at' => $x['there']['at']]];
    }
    if ($x['table'] !== null && !$x['same'] && $lives === null) {
        return $say('kernel', ['fs' => $x['there']['fs'] ?? null]);
    }
    if ($x['table'] === null && $x['spare'] !== null && ($x['there'] !== null || $lives !== null)) {
        return $say('front', ['fs' => $x['there']['fs'] ?? $lives, 'record' => $x['record']]);
    }
    if ($x['table'] === null && $x['spare'] === null && $x['there'] !== null) {
        return $say('gone', ['fs' => $x['there']['fs'], 'record' => $x['record']]);
    }
    if ($x['zero']) {
        $proof[] = ['zero', ['n' => HIPPO_WHY_SPOTS]];
        return $x['was'] ? $say('unknown', ['code' => 'zero']) : $say('empty');
    }
    if ($x['table'] === null || !$x['same'] || $s === null) {
        return $say('unknown');
    }
    // the table is right: what stands in its partition
    array_push($proof, ...hippoWhyProof($s));
    if (!empty($s['luks'])) {
        return $say('unknown', ['code' => 'closed']);
    }
    $xfs = $s['xfs'];
    $says = hippoWhySays($x['log']);
    if ($lives === 'zfs') {
        if ($x['in'] !== null) {
            $proof[] = ['in', ['pool' => $x['in']['pool']]];
            return match (true) {
                $x['in']['mine'] !== true => $say('unknown', ['code' => 'number', 'other' => $x['in']['pool']]),
                $x['in']['pool'] === $x['place'] => $say('unknown', ['code' => 'runs']),
                default => $say('imported', ['other' => $x['in']['pool']]),
            };
        }
        return $xfs !== null ? $say('unknown', ['code' => 'real']) : $say('fine', ['fs' => 'zfs']);
    }
    if ($s['zfs'] && $lives === null) {
        return $say('unknown');             // two of them, and nobody can say which one lives
    }
    if ($lives === 'xfs') {
        $old = array_values(array_unique(array_diff(array_column($s['marks'], 0), ['xfs'])));
        return match (true) {
            $says !== null => $say('damaged', ['fs' => 'xfs']),
            $old !== [] => $say('mark', ['fs' => 'xfs', 'old' => $old, 'auto' => in_array(diskstatePlain($x['type']), ['', 'auto'], true)]),
            default => $say('fine', ['fs' => 'xfs']),
        };
    }
    if ($lives === 'btrfs') {
        return $says === 'log' && $s['btrfs']['log'] ? $say('log', ['fs' => 'btrfs', 'uuid' => $s['btrfs']['uuid'], 'devices' => $s['btrfs']['devices']])
            : ($says === 'bad' ? $say('damaged', ['fs' => 'btrfs']) : $say('fine', ['fs' => 'btrfs', 'uuid' => $s['btrfs']['uuid'], 'devices' => $s['btrfs']['devices']]));
    }
    if ($xfs !== null && !in_array('zfs', array_column($s['marks'], 0), true)) {
        return $say('damaged', ['fs' => 'xfs']);
    }
    return ($s['btrfs']['good'] ?? null) === false || ($s['spare']['good'] ?? null) === true ? $say('damaged', ['fs' => 'btrfs']) : $say('unknown');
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
    if ($s['marks']) {
        $out[] = ['marks', ['list' => array_slice($s['marks'], 0, 12)]];
    }
    return $out;
}

/**
 * The disks of one place put together: the same cause at one or more of them and nothing against it at the others — else nobody knows. $all: hippoWhyJudge() of each, $mates: how many disks the pool has
 */
function hippoWhyAll(array $all, int $mates): array
{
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
    if ($kind === 'empty' && count($all) < $mates) {
        $kind = 'unknown';
    }
    $first = $by[0] ?? [];
    $out = ['kind' => $kind, 'disks' => $kind === 'unknown' ? [] : array_column($by, 'name')] + array_intersect_key($first, ['fs' => 1, 'old' => 1, 'auto' => 1, 'other' => 1, 'record' => 1]);
    if ($kind === 'unknown') {
        $code = $first['code'] ?? null;
        $out['code'] = $off === [] ? (count($all) < $mates ? 'missing' : 'whole') : (count($off) > 1 ? 'mixed' : ($code ?? 'none'));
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

/** One place's answer kept (null: it goes), the others only as long as their disk is there and still can't be mounted. $disks: disks.ini */
function hippoWhyKeep(string $place, ?array $found, array $disks): void
{
    $all = array_filter([$place => $found] + hippoWhyKept());
    foreach ($all as $n => $x) {
        if (hippoWhyIds((string) $n, $disks) !== $x['id'] || !hippoWhyShut($disks, (string) $n)) {
            unset($all[$n]);
        }
    }
    if ($all) {
        writeAtomic(hippoWhyFile(), jsonEncode($all), 0600, 0, 0);
    } else {
        @unlink(hippoWhyFile());
    }
}

/** What his answer is about: the serials of a place's disks, what Unraid says of it and the type set there. Any of it another one, and it has to be looked for anew */
function hippoWhyIds(string $place, array $disks): string
{
    $d = array_values(array_filter($disks, fn (array $d, $n): bool => (string) ($d['name'] ?? $n) === $place, ARRAY_FILTER_USE_BOTH))[0] ?? [];
    return implode(' ', array_map('diskstateId', hippoWhyDisks($place, hippoFileDisks($disks)))) . '|' . ($d['fsType'] ?? '') . '|' . ($d['fsStatus'] ?? '');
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
    $ids = hippoWhyIds($place, $disks);
    $mine = hippoWhyDisks($place, hippoFileDisks($disks));
    if (!$hired() || !hippoWhyShut($disks, $place) || hippoWhyNot($place, $disks, $sys) !== null) {
        return 0;
    }
    writeAtomic(hippoExamSaid(), jsonEncode(['n' => 1, 'of' => 1, 'name' => $place, 'one' => true, 'why' => true]), 0600, 0, 0);
    try {
        // should it never come to an end, that is what stays of it
        hippoWhyKeep($place, ['id' => $ids, 't' => time(), 'kind' => 'unknown', 'code' => 'hung', 'open' => true, 'disks' => [], 'seen' => []], $disks);
        $state = ($scan ?? fn (): array => hippoScan(true))();
        $patients = is_array($state['patients'] ?? null) ? $state['patients'] : [];
        $was = array_filter($patients, fn (array $p): bool => $p['name'] === $place && !in_array('unsure', array_column($p['cases'], 'sit'), true)) !== [];
        $file = hippoFile()['disks'];
        $log = (string) ($paths['syslog'] ?? '/var/log/syslog');
        $about = ['text' => (string) @file_get_contents($log, false, null, max(0, (int) @filesize($log) - HIPPO_WHY_LOG)), 'pools' => hippoWhyPools((string) ($paths['kstat'] ?? '/proc/spl/kstat/zfs')), 'was' => $was,
                  'mine' => array_values(array_map(fn (array $d): string => hippoOnDisk((string) $d['device']), $mine))];
        $all = [];
        foreach ($mine as $n => $d) {
            if (!$hired() || is_file(hippoExamStopped())) {
                hippoWhyKeep($place, null, $disks);
                return 0;                   // let go, or cancelled
            }
            $e = $file[diskstateId($d)] ?? null;
            $all[] = hippoWhyJudge(hippoWhyRead((string) $n, $d, $e, $paths, $about));
        }
        $found = hippoWhyAll($all, max(array_column($mine, 'mates')));
        // his record of it brought up to date by the examination's own rules: a table, a mark or a header that is gone has a way back there
        if ($found['kind'] !== 'reads') {
            $ill = hippoExamIll($disks, $patients, $sys, $file);
            foreach ($mine as $n => $d) {
                if (!in_array((string) $n, $ill, true) && ($byid = hippoSureName($d, $sys)) !== '') {
                    hippoExamDisk((string) $n, $d, $byid, $sys);
                }
            }
        }
        $now = readCfg((string) $paths['disks_ini'], true);
        hippoWhyKeep($place, $hired() ? ['id' => $ids, 't' => time()] + $found : null, $now);
    } finally {
        @unlink(hippoExamSaid());
        @unlink(hippoExamStopped());
    }
    return 0;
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
        $x = $x !== null && $x['id'] === hippoWhyIds($name, $f['disks']) && (empty($x['open']) || empty($f['why_runs'])) ? $x : null;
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
        if (($x['kind'] !== 'unknown' || ($x['code'] ?? '') === 'real') && $shut && $c['sit'] !== 'retyped' && is_array($c['board'])) {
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
    $say = match ($x['kind']) {
        // (code `real`: ZFS lives there and an old XFS mark stands in front. The usual advice, XFS's check, would go for the wrong one)
        'unknown'       => ['@format', 'format', '@why_marks', '@diag_too', '@why_ask'],
        'mark'          => ['@format', 'format', '@why_marks', '@diag_too', !empty($x['auto']) ? '@why_type' : '@why_ask'],
        'kernel'        => ['@format', 'format', '@diag_too', '@why_restart', 'always'],
        'front', 'gone' => ['@format', 'format', '@why_table', '@diag_too', $sheet ? '@sheet' : '@why_ask'],
        'imported'      => ['@format', 'format', '@diag_too', '@why_free', 'always'],
        'log'           => ['@format', 'format', ...(preg_match('/^disk\d+$/D', (string) ($p['name'] ?? '')) === 1 ? [] : ['@why_members']), '@diag_too', '@why_ask'],
        'reads'         => ['@format', 'format', '@diag_too', $many ? '@why_cables' : '@why_cable', 'always'],
        default         => ['emptied', 'format', 'format_only', ...($many ? ['@why_others'] : []), '@why_empty', 'always'],
    };
    return array_map(fn (string $k): array => [$k, $k[0] === '@' ? HIPPO_PARTS[substr($k, 1)] : DISKSTATE_PARTS[$k]], $say);
}
