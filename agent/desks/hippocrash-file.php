<?php
declare(strict_types=1);

/*
 * Dr. Hippocrash's disk file: what is needed to find a disk's data again after a small accident — which disk belongs on which place, its
 * partition table, the mark its file system is known by, and (only when the user wants it) the header of an encrypted disk. Read in an
 * examination (hippocrash-exam.php), never by himself. HE WRITES TO NO DISK: the way back stands on a sheet for the user's own hands (hippoSheet()),
 * every line of it tried word for word (docs/DEVELOPMENT.md, «The lab»).
 *
 * Kept in the data folder (LETGO_DATA: gone with him), hippocrash-file.json:
 *   {v, at: the last examination, last: {at, how, slept, skipped, why}, wake, heads: the switch, disks: serial => {name, place: parity|data|pool, pool, id, byid, size, sector, fs, uuid, luks,
 *    seen, md: an array disk's device through which parity sees a write, part: the number of the partition its data lies in, psize: how long that is,
 *    table: a table (hippoTableKeep()) | null, new: another one found since, not yet the user's word | null, gone: {t, boot} — no valid table on the disk —, was: the ones before,
 *    marks: [[offset, hex], …], head: {t, uuid, bytes} | null, torn: {t, boot} — the header on the disk is broken}}
 * … and hippocrash-heads/<serial>.img.gz (0600), one header a disk, never on the flash. Tables, marks and places lie on the flash as well (hippoFlashFile(), written only when they
 * changed): one of the two is there when the other's disk dies.
 *
 * An accident never writes over the good copy: a table that is gone or another is kept beside it (`gone`, `new`) until the disk has the good one again, the user says «That was me»,
 * it is provably meant so (hippoTableIs()), or — `new` — HIPPO_SPLIT days went by. `gone` ends by itself when the server was started since and the kernel knows the partition again.
 */

const HIPPO_FILE   = 'hippocrash-file.json';
const HIPPO_HEADS  = 'hippocrash-heads';
const HIPPO_GAP    = 32768;                // bytes before the first partition kept with the table: a foreign table's rest in there goes with the way back (Unraid's partitions begin at 32 KiB or later)
const HIPPO_WAS    = 2;                    // tables kept besides the one that holds: three in all
const HIPPO_MIB    = 1 << 20;
const HIPPO_HEAD_MAX = 64 << 20;           // a LUKS header is 2 to 16 MiB

// ===================================================================== a partition table, from raw bytes

/**
 * The table in a disk's first and last bytes — or null: none a kernel would find the partitions by. $start: from byte 0, $end: up to the last byte.
 *   label: gpt | mbr · parts: [[number, first byte, bytes], …] · keep: how many bytes from 0 on are the table · tail: where its copy at the end begins, null: none, or not a good one ·
 *   key: what tells two tables apart (names and numbers of the partitions; not the bytes around them)
 *
 * @return array{label: string, parts: list<array{0: int, 1: int, 2: int}>, keep: int, tail: ?int, key: string}|null
 */
function hippoTable(string $start, string $end, int $size, int $sector): ?array
{
    if (!in_array($sector, [512, 4096], true) || $size < 4 * HIPPO_MIB || strlen($start) < HIPPO_GAP || substr($start, 510, 2) !== "\x55\xaa") {
        return null;
    }
    $parts = [];
    $gpt = false;
    for ($i = 0; $i < 4; $i++) {
        $p = unpack('Cboot/x3/Ctype/x3/Vfirst/Vcount', substr($start, 446 + 16 * $i, 16));
        $gpt = $gpt || $p['type'] === 0xEE;
        if ($p['type'] !== 0 && $p['count'] > 0) {
            $parts[] = [$i + 1, $p['first'] * $sector, $p['count'] * $sector];
        }
    }
    $fits = fn (array $list): bool => $list !== [] && !array_filter($list, fn (array $p): bool => $p[1] < $sector || $p[1] + $p[2] > $size);
    if (!$gpt) {
        return $fits($parts) ? ['label' => 'mbr', 'parts' => $parts, 'keep' => max(512, min(HIPPO_GAP, min(array_column($parts, 1)))), 'tail' => null, 'key' => md5('mbr' . substr($start, 440, 70))] : null;
    }
    $main = hippoGpt($start, 0, $sector, $sector);
    if ($main === null || !$fits($main['parts'])) {
        return null;
    }
    $from = $size - strlen($end);
    $copy = $main['other'] * $sector >= $from ? hippoGpt($end, $from, $main['other'] * $sector, $sector) : null;
    $first = min(array_column($main['parts'], 1));
    return ['label' => 'gpt', 'parts' => $main['parts'], 'keep' => max($main['end'], min(HIPPO_GAP, $first)),
            'tail' => $copy !== null && $copy['key'] === $main['key'] && $copy['at'] >= $from ? $copy['at'] : null, 'key' => $main['key']];
}

/** One of a GPT's two headers with its list, both checksums right, or null. $bytes begin at $from on the disk, the header at $at. at, end: where its list begins and ends */
function hippoGpt(string $bytes, int $from, int $at, int $sector): ?array
{
    $h = substr($bytes, $at - $from, $sector);
    if (strlen($h) < 92 || substr($h, 0, 8) !== 'EFI PART') {
        return null;
    }
    $x = unpack('Vlen/Vcrc/x4/Pself/Pother/Pfirst/Plast/a16id/Plist/Vn/Vbytes/Vsum', substr($h, 12, 80));
    if ($x['len'] < 92 || $x['len'] > $sector || $x['self'] * $sector !== $at || $x['bytes'] < 128 || $x['bytes'] > 4096 || $x['n'] < 1 || $x['n'] > 1024
        || crc32(substr_replace(substr($h, 0, $x['len']), "\0\0\0\0", 16, 4)) !== $x['crc']) {
        return null;
    }
    $list = $x['list'] * $sector;
    $entries = $list >= $from ? substr($bytes, $list - $from, $x['n'] * $x['bytes']) : '';
    if (strlen($entries) !== $x['n'] * $x['bytes'] || crc32($entries) !== $x['sum']) {
        return null;
    }
    $parts = [];
    for ($i = 0; $i < $x['n']; $i++) {
        $e = substr($entries, $i * $x['bytes'], 48);
        if (trim(substr($e, 0, 16), "\0") !== '') {
            $p = unpack('Pfirst/Plast', substr($e, 32, 16));
            $parts[] = [$i + 1, $p['first'] * $sector, ($p['last'] - $p['first'] + 1) * $sector];
        }
    }
    return ['parts' => $parts, 'other' => $x['other'], 'at' => $list, 'end' => $list + intdiv(strlen($entries) + $sector - 1, $sector) * $sector, 'key' => md5('gpt' . $x['id'] . rtrim($entries, "\0"))];
}

/** A table as it is kept: the raw bytes of both ends (packed), and in words as `sfdisk -d` says it. t: first seen · last: last seen */
function hippoTableKeep(array $table, string $start, string $end, int $size, string $text, int $now): array
{
    $raw = substr($start, 0, $table['keep']) . ($table['tail'] === null ? '' : substr($end, $table['tail'] - $size));
    return ['t' => $now, 'last' => $now, 'label' => $table['label'], 'key' => $table['key'], 'keep' => $table['keep'], 'tail' => $table['tail'], 'parts' => $table['parts'],
            'raw' => base64_encode((string) gzencode($raw, 9)), 'text' => $text];
}

/** A kept table's bytes: [the start, the end] — null when they aren't what they should be */
function hippoTableRaw(array $t, int $size): ?array
{
    $raw = @gzdecode((string) base64_decode((string) ($t['raw'] ?? ''), true));
    $keep = (int) ($t['keep'] ?? 0);
    $tail = is_int($t['tail'] ?? null) ? $size - $t['tail'] : 0;
    return is_string($raw) && $keep >= 512 && $tail >= 0 && strlen($raw) === $keep + $tail ? [substr($raw, 0, $keep), substr($raw, $keep)] : null;
}

// ===================================================================== what changed, and what that means

/**
 * What a disk's table is, against the one in the file ($e: the disk's entry, $t: the table on the disk now or null, $r: what else was read — hippoFileTake()):
 *   none     never had one, and nothing runs from it · first · same
 *   gone     no valid table on the disk, or not the partition the server is working with right now ($r['used']: where it begins): after the next start it isn't found
 *   meant    another one, and provably meant so: Unraid has mounted another file system on it, gave the disk another place, or the partition began where it did and grew
 *   changed  another one, and nobody knows who did it
 * On the way back from `gone` nothing is meant: a disk that has the good table again is `same`.
 */
function hippoTableIs(?array $e, ?array $t, array $r): string
{
    $old = $e['table'] ?? null;
    $used = $r['used'] ?? null;
    if ($t === null || ($used !== null && !in_array($used, array_column($t['parts'], 1), true))) {
        return $old !== null || $used !== null ? 'gone' : 'none';
    }
    if ($old === null || $old['key'] === $t['key']) {
        return $old === null ? 'first' : 'same';
    }
    $uuid = (string) ($e['uuid'] ?? '');
    $size = fn (array $parts): int => (int) (array_column($parts, 2, 1)[$used ?? -1] ?? 0);
    return match (true) {
        [$e['place'] ?? '', $e['pool'] ?? null] !== [$r['place'], $r['pool']] => 'meant',
        !empty($r['mounted']) && $uuid !== '' && ($r['uuid'] ?? '') !== '' && $uuid !== $r['uuid'] => 'meant',
        !empty($r['mounted']) && $uuid !== '' && $uuid === ($r['uuid'] ?? '') && $size($old['parts']) > 0 && $size($t['parts']) > $size($old['parts']) => 'meant',
        default => 'changed',
    };
}

/**
 * A disk's entry brought up to date with what was read. $r: name, place, pool, id, byid, size, sector, fs, luks, md, part, psize; uuid, marks (hippoMarks()); table: hippoTable()|null, start, end: the raw bytes,
 * text: sfdisk's words; used: where the partition begins the server works with, null: with none; mounted; boot: this start of the server
 */
function hippoFileTake(?array $e, array $r, int $now): array
{
    $t = $r['table'] === null ? null : hippoTableKeep($r['table'], $r['start'], $r['end'], $r['size'], $r['text'], $now);
    $is = hippoTableIs($e, $t, $r);
    $old = $e['table'] ?? null;
    $was = array_values(array_filter((array) ($e['was'] ?? []), 'is_array'));
    $new = $e['new'] ?? null;
    $gone = null;
    if (in_array($is, ['first', 'meant'], true)) {
        [$old, $was, $new] = [$t, hippoWas($old, $was, $t), null];
    } elseif ($is === 'same') {
        // the same table: its bytes anew, but never a whole copy for one whose second half is broken
        $old = ($t['tail'] !== null || $old['tail'] === null ? $t : $old);
        $old = ['t' => (int) ($e['table']['t'] ?? $now), 'last' => $now] + $old;
        $new = null;
    } elseif ($is === 'changed') {
        $new = ['t' => is_array($new) && ($new['key'] ?? '') === $t['key'] ? (int) $new['t'] : $now] + $t;
        if ($new['t'] <= $now - HIPPO_SPLIT * 86400) {
            [$old, $was, $new] = [$new, hippoWas($old, $was, $new), null];            // nobody said otherwise for so long
        }
    } elseif ($is === 'gone') {
        $gone = ['t' => (int) ($e['gone']['t'] ?? $now), 'boot' => (string) ($r['boot'] ?? '')];
    }
    $sure = !in_array($is, ['gone', 'changed'], true);          // what the disk says of itself is taken over only from one whose table holds
    $keep = array_intersect_key($r, array_flip(['name', 'place', 'pool', 'id', 'byid', 'size', 'sector', 'fs', 'luks', 'md', 'part', 'psize']));
    if (!$sure && ($e['psize'] ?? 0) > 0) {
        // where its data lay: the kernel knows no partition any more, or the foreign table's. The sheet writes only onto one of the right size
        $keep = ['part' => $e['part'], 'psize' => $e['psize']] + ($r['md'] === null && $e['name'] === $r['name'] ? ['md' => $e['md'] ?? null] : []) + $keep;
    }
    return $keep + ['uuid' => $sure && ($r['uuid'] ?? '') !== '' ? $r['uuid'] : (string) ($e['uuid'] ?? ''), 'marks' => $sure && $r['marks'] ? $r['marks'] : (array) ($e['marks'] ?? []),
                    'seen' => $now, 'table' => $old, 'new' => $new, 'gone' => $gone, 'was' => $was] + ($e ?? []);
}

/** The table that held until now goes to the ones before it: HIPPO_WAS of them, none twice, nor the one that holds from now on ($now) */
function hippoWas(?array $old, array $was, ?array $now): array
{
    return $old === null ? $was : array_slice([$old, ...array_values(array_filter($was, fn (array $x): bool => !in_array($x['key'] ?? '', [$old['key'], $now['key'] ?? null], true)))], 0, HIPPO_WAS);
}

/** «That was me»: the other table is the one that holds now, the one before it stays kept */
function hippoFileMine(array $e): array
{
    return !is_array($e['new'] ?? null) ? $e : ['table' => $e['new'], 'was' => hippoWas($e['table'] ?? null, (array) ($e['was'] ?? []), $e['new']), 'new' => null] + $e;
}

/**
 * How a disk's table stands NOW, without reading it: none | ok | gone | changed. $kernel: where the partitions begin the server knows (RAM), null: the disk isn't there, or nobody can say —
 * a disk whose table the kernel found no partition by, since the server was started, has none any more, examined or not. $boot: this start of the server
 */
function hippoFileStands(array $e, ?array $kernel, string $boot, int $now): string
{
    $table = is_array($e['table'] ?? null) ? $e['table'] : null;
    if ($table !== null && $kernel === []) {
        return 'gone';
    }
    if (is_array($e['gone'] ?? null)) {
        // started anew since, and the partition is there again: the kernel read a good table
        $back = $table !== null && ($e['gone']['boot'] ?? '') !== $boot && array_intersect($kernel ?? [], array_column((array) $table['parts'], 1));
        return $back ? 'ok' : 'gone';
    }
    if (is_array($e['new'] ?? null) && clockPast((int) ($e['new']['t'] ?? 0), $now) > $now - HIPPO_SPLIT * 86400) {
        return 'changed';
    }
    return $table !== null ? 'ok' : 'none';
}

// ===================================================================== the mark of a file system, the header of an encrypted disk

/**
 * The marks a file system is known by, as `wipefs -n -J` lists them (ZFS has two at each end), with their bytes: [[offset, hex], …]; [] when one can't be read — half of them are none.
 * $read: fn (offset, length): what stands there
 */
function hippoMarks(array $json, callable $read): array
{
    $out = [];
    foreach ((array) ($json['signatures'] ?? []) as $s) {
        $at = is_string($s['offset'] ?? null) && preg_match('/^0x[0-9a-f]{1,12}$/D', $s['offset']) ? (int) hexdec($s['offset']) : -1;
        $n = (int) ($s['length'] ?? 0);
        $bytes = $at >= 0 && $n >= 1 && $n <= 64 && count($out) < 8 ? (string) $read($at, $n) : '';
        if ($bytes === '' || strlen($bytes) !== $n) {
            return [];
        }
        $out[] = [$at, bin2hex($bytes)];
    }
    return $out;
}

/**
 * The LUKS header at the beginning of $bytes, or null when it isn't whole (LUKS2: both copies with the right checksum). uuid · bytes: how long header and key slots are ·
 * need: how much more has to be read to say so (then nothing else) · used: [[offset, bytes], …] — the areas in use; what lies between them is nobody's
 */
function hippoHead(string $bytes): ?array
{
    $version = substr($bytes, 0, 6) === "LUKS\xba\xbe" ? unpack('n', substr($bytes, 6, 2) . "\0\0")[1] : 0;
    if ($version === 1 && strlen($bytes) >= 592) {
        $key = unpack('N', substr($bytes, 108, 4))[1];
        $used = [[0, 4096]];
        $end = 4096;
        for ($i = 0; $i < 8; $i++) {
            $s = unpack('Nstate/x36/Nat/Nstripes', substr($bytes, 208 + 48 * $i, 48));
            $n = intdiv($key * $s['stripes'] + 511, 512) * 512;
            $end = max($end, $s['at'] * 512 + $n);
            if ($s['state'] === 0x00AC71F3) {
                $used[] = [$s['at'] * 512, $n];
            }
        }
        $end = intdiv($end + 4095, 4096) * 4096;
        $uuid = rtrim(substr($bytes, 168, 40), "\0");
        return $key < 16 || $key > 128 || $end > HIPPO_HEAD_MAX || !hippoUuid($uuid) ? null
            : (strlen($bytes) < $end ? ['need' => $end] : ['uuid' => $uuid, 'bytes' => $end, 'used' => $used]);
    }
    if ($version !== 2 || strlen($bytes) < 16384) {
        return null;
    }
    $size = unpack('J', substr($bytes, 8, 8))[1];
    if ($size < 16384 || $size > 4 * HIPPO_MIB) {
        return null;
    }
    if (strlen($bytes) < 2 * $size) {
        return ['need' => 2 * $size];
    }
    $whole = function (int $at, string $magic) use ($bytes, $size): ?string {
        $h = substr($bytes, $at, $size);
        $alg = rtrim(substr($h, 72, 32), "\0");
        return substr($h, 0, 6) === $magic && in_array($alg, ['sha256', 'sha512', 'sha1'], true) && str_starts_with(substr($h, 448, 64), hash($alg, substr_replace($h, str_repeat("\0", 64), 448, 64), true))
            ? rtrim(substr($h, 168, 40), "\0") : null;
    };
    $uuid = $whole(0, "LUKS\xba\xbe");
    $json = json_decode(rtrim(substr($bytes, 4096, $size - 4096), "\0"), true);
    $slots = (int) ($json['config']['keyslots_size'] ?? 0);
    $end = 2 * $size + $slots;
    if ($uuid === null || !hippoUuid($uuid) || $whole($size, "SKUL\xba\xbe") !== $uuid || $slots < 4096 || $end > HIPPO_HEAD_MAX) {
        return null;
    }
    $used = [[0, 2 * $size]];
    foreach ((array) ($json['keyslots'] ?? []) as $k) {
        $at = (int) ($k['area']['offset'] ?? 0);
        $n = (int) ($k['area']['size'] ?? 0);
        if ($at < 2 * $size || $n < 1 || $at + $n > $end) {
            return null;
        }
        $used[] = [$at, $n];
    }
    return strlen($bytes) < $end ? ['need' => $end] : ['uuid' => $uuid, 'bytes' => $end, 'used' => $used];
}

function hippoUuid(string $s): bool
{
    return (bool) preg_match('/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/Di', $s);
}

/** The header with nothing in the areas nobody uses: a deleted password's rest is not kept, and it packs small */
function hippoHeadLean(string $bytes, array $head): string
{
    $out = str_repeat("\0", $head['bytes']);
    foreach ($head['used'] as [$at, $n]) {
        $out = substr_replace($out, substr($bytes, $at, $n), $at, $n);
    }
    return $out;
}

/**
 * What to do with a disk's header: store — it is whole, and the same disk's (or the first one, or the user made the disk anew: the server has opened it with this one, $open: the uuid of the header
 * it is open with, RAM) · torn — it is broken, or another's, while the disk is open or a good one is kept: that one stays · none — the disk has none
 */
function hippoHeadIs(?array $kept, ?array $head, ?string $open): string
{
    $same = $kept !== null && $head !== null && $kept['uuid'] === $head['uuid'];
    return match (true) {
        $head === null => $kept !== null || $open !== null ? 'torn' : 'none',
        $same, $kept === null && ($open === null || $open === $head['uuid']) => 'store',
        default => $open !== null && $open === $head['uuid'] ? 'store' : 'torn',
    };
}

// ===================================================================== kept where

function hippoFilePath(): string
{
    return $GLOBALS['hippoFile'] ?? DATA_DIR . '/' . HIPPO_FILE;
}

/** The copy on the flash: tables, marks, places. Never a header — the flash travels further than one thinks (Unraid Connect's cloud) */
function hippoFlashFile(): string
{
    return $GLOBALS['hippoFlashFile'] ?? LETGO_FLASH . '/' . HIPPO_FILE;
}

function hippoHeadsDir(): string
{
    return $GLOBALS['hippoHeadsDir'] ?? DATA_DIR . '/' . HIPPO_HEADS;
}

/** A disk's header, by its serial */
function hippoHeadFile(string $id): string
{
    return hippoHeadsDir() . '/' . preg_replace('/[^\w.-]/', '_', $id) . '.img.gz';
}

/** The disk file in exactly its shape; the data folder's, else — it is gone or broken — the one on the flash */
function hippoFile(): array
{
    $f = readJson(hippoFilePath());
    $flash = !is_array($f['disks'] ?? null) ? readJson(hippoFlashFile()) : null;
    $f = is_array($f) ? $f : [];
    if (is_array($flash['disks'] ?? null)) {
        $f = ['disks' => $flash['disks']] + $f + ['at' => max([0, ...array_map(fn ($e): int => (int) ($e['table']['t'] ?? 0), array_filter($flash['disks'], 'is_array'))]) ?: null];
    }
    $disks = array_filter(is_array($f['disks'] ?? null) ? $f['disks'] : [], fn ($e, $id): bool => is_array($e) && is_string($e['name'] ?? null) && (string) $id !== ''
        && (!isset($e['table']) || (is_array($e['table']) && is_array($e['table']['parts'] ?? null) && is_string($e['table']['key'] ?? null))), ARRAY_FILTER_USE_BOTH);
    return ['v' => 1, 'at' => is_int($f['at'] ?? null) ? $f['at'] : null, 'last' => is_array($f['last'] ?? null) ? $f['last'] : null, 'wake' => !empty($f['wake']), 'heads' => !empty($f['heads']), 'disks' => $disks] + $f;
}

/** Written to the data folder, and to the flash what belongs there — only when that changed, and not after every disk of an examination ($flash): a flash drive bears few writes */
function hippoFileKeep(array $file, bool $flash = true): void
{
    ksort($file['disks'], SORT_STRING);         // in whatever order they were read: the same file
    writeAtomic(hippoFilePath(), jsonEncode(['v' => 1, 'disks' => $file['disks'] ?: new stdClass()] + $file), 0600);
    if (!$flash) {
        return;
    }
    $slim = array_map(fn (array $e): array => ['table' => is_array($e['table'] ?? null) ? array_diff_key($e['table'], ['last' => 1]) : null] + array_diff_key($e, ['seen' => 1, 'new' => 1, 'gone' => 1, 'head' => 1, 'torn' => 1]), $file['disks']);
    $json = jsonEncode(['v' => 1, 'disks' => $slim ?: new stdClass()]);
    if ($slim && is_dir(dirname(hippoFlashFile())) && @file_get_contents(hippoFlashFile()) !== $json) {
        try {
            writeAtomic(hippoFlashFile(), $json, 0600, 0, 0);
        } catch (RuntimeException $e) {
            logLine('Dr. Hippocrash: the disk file could not be written to the flash - ' . $e->getMessage());
        }
    }
}

/** A header stored: packed, 0600, whole or not at all */
function hippoHeadKeep(string $id, string $lean): void
{
    $dir = hippoHeadsDir();
    if (!is_dir($dir) && !@mkdir($dir, 0700, true)) {
        throw new RuntimeException("cannot make $dir");
    }
    writeAtomic(hippoHeadFile($id), (string) gzencode($lean, 9), 0600, 0, 0);
}

/** The headers of disks that are not among $keep (serials) go; without any left the folder too */
function hippoHeadsClear(array $keep = []): int
{
    $stay = array_map(fn (string $id): string => basename(hippoHeadFile($id)), array_map('strval', $keep));
    $n = 0;
    foreach (@scandir(hippoHeadsDir()) ?: [] as $f) {
        if (str_contains($f, '.img.gz') && !in_array($f, $stay, true)) {
            $n += @unlink(hippoHeadsDir() . "/$f") ? 1 : 0;
        }
    }
    @rmdir(hippoHeadsDir());
    return $n;
}

// ===================================================================== the sheet

/**
 * The way back for one disk, as blocks of commands for the user's own hands: [[what, commands], …] — save: both ends as they are now · table: the good table laid out, checked · write: back onto the disk
 * (hippoSheetOnto()) · look: is it the one on this sheet. Every block names its disk itself: one left out must never leave the next with the disk before it. [] when the disk can't be named for sure or its copy isn't whole. The raw bytes, not `sfdisk <table`: that one asks and may wipe a file system's mark,
 * refuses a disk in use, and writes an MBR of Unraid's other than it was. Only by its serial (/dev/disk/by-id), and only onto a disk of exactly this size.
 */
function hippoSheet(array $e): array
{
    $t = $e['table'] ?? null;
    $size = (int) ($e['size'] ?? 0);
    $sector = (int) ($e['sector'] ?? 512);
    $name = (string) ($e['name'] ?? '');
    $raw = is_array($t) ? hippoTableRaw($t, $size) : null;
    if ($raw === null || !hippoSafe((string) ($e['byid'] ?? '')) || !preg_match('/^[\w.-]{1,40}$/D', $name) || $size % $sector || $t['keep'] % $sector) {
        return [];
    }
    $blob = (string) base64_decode((string) $t['raw']);
    $keep = intdiv($t['keep'], $sector);
    $disk = "/dev/disk/by-id/{$e['byid']}";
    $sum = "echo '" . md5((string) gzdecode($blob)) . "  /tmp/$name' | md5sum -c";
    $lines = [
        ['save', ["DISK=$disk", 'cd /boot', "dd if=\$DISK of=$name-start.img bs=1M count=1 conv=excl",
                  "dd if=\$DISK of=$name-end.img bs=$sector skip=" . intdiv($size - HIPPO_MIB, $sector) . ' conv=excl', 'unset DISK']],
        ['table', ["base64 -d > /tmp/$name.gz <<'EOF'", ...str_split(base64_encode($blob), 76), 'EOF', "gunzip -f /tmp/$name.gz && $sum || echo STOP"]],
        ['write', [hippoSheetOnto('DISK', $disk, $size, [$sum, "dd if=/tmp/$name of=\$DISK bs=$sector count=$keep conv=fsync",
                   ...($t['tail'] === null ? [] : ["dd if=/tmp/$name of=\$DISK bs=$sector skip=$keep seek=" . intdiv($t['tail'], $sector) . ' conv=fsync'])])]],
        ['look', ["DISK=$disk", 'sfdisk -d $DISK', 'unset DISK']],
    ];
    return array_map(fn (array $b): array => [$b[0], implode("\n", $b[1])], $lines);
}

/**
 * A block that writes: ONE command, each step only when the one before it went well — the disk named here, of exactly this size, then $do. OK, or STOP; refused before the first step of $do that writes:
 * nothing was written. Every block forgets its disk at its end: whatever goes wrong with a first line typed by hand, the one of the disk before is never still set
 */
function hippoSheetOnto(string $var, string $dev, int $size, array $do): string
{
    return implode(" &&\n", ["$var=$dev", "[ \"\$(blockdev --getsize64 \$$var)\" = $size ]", ...$do, "echo OK || echo STOP; unset $var"]);
}

/**
 * The way back for a file system's mark — for a disk whose table is there and that Unraid still can't mount: what `wipefs` (or a tool like it) deletes, nothing else. On an array disk through the
 * array's own device while the array runs, or parity wouldn't know of it. [] without a mark, or when nobody knows how big the partition is
 */
function hippoSheetMarks(array $e): array
{
    $part = hippoSheetPart($e);
    $marks = array_values(array_filter((array) ($e['marks'] ?? []), fn ($m): bool => is_array($m) && is_int($m[0] ?? null) && is_string($m[1] ?? null) && preg_match('/^(?:[0-9a-f]{2}){1,64}$/D', $m[1])));
    $size = (int) ($e['psize'] ?? 0);
    if ($part === null || !$marks || $size <= 0) {
        return [];
    }
    $name = (string) $e['name'];
    $last = $size - HIPPO_MIB;
    $far = max(array_column($marks, 0)) >= HIPPO_MIB;           // ZFS: at the end as well
    if ($far && ($last < HIPPO_MIB || $last % 512)) {
        return [];
    }
    return [['save', implode("\n", ["PART=$part", 'cd /boot', "dd if=\$PART of=$name-part.img bs=1M count=1 conv=excl",
                ...($far ? ["dd if=\$PART of=$name-part-end.img bs=512 skip=" . intdiv($last, 512) . ' conv=excl'] : []), 'unset PART'])],
            ['mark', hippoSheetOnto('PART', $part, $size, array_map(fn (array $m): string => "printf '" . preg_replace('/../', '\\x$0', $m[1]) . "' | dd of=\$PART bs=1 seek={$m[0]} conv=fsync", $marks))]];
}

/**
 * The way back for the header of an encrypted disk, from the file in the data folder (or the one downloaded). [] when none is kept. Fetched first, while the array runs: with the array
 * stopped the data folder's pool isn't there. cryptsetup asks and wants a typed YES: left as it is
 */
function hippoSheetHead(array $e): array
{
    $part = hippoSheetPart($e);
    $size = (int) ($e['psize'] ?? 0);
    if ($part === null || !is_array($e['head'] ?? null) || $size <= 0) {
        return [];
    }
    $name = (string) $e['name'];
    $file = hippoHeadFile((string) $e['id']);
    $dir = dirname($file);
    return [['fetch', implode("\n", ['HEADER=' . (preg_match('#^[\w./-]+$#D', $dir) ? $dir : escapeshellarg($dir)), 'gunzip -c "$HEADER/' . basename($file) . "\" > /tmp/$name-header && echo OK || echo STOP"])],
            ['save', implode("\n", ["PART=$part", 'cd /boot', "dd if=\$PART of=$name-header.img bs=1M count=" . intdiv((int) $e['head']['bytes'] + HIPPO_MIB - 1, HIPPO_MIB) . ' conv=excl', 'unset PART'])],
            ['head', hippoSheetOnto('PART', $part, $size, ["cryptsetup luksHeaderRestore \$PART --header-backup-file /tmp/$name-header"])]];
}

/**
 * The partition a disk's data lies in, as the sheet names it: an array disk's through md, so that parity learns of it (tried on Unraid 7.4.1 with the array running: XFS, ZFS, a LUKS header; parity
 * right afterwards), a pool disk's by its serial
 */
function hippoSheetPart(array $e): ?string
{
    $name = (string) ($e['name'] ?? '');
    return match (true) {
        !preg_match('/^[\w.-]{1,40}$/D', $name) => null,
        ($e['place'] ?? '') === 'data' => preg_match('/^md\d{1,2}(?:p1)?$/D', (string) ($e['md'] ?? '')) ? "/dev/{$e['md']}" : null,
        ($e['place'] ?? '') === 'pool' && hippoSafe((string) ($e['byid'] ?? '')) => "/dev/disk/by-id/{$e['byid']}-part" . max(1, (int) ($e['part'] ?? 1)),
        default => null,
    };
}

/** A name of /dev/disk/by-id that can stand in a command as it is */
function hippoSafe(string $byid): bool
{
    return (bool) preg_match('/^(?:ata|nvme|scsi|usb|virtio|mmc)-[A-Za-z0-9][\w.:+=-]{2,120}$/D', $byid) && !preg_match('/-part\d+$/D', $byid);
}
