<?php
declare(strict_types=1);

/*
 * Dr. Hippocrash's disk file: what is needed to find a disk's data again after a small accident — which disk belongs on which place, its
 * partition table, the mark its file system is known by, and (only when the user wants it) the header of an encrypted disk. Read in an
 * examination (hippocrash-exam.php), never by himself. Nothing in here writes to a disk: the way back stands on a sheet for the user's own hands (hippoSheet()); a table's blocks he runs himself
 * too, word for word the same, on his operating table (hippocrash-op.php). Every line of it tried word for word (docs/DEVELOPMENT.md, «The lab»).
 *
 * Kept in the data folder (LETGO_DATA: gone with him), hippocrash-file.json:
 *   {v, sheet_known: when «I know, thanks» was said to the word on an old sheet (hippoOldSheet(); true: said in 2.1.3, which kept no time), at: the last examination, last: {at, how, slept, skipped, why}, wake, heads: the switch, disks: serial => {name, place: parity|data|pool, pool, id, byid, size, sector, fs, uuid, luks,
 *    ran: he has seen it mounted here (since 2.1.2), blind: never, so neither its table nor its mark was taken (then only there),
 *    seen, flash: read back from the flash and not examined since, md: an array disk's device through which parity sees a write, mates: how many disks its pool had, boots: Unraid started from this disk too (only then there), part: the number of the
 *    partition its data lies in (0: nobody knows which), psize: how long that is, proof: {own, fits} — hippoProof() at the last examination: would he operate —, lag: the start of the server whose kernel didn't know the good table on
 *    the disk, refused: the key of another table that leads to the same files and that Unraid doesn't take, marks: [[offset, hex], …], its own file system's alone, besides: [[uuid, type, t], …] — what else stood there when all was well
 *    (hippoBesides(); since 2.1.2, an older entry's is made out of its marks when it is read, hippoOwn()),
 *    table: a table (hippoTableKeep()) | null, new: another one found since, and it leads to files | null, gone: {t, boot, at: where the partition began, other: another one stands there} — no table on the disk that leads to any —, was: the
 *    ones before; `new` and `was` each `with` what belonged to it (hippoWith()), `new` also leads: same | else (hippoLeads()), lost: partitions of the record it hasn't (hippoLost()), run: the start of the array it was first seen in (hippoRun()), shut: it can't be mounted with that one, third: it could, and by now yet another one stands there that it can't be mounted with, mark: {t, boot, uuid, marks, …} — the table is the good one and the file system's mark isn't — | null,
 *    head: {t, uuid, bytes, v, core, slots, sum} | null, torn: {t, boot, other, half} — the header on the disk is broken, or whole but another's, or one of its two copies is whole —, whole: when it was last seen whole, before: {t, boot, sure}
 *    — the header before this one is still there —, over: the kept header isn't this disk's any more and only waits for the place aside, which is taken (hippoHeadOver())}}
 * … and hippocrash-heads/<serial>.img.gz (0600), one header a disk, and <serial>.before.img.gz, the one before it for a while; never on the flash. Tables, marks and places lie on the flash as well (hippoFlashFile(), written only when they
 * changed): one of the two is there when the other's disk dies.
 *
 * ONE RULE: what is good in here is replaced only by something that is whole AND surely belongs there — the same disk's, the same file system's, or on the user's word («That was me»). In doubt the
 * old one stays, the new one is kept beside it (`gone`, `new`, `mark`), and the page says so. What a new table is he sees for himself (hippoProof()): one that leads to the same files is taken over without a word, once the server works
 * with it · one that leads nowhere is an accident, whoever did it: nobody is asked, and it never holds, however long it stands there · one that leads to other files holds on the user's word, or when nobody said anything for HIPPO_SPLIT
 * days, the one before it kept in `was` — but never one the disk can't be mounted with. `gone` ends by itself when the server was started since and the kernel knows the partition again.
 */

const HIPPO_FILE   = 'hippocrash-file.json';
const HIPPO_HEADS  = 'hippocrash-heads';
/** What `wipefs` calls the file systems a disk of Unraid's has, and the bytes each is known by: for an entry from before 2.1.2, which has the marks of all of them in one list and not whose each is */
const HIPPO_TYPES  = ['xfs' => 'xfs', 'btrfs' => 'btrfs', 'zfs' => 'zfs_member', 'luks' => 'crypto_LUKS'];
const HIPPO_MAGIC  = ['58465342' => 'xfs', '5f42485266535f4d' => 'btrfs', '4c554b53babe' => 'crypto_LUKS', '534b554cbabe' => 'crypto_LUKS', '0cb1ba0000000000' => 'zfs_member', '0000000000bab10c' => 'zfs_member',
                      '0101000000000000' . '0000000100000024' => 'zfs_member'];
/**
 * The versions whose sheet has to be replaced. 2.1.0 and 2.1.1: its blocks took two file systems at once for «nothing there» and wrote. Up to 2.1.3: after a partition was moved they wrote the table from before,
 * for the file system's first bytes at the old place still looked right (hippoSecond()).
 */
const HIPPO_OLD_SHEET = ['2.1.0', '2.1.1', '2.1.2', '2.1.3'];
const HIPPO_GAP    = 32768;                // bytes before the first partition kept with the table: a foreign table's rest in there goes with the way back (Unraid's partitions begin at 32 KiB or later)
const HIPPO_WAS    = 5;                    // tables kept besides the one that holds: harmless changes, one after another, must not push the good one out
/** What of an entry doesn't go to the flash: all about headers, what moves with every examination, what is in doubt */
const HIPPO_NOT_FLASH = ['seen', 'flash', 'new', 'gone', 'mark', 'head', 'torn', 'whole', 'before', 'over', 'proof', 'lag'];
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

/** One of a GPT's two headers with its list, both checksums right, or null. $bytes begin at $from on the disk, the header at $at. at, end: where its list begins and ends · head: the sum of its sector, as a block of the sheet makes it (hippoSheetSum()) */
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
    return ['parts' => $parts, 'head' => hippoSheetSum($h), 'other' => $x['other'], 'at' => $list, 'end' => $list + intdiv(strlen($entries) + $sector - 1, $sector) * $sector, 'key' => md5('gpt' . $x['id'] . rtrim($entries, "\0"))];
}

/** A table as it is kept: the raw bytes of both ends (packed), and in words as `sfdisk -d` says it. t: first seen · last: last seen · over (MBR): the `head` (hippoGpt()) of the GPT whose second copy stands at the disk's end all the same, '' none: from before */
function hippoTableKeep(array $table, string $start, string $end, int $size, string $text, int $now): array
{
    $raw = substr($start, 0, $table['keep']) . ($table['tail'] === null ? '' : substr($end, $table['tail'] - $size));
    $last = array_values(array_filter([hippoGpt($end, $size - strlen($end), $size - 512, 512), hippoGpt($end, $size - strlen($end), $size - 4096, 4096)]))[0]['head'] ?? '';
    return ['t' => $now, 'last' => $now, 'label' => $table['label'], 'key' => $table['key'], 'keep' => $table['keep'], 'tail' => $table['tail'], 'parts' => $table['parts'],
            'raw' => base64_encode((string) gzencode($raw, 9)), 'text' => $text] + ($table['label'] === 'mbr' ? ['over' => $last] : []);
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
 *   gone     no valid table on the disk, or one that leads nowhere ($r['leads']: hippoProof()): after the next start nothing is found
 *   meant    another one, and provably meant so: the server works with another file system on it (hippoWorksWith()), or at another place, or the partition began where it did and grew, or it leads to the same files and the server works with it
 *   changed  another one, and it leads to other files: nobody knows who did it · or to the same ones, and it isn't proved yet that Unraid takes it
 * Meant, too, only as long as every other partition of the record is still there ($lost, hippoLost()): one that is gone nobody takes over without a word. And `changed` as long as nobody has asked yet where it leads.
 * On the way back from `gone` nothing is meant: a disk that has the good table again is `same`, and whether the kernel knows that yet is another question (`lag`)
 */
function hippoTableIs(?array $e, ?array $t, array $r): string
{
    $old = $e['table'] ?? null;
    $used = $r['used'] ?? null;
    $works = $t !== null && ($used === null || in_array($used, array_column($t['parts'], 1), true));          // … with the partition of this table, as far as anybody can say
    if ($t === null || $old === null && !$works) {
        return $old !== null || $used !== null ? 'gone' : 'none';
    }
    if ($old === null || $old['key'] === $t['key']) {
        return $old === null ? 'first' : 'same';
    }
    $works = $works && (!isset($r['kernel']) || hippoKernelHas($r['kernel'], $t));
    $uuid = (string) ($e['uuid'] ?? '');
    $size = fn (array $parts): int => (int) (array_column($parts, 2, 1)[$used ?? -1] ?? 0);
    $leads = $r['leads'] ?? ($works || $r['place'] === 'parity' ? 'else' : 'nowhere');                 // (a parity disk's table leads to no file)
    $seen = ($e['new']['key'] ?? null) === $t['key'] ? $e['new'] : [];
    return match (true) {
        $leads !== 'nowhere' && $r['place'] !== 'parity' && hippoLost($e, $t) !== [] => 'changed',
        $works && [$e['place'] ?? '', $e['pool'] ?? null] !== [$r['place'], $r['pool']] && !empty($r['mounted']) && ($r['place'] !== 'pool' || hippoWorksWith($r, null)) => 'meant',
        $works && $uuid !== '' && $uuid !== ($r['uuid'] ?? '') && hippoWorksWith($r, $seen['boot'] ?? null) => 'meant',
        $leads === 'nowhere' => 'gone',
        $works && !empty($r['mounted']) && $uuid !== '' && $uuid === ($r['uuid'] ?? '') && $size($old['parts']) > 0 && $size($t['parts']) > $size($old['parts']) => 'meant',
        // Unraid tells an array's disk itself where its data begins: that it is mounted says nothing of a table that came while it ran. A start of the array with it does
        $leads === 'same' && $works && !empty($r['mounted']) && ($r['place'] === 'pool' || ($seen['run'] ?? '') !== '' && $seen['run'] !== ($r['run'] ?? '')) => 'meant',
        default => 'changed',
    };
}

/**
 * Is the file system just read on a disk surely the one the server works with? A pool's or an encrypted disk's: it is the one Unraid or the kernel names ($r['named']) — «mounted» alone only says
 * that the POOL is, perhaps without this disk. For an array disk Unraid names none: then it is one the server was started with ($since: the start it was first seen in)
 */
function hippoWorksWith(array $r, ?string $since): bool
{
    $named = (string) ($r['named'] ?? '');
    return !empty($r['mounted']) && ($r['uuid'] ?? '') !== '' && ($named !== '' ? $named === $r['uuid'] : $r['place'] === 'data' && ($since ?? '') !== '' && $since !== ($r['boot'] ?? ''));
}

/** The partitions of the record's table that today's ($t) hasn't any more, its data's own left out: that one he looks for by what stands in it. [[number, first byte, bytes], …] */
function hippoLost(array $e, array $t): array
{
    $there = array_map(fn (array $p): array => [$p[1], $p[2]], $t['parts']);
    return array_values(array_filter((array) ($e['table']['parts'] ?? []), fn (array $p): bool => $p[0] !== (int) ($e['part'] ?? 1) && !in_array([$p[1], $p[2]], $there, true)));
}

/** … those of the table that waits to be taken over (`alike`), as long as the user hasn't said that it was them */
function hippoLacks(?array $e): array
{
    return is_array($e['new'] ?? null) && hippoLeads($e) === 'same' ? array_values((array) ($e['new']['lost'] ?? [])) : [];
}

/** What belongs to a table, out of an entry or of what was read */
function hippoWith(array $x): array
{
    $x = hippoOwn($x);
    return ['uuid' => (string) ($x['uuid'] ?? ''), 'marks' => (array) ($x['marks'] ?? []), 'besides' => $x['besides'], 'fs' => (string) ($x['fs'] ?? ''), 'luks' => !empty($x['luks']), 'part' => (int) ($x['part'] ?? 1), 'psize' => (int) ($x['psize'] ?? 0)];
}

/**
 * An entry, or a part of one, with its own file system's marks and what stood beside them apart. Before 2.1.2 all the marks were in one list and nobody wrote down whose each is: the bytes tell which ones aren't its own,
 * but not their uuid (a ZFS label's say only that it is one). Such a one is [null, type, 0]: no block goes on beside it until the disk is examined once more while it runs. The same for an entry with `besides` and all the
 * same its own and somebody else's in one list: the office was back on 2.1.1 for a while, which writes them so and leaves `besides` as it was
 */
function hippoOwn(array $x): array
{
    $own = HIPPO_TYPES[!empty($x['luks']) ? 'luks' : (string) ($x['fs'] ?? '')] ?? null;
    $type = fn ($m): string => HIPPO_MAGIC[is_array($m) && is_string($m[1] ?? null) ? $m[1] : ''] ?? '';
    $types = array_map($type, (array) ($x['marks'] ?? []));
    // ZFS writes its own in more than one way: there only what is surely somebody else's is
    $mine = $own === 'zfs_member' ? [$own, ''] : [$own];
    if (is_array($x['besides'] ?? null) && (!in_array($own, $types, true) || !array_diff($types, $mine))) {
        return ['besides' => array_values(array_filter($x['besides'], fn ($b): bool => is_array($b) && (!isset($b[0]) || is_string($b[0])) && is_string($b[1] ?? null) && is_int($b[2] ?? null)))] + $x;
    }
    $other = array_filter((array) ($x['marks'] ?? []), fn ($m): bool => $own !== null && !in_array($type($m), $mine, true));
    return ['marks' => array_values(array_diff_key((array) ($x['marks'] ?? []), $other)), 'besides' => array_map(fn (string $t): array => [null, $t, 0], array_values(array_unique(array_map($type, $other))))] + $x;
}

/**
 * What stands beside the disk's own file system by what was just read ($read) on a disk that runs: each [uuid — '' when it goes by none, null: not known (hippoOwn()) —, type as `wipefs` calls it, t: since when he has seen it, 0: from the
 * beginning]. Something is new only against an entry that knew all of them, and of the same file system
 */
function hippoBesides(?array $e, array $read, int $now): array
{
    $was = $e === null ? [] : hippoOwn($e)['besides'];
    $new = $e !== null && !in_array(null, array_column($was, 0), true) && ($e['uuid'] ?? '') !== '' && $e['uuid'] === $read['uuid'] ? $now : 0;
    $since = fn (array $b): int => array_values(array_filter($was, fn (array $w): bool => [$w[0], $w[1]] === [$b[0], $b[1]]))[0][2] ?? $new;
    return array_map(fn (array $b): array => [$b[0], $b[1], $since($b)], $read['besides']);
}

/**
 * A disk's entry brought up to date with what was read. $r: name, place, pool, mates, id, byid, size, sector, fs, luks, md, part, psize; uuid, marks (hippoMarks(), null: not answered), named: the
 * uuid the server itself knows for it; table: hippoTable()|null, start, end: the raw bytes, text: sfdisk's words; used: where the partition begins the server works with, null: with none; mounted;
 * boot: this start of the server, run: of the array; leads: where another table leads, proof: what goes into the entry (both hippoProof()'s), kernel: hippoKernel()'s partitions, shut: Unraid says it can't be mounted, and not for a key.
 * From a disk nobody has seen mounted here nothing is taken for the good one
 */
function hippoFileTake(?array $e, array $r, int $now): array
{
    $r += ['besides' => [], 'leads' => null];
    $e = $e === null ? null : hippoOwn($e);
    $t = $r['table'] === null ? null : hippoTableKeep($r['table'], $r['start'], $r['end'], $r['size'], $r['text'], $now);
    $is = hippoTableIs($e, $t, $r);
    $old = $e['table'] ?? null;
    $was = array_values(array_filter((array) ($e['was'] ?? []), 'is_array'));
    $new = $e['new'] ?? null;
    $gone = null;
    $mark = $e['mark'] ?? null;
    $with = hippoWith($e ?? ['part' => $r['part'] ?? 1]);                // what belongs to the table that holds
    // never seen at work: it can't be mounted, and there is no good table to compare with. Whatever stands on it may be just what is wrong with it: neither its table nor its mark is taken for the good one. (A copy of its header is
    // kept all the same where the switch is on, hippoHeadTake(): a whole one harms nobody and may be the only one)
    $blind = $old === null && empty($r['mounted']) && $r['place'] !== 'parity';
    $is = $blind && $is === 'first' ? 'none' : $is;
    $sure = !in_array($is, ['gone', 'changed'], true);          // what the disk says of itself is taken over only from one whose table holds
    $refused = null;
    if (in_array($is, ['first', 'meant'], true)) {
        [$old, $was, $new, $mark] = [$t, hippoWas($old === null ? null : ['with' => $with] + $old, $was, $t), null, null];
        $with = $is === 'meant' && $r['leads'] === 'same' && ($r['marks'] ?? null) === null ? ['part' => (int) ($r['part'] ?? 1), 'psize' => (int) ($r['psize'] ?? 0)] + $with : hippoWith($r);
    } elseif ($is === 'same') {
        // the same table: its bytes anew, but never a whole copy for one whose second half is broken
        $old = ($t['tail'] !== null || $old['tail'] === null ? $t : $old);
        $old = ['t' => (int) ($e['table']['t'] ?? $now), 'last' => $now] + $old;
        $new = null;
        [$with, $mark] = hippoMarkTake($e, $r, $now);
    } elseif ($is === 'changed') {
        $seen = is_array($new) && ($new['key'] ?? '') === $t['key'];
        if (!$seen && is_array($new) && (empty($new['shut']) || !empty($new['third'])) && !empty($r['mounted'])) {
            $was = hippoWas(array_diff_key($new, ['boot' => 1, 'run' => 1, 'leads' => 1, 'lost' => 1, 'shut' => 1, 'third' => 1]), $was, $t);             // the server worked with that one: nobody said anything of it yet, so it stays kept
        }
        $new = is_array($new) && !$seen && empty($r['mounted']) ? (empty($new['shut']) ? ['shut' => true, 'third' => true] : []) + $new          // … and a third one the disk can't be mounted with takes nobody's place
            : ['t' => $seen ? (int) $new['t'] : $now, 'boot' => $seen ? (string) ($new['boot'] ?? '') : (string) ($r['boot'] ?? ''), 'run' => $seen ? (string) ($new['run'] ?? '') : (string) ($r['run'] ?? ''), 'leads' => $r['leads'] ?? 'else', 'lost' => hippoLost((array) $e, $t),
               'with' => hippoWith($r)] + (empty($r['mounted']) ? ['shut' => true] : []) + $t;
        // it leads to the same files, and Unraid doesn't take it: then the good one is worth bringing back. (Never said of one the kernel doesn't know yet: that one Unraid hasn't tried)
        $refused = $r['leads'] === 'same' && !empty($r['shut']) && hippoKernelHas((array) ($r['kernel'] ?? []), $t) ? $t['key'] : null;
        if ($new['key'] === $t['key'] && $r['leads'] !== 'same' && empty($new['shut']) && $new['t'] <= $now - HIPPO_SPLIT * 86400) {     // nobody said otherwise for so long
            ['table' => $old, 'was' => $was, 'new' => $new, 'mark' => $mark] = $mine = hippoFileMine(['new' => $new] + $e);
            $with = hippoWith($mine);
        }
    } else {
        $gone = $is === 'gone' ? ['t' => (int) ($e['gone']['t'] ?? $e['new']['t'] ?? $now), 'boot' => (string) ($r['boot'] ?? ''), 'at' => $r['used'] ?? $e['gone']['at'] ?? null] + ($t !== null ? ['other' => true] : []) : null;
        $new = $is === 'gone' ? null : $new;
        if ($old === null && !$blind) {
            // no good table to go by: whatever is known, and nothing known given up for nothing
            $with = hippoElsewhere($with, $r) ? $with : array_filter(hippoWith($r)) + $with;
        }
    }
    if (!empty($r['mounted']) && $with['uuid'] !== '' && $with['uuid'] === ($r['uuid'] ?? null)) {
        $with['besides'] = hippoBesides($e, $r, $now);
    }
    $keep = array_intersect_key($r, array_flip(['name', 'place', 'pool', 'mates', 'id', 'byid', 'size', 'sector'])) + ['md' => $r['md'] ?? (($e['name'] ?? null) === $r['name'] ? $e['md'] ?? null : null)];
    if (empty($r['mounted'])) {
        $keep['mates'] = max((int) ($e['mates'] ?? 1), (int) ($r['mates'] ?? 1));           // a mirror's half that stands there alone is still one
    }
    if (!empty($r['boots']) || (empty($r['mounted']) && !empty($e['boots']))) {
        $keep['boots'] = true;              // … and a disk Unraid started from still has those partitions
    }
    if (!$sure && ($e['byid'] ?? '') !== '') {
        $keep = array_intersect_key($e, array_flip(['byid', 'size', 'sector'])) + $keep;             // the sheet writes only onto a disk just as it was when all was well
    }
    // he has seen it mounted here, or never has
    $ran = !empty($e['ran']) || !empty($r['mounted']);
    $keep += $ran ? ['ran' => true] : ($blind && ($e === null || !empty($e['blind']) || $t !== null) ? ['blind' => true] : []);
    $keep += (is_array($r['proof'] ?? null) ? ['proof' => $r['proof']] : []) + ($refused !== null ? ['refused' => $refused] : [])
        + ($t !== null && $t['key'] === ($old['key'] ?? null) && isset($r['kernel']) && !hippoKernelHas($r['kernel'], $t) ? ['lag' => (string) $r['boot']] : []);
    return $keep + $with + ['seen' => $now, 'table' => $old, 'new' => $new, 'gone' => $gone, 'was' => $was, 'mark' => $mark] + array_diff_key($e ?? [], ['flash' => 1, 'boots' => 1, 'blind' => 1, 'proof' => 1, 'refused' => 1, 'lag' => 1]);
}

/**
 * Was a disk that isn't mounted read in another partition than its data lies in by the record ($mine: hippoWith())? The kernel may still have a foreign table's, or it is at another place in Unraid by
 * now. That says nothing of the record's: its partition, marks and uuid belong together, and only one the server works with puts others in their place
 */
function hippoElsewhere(array $mine, array $r): bool
{
    return empty($r['mounted']) && $mine['part'] > 0 && $mine['part'] !== (int) ($r['part'] ?? 1);
}

/**
 * The file system's mark on a disk whose table is the good one, and what of it is taken over: [what belongs to the table, `mark`]. The mark read now replaces the one in the file when it is the same
 * file system's with as many places as before (ZFS moves them as it writes), or another one's the server works with; from a disk that can't be mounted none does; else the good one stays and the other is kept beside it. Not answered: nothing is said about it
 */
function hippoMarkTake(array $e, array $r, int $now): array
{
    $mine = hippoWith($e);
    $read = hippoWith($r);
    $place = ['part' => $mine['part'], 'psize' => $mine['psize']];
    if ($read['psize'] <= 0 && $mine['psize'] > 0) {
        $read = $place + $read;        // just written back: the kernel hasn't read the table yet
    }
    if (empty($r['mounted'])) {
        $read = ['fs' => $mine['fs'] !== '' ? $mine['fs'] : $read['fs'], 'luks' => $mine['luks'] || $read['luks']] + $read;        // it can't be mounted: Unraid may say «auto» by now
    }
    $places = fn (array $marks): array => array_column($marks, 0);
    $far = $mine['part'] > 0 && $read['part'] !== $mine['part'];
    if (($r['marks'] ?? null) === null || hippoElsewhere($mine, $r)) {
        return [['uuid' => $mine['uuid'], 'marks' => $mine['marks'], 'besides' => $mine['besides']] + ($far ? $place : []) + $read, $e['mark'] ?? null];
    }
    if ($mine['uuid'] === $read['uuid'] && count($read['marks']) >= count($mine['marks'])) {
        return [(empty($r['mounted']) && $mine['marks'] ? ['marks' => $mine['marks'], 'besides' => $mine['besides']] : []) + $read, null];        // it can't be mounted: what else stands there may be why
    }
    if (!empty($r['mounted']) && $read['marks'] && $mine['fs'] === $read['fs'] && in_array($mine['uuid'], array_filter(array_column($read['besides'], 0)), true)) {
        return [$read, null];           // before 2.1.2 the first uuid `wipefs` named was taken for its own, and that may have been an old one's
    }
    $seen = $e['mark'] ?? null;
    $other = is_array($seen) && ($seen['uuid'] ?? '') === $read['uuid'] && $places((array) ($seen['marks'] ?? [])) === $places($read['marks']) ? $seen
        : ['t' => $now, 'boot' => (string) ($r['boot'] ?? '')] + ($far ? $read : array_diff_key($read, $place));
    if ($mine['uuid'] === '' && !$mine['marks'] && empty($r['mounted']) && $read['marks']) {
        return [['uuid' => '', 'marks' => [], 'besides' => []] + $read, null];                       // none is known, and nothing proves that this is the one: nothing is said about it
    }
    if ($mine['uuid'] === '' && !$mine['marks'] || $read['marks'] && $mine['uuid'] !== $read['uuid'] && hippoWorksWith($r, $other['boot'])) {
        return [$read, null];
    }
    return [array_diff_key($mine, $far ? [] : $place) + $read, $other];         // the marks and where they stand: both the record's, or neither
}

/** The table that held until now goes to the ones before it: HIPPO_WAS of them, none twice, nor the one that holds from now on ($now) */
function hippoWas(?array $old, array $was, ?array $now): array
{
    return $old === null ? $was : array_slice([$old, ...array_values(array_filter($was, fn (array $x): bool => !in_array($x['key'] ?? '', [$old['key'], $now['key'] ?? null], true)))], 0, HIPPO_WAS);
}

/** «That was me»: the other table, or the other mark, is the one that holds now, with all that belongs to it; the table before it stays kept */
function hippoFileMine(array $e): array
{
    if (is_array($e['new'] ?? null)) {
        $with = hippoWith((array) ($e['new']['with'] ?? []));
        return $with + ['table' => array_diff_key($e['new'], ['with' => 1, 'boot' => 1, 'run' => 1, 'leads' => 1, 'lost' => 1, 'shut' => 1, 'third' => 1]), 'was' => hippoWas(is_array($e['table'] ?? null) ? ['with' => hippoWith($e)] + $e['table'] : null, (array) ($e['was'] ?? []), $e['new']),
                        'new' => null, 'mark' => null] + array_diff_key($e, ['proof' => 1, 'refused' => 1]);
    }
    return is_array($e['mark'] ?? null) ? array_diff_key(hippoWith($e['mark']), isset($e['mark']['part']) ? [] : ['part' => 1, 'psize' => 1]) + ['mark' => null] + $e : $e;
}

/** Where the partition begins a disk's data lies in, by the good table: a disk Unraid also starts from has others, and those say nothing about the data. Every one, when the record doesn't know which */
function hippoDataStarts(array $e): array
{
    $starts = array_column((array) ($e['table']['parts'] ?? []), 1, 0);
    $own = $starts[(int) ($e['part'] ?? 1)] ?? null;
    return $own !== null ? [$own] : array_values($starts);
}

/**
 * How a disk's table stands NOW, without reading it:
 *   none     there is no good one to go by                     · ok       as in the record
 *   gone     none that leads to the files                      · lag      the good one is on the disk, and the server works with another: started once anew it knows it
 *   alike    another one that leads to the same files: no accident, and he waits until the server works with it — or until the user says so, where a partition of the record is missing in it (`lost`)
 *   changed  another one, and it leads to other files          · asked    another one, and an older version didn't ask where it leads: the next examination does
 *   mark     the table is as it was, the file system's mark isn't
 * $kernel: the partitions the server knows (hippoKernel()'s, RAM), null: the disk isn't there, or nobody can say — a disk whose table the kernel found no partition by, since the server was started, has none any more, examined or
 * not. $boot: this start of the server · $run: of the array, mounted: the server works with the disk, op: his last operation on it, if it went well and nobody examined the disk since (hippoOpLast()): he compared both ends then, so
 * whatever was found before is over
 */
function hippoFileStands(array $e, ?array $kernel, string $boot, int $now, string $run = '', bool $mounted = false, ?array $op = null): string
{
    $table = is_array($e['table'] ?? null) ? $e['table'] : null;
    $has = $table !== null && $kernel !== null && hippoKernelHas($kernel, $table);
    $new = is_array($e['new'] ?? null) ? $e['new'] : null;
    $gone = is_array($e['gone'] ?? null) ? $e['gone'] : null;
    $well = $table === null ? 'none' : (is_array($e['mark'] ?? null) ? 'mark' : 'ok');
    if ($table !== null && $kernel !== null && !$has && ($op === null ? ($e['lag'] ?? null) === $boot : $op['phase'] === 'reboot' && $op['boot'] === $boot)) {
        return 'lag';
    }
    if ($table !== null && $kernel === [] || $op !== null && $kernel !== null && !$has) {
        return 'gone';
    }
    return match (true) {
        $op !== null => $well,
        $gone !== null => $has && ($gone['boot'] ?? '') !== $boot ? 'ok' : 'gone',                                             // started anew since, and the partitions are there again: the kernel read a good table
        $new === null => $well,
        hippoLeads($e) === 'nowhere' || isset($e['refused']) => 'gone',
        hippoLeads($e) === null => 'asked',
        hippoLeads($e) === 'same' => $mounted && $run !== '' && ($new['run'] ?? $run) !== $run && empty($new['lost']) ? $well : 'alike',
        default => !empty($new['shut']) || clockPast((int) ($new['t'] ?? 0), $now) > $now - HIPPO_SPLIT * 86400 ? 'changed' : $well,
    };
}

// ===================================================================== the mark of a file system, the header of an encrypted disk

/**
 * The marks a file system is known by, as `wipefs -n -J` lists them (ZFS has two at each end), with their bytes: [[offset, hex], …]; null when one can't be read — half of them are none.
 * $read: fn (offset, length): what stands there
 */
function hippoMarks(array $json, callable $read): ?array
{
    $out = [];
    foreach ((array) ($json['signatures'] ?? []) as $s) {
        $at = is_string($s['offset'] ?? null) && preg_match('/^0x[0-9a-f]{1,12}$/D', $s['offset']) ? (int) hexdec($s['offset']) : -1;
        $n = (int) ($s['length'] ?? 0);
        $bytes = $at >= 0 && $n >= 1 && $n <= 64 && count($out) < 8 ? (string) $read($at, $n) : '';
        if ($bytes === '' || strlen($bytes) !== $n) {
            return null;
        }
        $out[] = [$at, bin2hex($bytes)];
    }
    return $out;
}

/**
 * The LUKS header at the beginning of $bytes, or null when it isn't whole (LUKS2: both copies with the right checksum). uuid · bytes: how long header and key slots are ·
 * need: how much more has to be read to say so (then nothing else) · used: [[offset, bytes], …] — the areas in use; what lies between them is nobody's ·
 * v: 1 | 2 · core: the header itself, slots: the key slots in use, as sums. No checksum covers the slots, and in LUKS1 nothing at all ·
 * mk (LUKS1): the sum of what no new password changes — cipher, key length, the main key's checksum, uuid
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
            : (strlen($bytes) < $end ? ['need' => $end] : ['uuid' => $uuid, 'bytes' => $end, 'used' => $used, 'v' => 1, 'core' => md5(substr($bytes, 0, 592)), 'slots' => hippoSlotSum($bytes, $used), 'mk' => md5(substr($bytes, 8, 200))]);
    }
    $one = $version === 2 ? hippoHeadCopy($bytes, 0) : null;
    return $one === null || isset($one['need']) || (hippoHeadCopy($bytes, $one['size'])['uuid'] ?? null) === $one['uuid'] ? $one : null;
}

/** One of a LUKS2 header's two copies, the one that begins at $at: as hippoHead(), size: how long a copy is. Null: that one isn't whole */
function hippoHeadCopy(string $bytes, int $at): ?array
{
    $size = substr($bytes, $at, 8) === ($at === 0 ? "LUKS\xba\xbe" : "SKUL\xba\xbe") . "\0\2" ? unpack('J', substr($bytes, $at + 8, 8) . str_repeat("\0", 8))[1] : 0;
    if ($size < 16384 || $size > 4 * HIPPO_MIB || $at !== 0 && $at !== $size) {
        return null;
    }
    if (strlen($bytes) < 2 * $size) {
        return ['need' => 2 * $size];
    }
    $h = substr($bytes, $at, $size);
    $alg = rtrim(substr($h, 72, 32), "\0");
    $uuid = rtrim(substr($h, 168, 40), "\0");
    $json = json_decode(rtrim(substr($h, 4096), "\0"), true);
    $slots = (int) ($json['config']['keyslots_size'] ?? 0);
    $end = 2 * $size + $slots;
    if (!in_array($alg, ['sha256', 'sha512', 'sha1'], true) || !str_starts_with(substr($h, 448, 64), hash($alg, substr_replace($h, str_repeat("\0", 64), 448, 64), true))
        || !hippoUuid($uuid) || $slots < 4096 || $end > HIPPO_HEAD_MAX) {
        return null;
    }
    $used = [[0, 2 * $size]];
    foreach ((array) ($json['keyslots'] ?? []) as $k) {
        $from = (int) ($k['area']['offset'] ?? 0);
        $n = (int) ($k['area']['size'] ?? 0);
        if ($from < 2 * $size || $n < 1 || $from + $n > $end) {
            return null;
        }
        $used[] = [$from, $n];
    }
    return strlen($bytes) < $end ? ['need' => $end] : ['uuid' => $uuid, 'bytes' => $end, 'used' => $used, 'v' => 2, 'core' => md5($h), 'slots' => hippoSlotSum($bytes, $used), 'size' => $size];
}

/** A LUKS2 header with only one of its two copies whole, as that one says: such a disk still opens, and opening it makes the other one anew (tried, 2.8.8). Null: none is, or it lies further in than anybody makes it */
function hippoHeadHalf(string $bytes): ?array
{
    foreach ([0, ...array_map(fn (int $i): int => 16384 << $i, range(0, 8))] as $at) {
        if (($one = hippoHeadCopy($bytes, $at)) !== null) {
            return $one;
        }
    }
    return null;
}

/**
 * What was read of a device with the record's marks put back — in memory only — where nothing but zeros stands by now: just what the sheet's block for a mark would make of it. Null: none is missing, or
 * something else stands at one of their places. $marks: [[offset, hex], …]; one that lies beyond what was read is left out
 */
function hippoMarksBack(string $bytes, array $marks): ?string
{
    $back = $bytes;
    foreach ($marks as $m) {
        $mark = is_string($m[1] ?? null) ? (string) @hex2bin($m[1]) : '';
        $at = (int) ($m[0] ?? 0);
        if ($mark === '' || $at + strlen($mark) > strlen($bytes)) {
            continue;
        }
        $now = substr($bytes, $at, strlen($mark));
        if ($now !== $mark && trim($now, "\0") !== '') {
            return null;
        }
        $back = substr_replace($back, $mark, $at, strlen($mark));
    }
    return $back === $bytes ? null : $back;
}

/** Is the disk open with the very header its record knows ($open: hippoOpenWith(), RAM)? Then nobody made it anew, whatever stands at its beginning by now: that would have closed it */
function hippoHeld(array $e, ?string $open): bool
{
    return $open !== null && in_array($open, [$e['head']['uuid'] ?? null, $e['uuid'] ?? null], true);
}

/** The key slots in use, as one sum: no checksum covers them. $used: the areas, the header itself first */
function hippoSlotSum(string $bytes, array $used): string
{
    return md5(implode('', array_map(fn (array $u): string => substr($bytes, $u[0], $u[1]), array_slice($used, 1))));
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
 * What the header just read on a disk is ($head: hippoHead(), null: none that is whole), against the good one in the file ($kept). $open: the uuid of the header the disk is open with (RAM),
 * $whole: one was seen on it before, $works: the server has been started and opened the disk since this one was first seen, $half: hippoHeadHalf(), when there is no whole one
 *   store  it is whole, and the same disk's — or the first one, or the user made the disk anew: the server has opened it with this one
 *   torn   there is none any more, or only its key slots are others than in the good one: a new password changes the header itself too
 *   half   its own, one of the two copies is broken, the other and the key slots are as they should be: no emergency
 *   other  a whole one, but not this disk's: nobody can say what happened
 *   none   the disk has none, and none was ever seen
 */
function hippoHeadIs(?array $kept, ?array $head, ?string $open, bool $whole = false, bool $works = false, ?array $half = null): string
{
    if ($head === null && $half !== null) {
        return match (true) {
            ($open ?? $kept['uuid'] ?? $half['uuid']) !== $half['uuid'] => 'other',
            $kept !== null && ($kept['uuid'] !== $half['uuid'] || $kept['slots'] !== $half['slots']) && !$works => 'torn',
            default => 'half',
        };
    }
    if ($head === null) {
        return $kept !== null || $open !== null || $whole ? 'torn' : 'none';
    }
    $mine = $open ?? $kept['uuid'] ?? $head['uuid'];
    return match (true) {
        $mine !== $head['uuid'] => 'other',
        $kept !== null && $kept['uuid'] === $head['uuid'] && $kept['core'] === $head['core'] && $kept['slots'] !== $head['slots'] && !$works => 'torn',
        default => 'store',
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

/** A disk's header, by its serial; $before: the one before it */
function hippoHeadFile(string $id, bool $before = false): string
{
    return hippoHeadsDir() . '/' . preg_replace('/[^\w.-]/', '_', $id) . ($before ? '.before' : '') . '.img.gz';
}

/** The entries of a disk file that are in their shape: serial => entry */
function hippoFileShape(mixed $disks): array
{
    return array_map('hippoOwn', array_filter(is_array($disks) ? $disks : [], fn ($e, $id): bool => is_array($e) && is_string($e['name'] ?? null) && (string) $id !== ''
        && (!isset($e['table']) || (is_array($e['table']) && is_array($e['table']['parts'] ?? null) && is_string($e['table']['key'] ?? null))), ARRAY_FILTER_USE_BOTH));
}

/**
 * The disk file in exactly its shape; whatever the data folder's lacks — it is gone, broken, or was begun anew — from the copy on the flash. $all: disks only the flash knows are taken in whatever the
 * data folder's looks like (it may have come back from an old backup) — asked before it is written, never for a page or a pass. Read from there an entry counts as seen now, or the next
 * examination would throw it out; a header that still lies in the folder is its disk's again; and the switch for headers isn't known then: as long as any lie there it was on (off deletes them all)
 */
function hippoFile(bool $all = false): array
{
    $f = readJson(hippoFilePath());
    $f = is_array($f) ? $f : [];
    $disks = hippoFileShape($f['disks'] ?? null);
    $lost = !$disks || count($disks) < count((array) ($f['disks'] ?? []));
    if ($lost || $all) {
        $flash = array_diff_key(hippoFileShape(readJson(hippoFlashFile())['disks'] ?? null), $disks);
        foreach ($flash as $id => $e) {
            $disks[$id] = ['seen' => time(), 'flash' => true, 'head' => hippoHeadAgain((string) $id),
                           'before' => is_file(hippoHeadFile((string) $id, true)) ? ['t' => (int) @filemtime(hippoHeadFile((string) $id, true)), 'boot' => hippoBoot(), 'sure' => false] : null] + $e;
        }
    }
    if ($lost) {
        $f += ['at' => max([0, ...array_map(fn (array $e): int => (int) ($e['table']['t'] ?? 0), $flash)]) ?: null, 'heads' => (bool) glob(hippoHeadsDir() . '/*.img.gz')];
    }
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
    $slim = array_map(fn (array $e): array => ['table' => is_array($e['table'] ?? null) ? array_diff_key($e['table'], ['last' => 1]) : null] + array_diff_key($e, array_flip(HIPPO_NOT_FLASH)), $file['disks']);
    $slim && hippoFlashKeep(['disks' => $slim]);
}

/** The copy on the flash with what is new in it ($new: disks, ill, hurt, keys), written only when that changed anything */
function hippoFlashKeep(array $new): void
{
    $was = (string) @file_get_contents(hippoFlashFile());
    $old = json_decode($was, true);
    $json = jsonEncode(['v' => 1] + $new + array_intersect_key(is_array($old) ? $old : [], ['disks' => 1, 'ill' => 1, 'hurt' => 1, 'keys' => 1]));
    if ($was === $json || !is_dir(dirname(hippoFlashFile()))) {
        return;
    }
    try {
        writeAtomic(hippoFlashFile(), $json, 0600, 0, 0);
    } catch (RuntimeException $e) {
        logLine('Dr. Hippocrash: the disk file could not be written to the flash - ' . $e->getMessage());
    }
}

/**
 * With which disks something else is wrong than their table or mark (hippoExamIll(): read errors counted before, places that can't be read, a pool in trouble), by their serials — for the time the array is stopped: what he
 * remembers lies in the data folder, and then the operating table would know nothing of it (hippoOpCant()). `hurt`: whose table is gone: serial => {t: when he saw it last, run: hippoRun()} — one of them that loses its place or is unplugged
 * stays named (hippoOpAway()), until the array was started without it. `keys`: whose key area is damaged, and how (hippoFileNow()'s `head`) — a look at the stopped disk can't tell when only the keys in it are —, or that a good one is kept. No record on the flash: nobody is operated on, and nothing is kept. $now: hippoFileNow()
 */
function hippoFlashIll(array $disks, array $ill, array $now): void
{
    $ids = array_values(array_unique(array_filter(array_map(fn (string $n): string => diskstateId($disks[$n] ?? []), $ill))));
    sort($ids, SORT_STRING);
    $f = readJson(hippoFlashFile());
    if (!is_array($f['disks'] ?? null)) {
        return;
    }
    $run = hippoRun();
    $was = array_filter(array_intersect_key(is_array($f['hurt'] ?? null) ? $f['hurt'] : [], $f['disks']), fn ($x): bool => is_int($x['t'] ?? null) && ($x['run'] ?? null) === $run);
    $here = array_combine(array_map(fn (array $x): string => diskstateId($x['d']), $now), array_column($now, 'state')) ?: [];
    $hurt = array_diff_key($was, $here);
    foreach (array_keys(array_intersect($here, ['gone', 'changed'])) as $id) {
        $hurt[$id] = $was[$id] ?? ['t' => time(), 'run' => $run];
    }
    ksort($hurt, SORT_STRING);
    $keys = array_filter(array_combine(array_keys($here), array_map(fn (array $x): ?string => !in_array($x['head'], [null, 'half'], true) ? $x['head'] : (!empty($x['e']['head']) ? 'kept' : null), $now)) ?: []);
    ksort($keys, SORT_STRING);
    if (($f['ill'] ?? []) !== $ids || ($f['hurt'] ?? []) !== $hurt || ($f['keys'] ?? []) !== $keys) {
        hippoFlashKeep(['ill' => $ids, 'hurt' => $hurt ?: new stdClass(), 'keys' => $keys ?: new stdClass()]);
    }
}

/**
 * May a sheet of HIPPO_OLD_SHEET's lie about? The office can't know who downloaded one (the browser makes the file): so, whoever had a record while such a version ran here — without one there was no sheet.
 * null: no, or the user knows · examine: a disk here wasn't examined since, so the new sheet's blocks may stop beside an old signature (hippoOwn()) · download: only the new sheet is missing.
 * «I know, thanks» counts for the sheets there were when it was said. 2.1.3 wrote only `true` for it, and asked about 2.1.0 and 2.1.1 alone.
 * $history: officeMarkRead()'s updated_from, `at`: when that version was replaced · $now: hippoFileNow()
 */
function hippoOldSheet(array $file, array $now, array $history): ?string
{
    $end = fn (array $versions): int => max([0, ...array_column(array_filter($history, fn (array $u): bool => in_array($u['version'], $versions, true)), 'at')]);
    $until = $end(HIPPO_OLD_SHEET);
    $known = $file['sheet_known'] ?? 0;
    if ($until === 0 || ($known === true ? $end(['2.1.0', '2.1.1']) : (int) $known) >= $until || !$file['disks']) {
        return null;
    }
    $since = array_filter(array_merge(...array_values(array_map(fn (array $e): array => array_column(array_filter([$e['table'] ?? null, ...(array) ($e['was'] ?? [])], 'is_array'), 't'), $file['disks']))));
    if ($since && min($since) >= $until) {
        return null;                        // his first examination came after it
    }
    $here = array_filter(array_column($now, 'e'), 'is_array');
    return array_filter($here, fn (array $e): bool => !empty($e['flash']) || (int) ($e['seen'] ?? 0) < $until) ? 'examine' : 'download';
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

/** A header that lies in the folder though no entry tells of it (the disk file was lost; the file is called by the serial): its `head` for the entry, null: none, or not a whole one. $mk: hippoHead()'s, no entry has it */
function hippoHeadAgain(string $id, ?string &$mk = null): ?array
{
    $f = hippoHeadFile($id);
    $bytes = is_file($f) ? (string) @gzdecode((string) @file_get_contents($f, false, null, 0, 24 << 20), HIPPO_HEAD_MAX) : '';
    $h = hippoHead($bytes);
    $mk = $h['mk'] ?? null;
    return !isset($h['uuid']) ? null : ['t' => (int) @filemtime($f), 'sum' => md5($bytes)] + array_diff_key($h, ['used' => 1, 'size' => 1, 'mk' => 1]);
}

/** The header that was good until now is put aside, for the one after it isn't proved yet; true: exactly this one lies there now. One put aside earlier stays, if nothing proved the one after it either */
function hippoHeadAside(string $id): bool
{
    $raw = (string) @file_get_contents(hippoHeadFile($id), false, null, 0, 24 << 20);
    if ($raw !== '' && !is_file(hippoHeadFile($id, true))) {
        writeAtomic(hippoHeadFile($id, true), $raw, 0600, 0, 0);
    }
    return $raw !== '' && @file_get_contents(hippoHeadFile($id, true), false, null, 0, 24 << 20) === $raw;
}

/** One disk's headers go, for its entry is over — or only the one put aside; without any left the folder too */
function hippoHeadDrop(string $id, bool $aside = false): void
{
    $aside || @unlink(hippoHeadFile($id));
    @unlink(hippoHeadFile($id, true));
    @rmdir(hippoHeadsDir());
}

/** Every header goes: only on the user's click. How many are left all the same */
function hippoHeadsClear(): int
{
    foreach (glob(hippoHeadsDir() . '/*.img.gz') ?: [] as $f) {
        @unlink($f);
    }
    clearstatcache();
    @rmdir(hippoHeadsDir());
    return count(glob(hippoHeadsDir() . '/*.img.gz') ?: []);
}

// ===================================================================== the sheet

/**
 * The question every block asks before it writes: what stands there today? Nothing at all, or only what the record knows by its uuid — the file system's own, and what stood beside it when all was well ($besides) —: go on. Anything
 * else came there since, and a few good bytes of the old one, though they went onto zeros, would break it (an old btrfs mark on a new XFS): STOP. So does every other trouble. Two are asked, and both only read.
 * blkid (-p: never out of its cache) says ONE answer, and not always the one that counts (measured, util-linux 2.42.4): 2 without a word over nothing, and over TWO file systems at once; 0 without a word over a partition table
 * (a virtual machine's disk in there), even with a file system beside it; one name alone where it stops at the first, an LVM's over an XFS. So `wipefs -n` is asked whatever blkid said: it names each one. A wipefs
 * that fails or isn't there is a STOP. A partition table is in its place at the beginning of a whole disk only ($no with an exit: the table's loop, T1); in a partition it is somebody's.
 * $where: what blkid looks at, $look: what wipefs does (it knows no «from here to there»: hippoSheetCopy()), $copy: how that is made. $no: how this block stops, false: as a step of its own. Before it
 * `blockdev --flushbufs`: a disk and its partition have a cache each, and the disk's may still show what the partition had before. Word by word as the lab measured it; each uuid stands on a line of its own, in the
 * pattern itself: a line left out can only stop it
 */
function hippoSheetKnown(string $uuid, array $besides, string $where, string $no, string $look = '$PART', string $copy = ''): string
{
    $known = array_values(array_unique(array_filter([$uuid, ...array_map(fn (array $b): string => (string) hippoSheetUuid($b[0]), $besides)])));
    $step = $no === 'false';
    $lines = ["{ wipefs -n -i -O USAGE,UUID $look; echo \$?; }", ...($step ? [] : ['grep -v "^$T1 "']), ...array_map(fn (string $u): string => "grep -v ' $u *\$'", $known)];
    return "case \$(blkid -p -s UUID -s TYPE -o value $where; echo \$?) in\n  0 | 2) ;;\n" . implode('', array_map(fn (string $u): string => "  $u*0) ;;\n", $known)) . "  *) $no;; esac" . ($step ? " &&\n" : "\n$copy")
         . "[ \"\$(\n  " . implode(" |\n  ", $lines) . "\n  )\" = 0 ]" . ($step ? '' : " || $no");
}

/**
 * Before that question: can what it looks at be read at all? blkid and `sfdisk -d` answer a place they can't read as if nothing were there, and the block would write over it. blkid reads the first 2 MiB and the
 * last 1.5 MiB of what it is asked about, however big (measured, util-linux 2.42.4): so 4 MiB at both ends — less only where there isn't more — from the disk itself (iflag=direct, never out of a cache),
 * and as many bytes have to come as were asked for. A function of the shell, for the block's own ( … ): READS where how-much
 */
function hippoSheetReads(string $dev): string
{
    return implode("\n", ['READS() {', '    C=$(( $2 < 4194304 ? $2 : 4194304 ))', '    for X in $1 $(( $1 + $2 - C )); do',
        '      [ "$(', "      dd if=$dev bs=1M iflag=direct,skip_bytes,count_bytes skip=\$X count=\$C status=none |", '      wc -c)" = $C ] || return 1', '    done', '  }']);
}

/** … of a partition, as a step of its block: both its ends */
function hippoSheetPartReads(): string
{
    return '( ' . hippoSheetReads('$PART') . "\n" . '  READS 0 $(blockdev --getsize64 $PART) )';
}

/** The sum of a sector as the table's block makes it: of its bytes written out, for a shell keeps no zeros */
function hippoSheetSum(string $sector): string
{
    return md5(bin2hex($sector) . "\n");
}

/** The uuid a block may ask for: '' where the record knows none, null for one no pattern of a shell should get to see — then there is no block */
function hippoSheetUuid(mixed $uuid): ?string
{
    return $uuid === null || $uuid === '' ? '' : (is_string($uuid) && preg_match('/^[0-9A-Za-z-]{4,40}$/D', $uuid) ? $uuid : null);
}

/** Something else has come onto the disk since: another table leads to other files, or what stands at the mark's place goes by a uuid, and it isn't the record's */
function hippoStranger(array $e): bool
{
    $seen = (string) ($e['mark']['uuid'] ?? '');
    return is_array($e['new'] ?? null) ? hippoLeads($e) === 'else' : $seen !== '' && $seen !== (string) ($e['uuid'] ?? '');
}

/**
 * What the sheet has for the disk at a place today: {no: why nothing is written back onto it, null: something may be · table, marks, head: blocks (hippoSheet…()), [] none}. $d: hippoFileDisks()
 *   parity  no file lies on it, and Unraid builds it anew from the others
 *   pool    its pool has more disks than this one, or had, wherever it is now — until it is examined running by itself: what happens when an old half comes back isn't proved (docs/DEVELOPMENT.md, «The lab»)
 *   moved   examined at another place: whoever is there now would be written on, so it is examined first
 *   other   something else is on it today (hippoStranger()): the blocks would stop by themselves, and it isn't an accident they could undo
 *   way     Unraid starts from this disk too: the table's blocks would write over the one its boot partitions are found by, too, and nobody tried that on a server with such a disk (the lab had none). Or the
 *           record doesn't know in which partition its data lies. Where it would lie by another table seen since is no reason: that is the accident, and the table's block asks each of today's partitions itself
 *   kind    an NTFS, an exFAT …: its first sector looks like a partition table, and the blocks stop by themselves (hippoHands())
 */
function hippoSheetOf(array $e, string $name, array $d): array
{
    $no = match (true) {
        $d['place'] === 'parity' => 'parity',
        [$e['name'] ?? '', $e['place'] ?? '', $e['pool'] ?? null] !== [$name, $d['place'], $d['pool']] => 'moved',
        max((int) ($e['mates'] ?? 1), (int) $d['mates']) > 1 => 'pool',
        hippoStranger($e) => 'other',
        !empty($e['boots']) || !empty($d['boots']) || (int) ($e['part'] ?? 1) < 1 => 'way',
        !hippoHands($e) => 'kind',
        default => null,
    };
    return ['no' => $no] + ($no !== null ? ['table' => [], 'marks' => [], 'head' => []] : ['table' => hippoSheet($e), 'marks' => hippoSheetMarks($e), 'head' => hippoSheetHead($e)]) + ['beside' => hippoSheetBeside($e)];
}

/** Something stands beside the file system that the blocks can't know by a uuid: as long as it is there they stop. unread: the next examination of the running disk will tell (hippoOwn()) · nameless: it has none */
function hippoSheetBeside(array $e): ?string
{
    $uuids = array_map(fn (array $b): ?string => $b[0] === null ? null : (string) hippoSheetUuid($b[0]), hippoOwn($e)['besides']);
    return in_array(null, $uuids, true) ? 'unread' : (in_array('', $uuids, true) ? 'nameless' : null);
}

/**
 * The way back for one disk's table, as blocks of commands for the user's own hands: [[what, commands], …] — table: the good one laid out in two files, both ends · save: what lies on the disk where they
 * go, onto the flash, and what the disk says of itself today · write · look: compared with the two files. [] when the disk can't be named for sure or its copy isn't whole.
 *
 * Every block is ONE command (hippoSheetRun()): it names its disk itself, checks its size, goes on only while all went well, says OK or STOP and forgets the disk again. No number in it says where
 * something goes or how much: that comes from the files and the disk, so a number typed wrong stops it. The raw bytes, not `sfdisk <table`: that one asks and may wipe a file system's mark, refuses a
 * disk in use, and writes an MBR of Unraid's other than it was. Only by its serial (/dev/disk/by-id), and only onto a disk of exactly this size.
 */
function hippoSheet(array $e): array
{
    $t = $e['table'] ?? null;
    $size = (int) ($e['size'] ?? 0);
    $sector = (int) ($e['sector'] ?? 512);
    $raw = is_array($t) ? hippoTableRaw($t, $size) : null;
    $base = hippoSheetName($e);
    $uuid = hippoSheetUuid($e['uuid'] ?? null);
    if ($raw === null || $base === null || $uuid === null || !hippoSafe((string) ($e['byid'] ?? '')) || $sector < 512 || $size % $sector || $t['keep'] % $sector || (int) ($e['part'] ?? 1) < 1) {
        return [];
    }
    $ends = array_filter(['start' => $raw[0], 'end' => $raw[1]], fn (string $x): bool => $x !== '');
    $good = "GOOD=/tmp/$base";
    $disk = ["DISK=/dev/disk/by-id/{$e['byid']}", $good, 'SIZE=$(blockdev --getsize64 $DISK)', "[ \"\$SIZE\" = $size ]"];             // asked once: a slip in it stops before anything is written
    $each = fn (callable $f): array => array_map($f, array_keys($ends), $ends);
    $whole = $each(fn (string $k, string $x): string => "[ \"\$(md5sum < \$GOOD-$k)\" = \"" . md5($x) . '  -" ]');
    $there = $each(fn (string $k): string => "[ -s \$GOOD-$k ]");
    $at = isset($ends['end']) ? ['AT=$(( $SIZE - $(stat -c %s $GOOD-end) ))'] : [];
    $end = fn (string $line): array => $at ? [$line] : [];
    // the disk itself (its first half: what an old RAID or ZFS left at its end is no reason to stop), the place its own partition had, and every partition of today's table — but those the record has
    // at that very place stay as they are. Each of them, and the disk's own two ends, must be readable (hippoSheetReads()); and a table
    // blkid has another name for than sfdisk (or sfdisk none) has partitions nobody asked about. A partition may reach
    // past the disk's end (a bigger disk's table; a GPT's first sector alone, which says 2 TiB): asked as far as there is a disk. PMBR: what a GPT leaves in the first sector when both its copies are gone
    // … and where no GPT begins the disk, but a second copy of one ends it: only the record's own may. Another one is somebody's who has divided the disk anew since, and what it leads to nobody has asked. (4546…: «EFI PART». In braces: without one of its lines it is none of the shell's commands any more)
    $last = $t['label'] === 'mbr' ? $t['over'] ?? null : ($raw[1] === '' ? null : hippoSheetSum(substr($raw[1], -$sector)));
    $own = (int) ($e['part'] ?? 1);
    [$mine, $rest] = [[], []];
    foreach ($t['parts'] as [$n, $from, $len]) {
        $place = intdiv($from, $sector) . ':' . intdiv($len, $sector);
        $n === $own ? $mine[] = $place : $rest[] = $place;
    }
    $known = "( S=\$(blockdev --getss \$DISK); blockdev --flushbufs \$DISK || exit\n  trap 'rm -f \$GOOD-now \$GOOD-piece \$GOOD-first' EXIT\n  HOW='bs=1M status=none iflag=direct,skip_bytes,count_bytes'\n  TO='bs=1M status=none conv=notrunc oflag=seek_bytes'\n  " . hippoSheetReads('$DISK') . "\n  READS 0 \$SIZE || exit\n"
           . "  T=\$(sfdisk -d \$DISK 2>/dev/null)\n  case \$(blkid -p -s PTTYPE -o value \$DISK) in\n"
           . "    '' | PMBR | \"\$(echo \"\$T\" | sed -n 's/^label: //p')\") ;; *) exit 1;; esac\n"
           . ($last === null ? '' : implode("\n", ['  FIRST=$(dd if=$DISK $HOW skip=$S count=$S |', '    od -An -v -tx1 | tr -d " \n")', '  LAST=$(dd if=$DISK $HOW skip=$(( SIZE - S )) count=$S |', '    od -An -v -tx1 | tr -d " \n")',
                '  [ ${#FIRST}:${#LAST} = $(( S * 2 )):$(( S * 2 )) ] || exit', '  { [ "${FIRST#4546492050415254}" != "$FIRST" ] ||', '    [ "${LAST#4546492050415254}" = "$LAST" ] ||', "    [ \"\$(echo \$LAST | md5sum)\" = \"$last  -\" ]; } || exit\n"]))
           . '  for P in ' . implode(' ', ['0:$(( SIZE / S / 2 ))', ...$mine]) . " \$(echo \"\$T\" |\n"
           . '    sed -n \'s/^[^ ]* *: *start= *\([0-9]*\), *size= *\([0-9]*\).*/\1:\2/p\'' . ($rest ? " |\n    grep -vxF -e " . implode(' -e ', $rest) : '') . "); do\n"
           . "    FROM=\$(( \${P%:*} * S )); LEN=\$(( \${P#*:} * S ))\n"
           . "    [ \$FROM -ge \$SIZE ] && continue\n    LEN=\$(( FROM + LEN > SIZE ? SIZE - FROM : LEN ))\n    READS \$FROM \$LEN || exit\n    [ \$FROM = 0 ] && T1=partition-table || T1=-\n    " . str_replace("\n", "\n    ", hippoSheetKnown($uuid, hippoOwn($e)['besides'], '-O $FROM -S $LEN $DISK', 'exit 1', '$GOOD-now', hippoSheetCopy())) . "\n" . hippoSheetMoved($uuid, $mine[0] ?? '') . hippoSheetFits($e, $mine[0] ?? '') . "  done )";
    return [
        ['table', "if $good &&\n" . implode('', $each(fn (string $k, string $x): string => "base64 -d <<'EOF' | gunzip > \$GOOD-$k &&\n" . implode("\n", str_split(base64_encode((string) gzencode($x, 9)), 76)) . "\nEOF\n")) . substr(hippoSheetRun($whole, 'GOOD'), 3)],
        ['save', hippoSheetRun([...$disk, "SAVE=/boot/$base-\$(date +%Y%m%d-%H%M%S)", '[ ! -e $SAVE-start.img ]', ...$end('[ ! -e $SAVE-end.img ]'), ...$there, ...$at, 'head -c $(stat -c %s $GOOD-start) $DISK > $SAVE-start.img',
                                ...$end('dd if=$DISK of=$SAVE-end.img bs=64K iflag=skip_bytes skip=$AT'), '{ sfdisk -d $DISK; true; }'], 'DISK GOOD SIZE SAVE AT')],
        ['write', hippoSheetRun([...$disk, ...$whole, ...$at, $known, 'dd if=$GOOD-start of=$DISK bs=64K conv=fdatasync', ...$end('dd if=$GOOD-end of=$DISK bs=64K oflag=seek_bytes seek=$AT conv=fdatasync')], 'DISK GOOD SIZE AT')],
        ['look', hippoSheetRun([...$disk, ...$whole, ...$at, 'cmp -n $(stat -c %s $GOOD-start) $GOOD-start $DISK', ...$end('cmp -i 0:$AT $GOOD-end $DISK')], 'DISK GOOD SIZE AT')],
    ];
}

/**
 * Somebody may have moved the partition since with everything in it (a partition editor does): what still stands at the record's place ($place, in sectors) is the shell it left, which looks whole, and the record's table would lead
 * there again. So nowhere else may the record's own file system begin: its uuid in the first MiB of any other partition of today's is a STOP. That MiB is looked at alone, as the beginning of a file of 64 MiB (a ZFS is looked for in no
 * shorter one), or a ZFS's last two labels would speak for a partition that only ends where the good one did
 */
function hippoSheetMoved(string $uuid, string $place): string
{
    return $uuid === '' || $place === '' ? '' : implode('', array_map(fn (string $l): string => "    $l\n", ['case ${P%:*} in 0 | ' . explode(':', $place)[0] . ') ;; *)', '  head -c 1M $GOOD-now > $GOOD-first && truncate -s 64M $GOOD-first &&',
        '  [ "$({ wipefs -n -i -O USAGE,UUID $GOOD-first; echo $?; } |', "    grep -e ' $uuid *\$' -e '^[0-9]\$')\" = 0 ] || exit", '  ;; esac']));
}

/**
 * The last question at the place its own partition had ($place, in sectors): does the file system there still fit into it. Somebody may have made the partition bigger and the file system with it, and nobody examined the disk
 * since: the record's table is then an old one, and cut short by it neither XFS nor btrfs can be mounted any more (tried). How long it is its own superblock says — through blkid the last block and a block's size (FSSIZE
 * leaves out XFS's log; -n: with something known beside it blkid has to be told which one is meant), for a ZFS through zdb, which takes the copy: what its label calls asize, and 4.5 MiB for the labels themselves. Not said, and its uuid stands there: STOP. Nothing of it there: there is nothing to
 * cut, and its mark comes back after the table. And its second sign must stand there too, where it has one: hippoSecond(). An encrypted one says nowhere how long it is: there a partition of today's that begins at the same place and is longer is the sign (not one that
 * reaches past the disk's end: nobody made that here).
 * Every one of its lines lost leaves a STOP, or no command at all
 */
function hippoSheetFits(array $e, string $place): string
{
    $type = HIPPO_TYPES[!empty($e['luks']) ? 'luks' : (string) ($e['fs'] ?? '')] ?? (string) ($e['fs'] ?? '');
    $uuid = (string) hippoSheetUuid($e['uuid'] ?? null);
    if ($place === '' || $uuid === '') {
        return '';
    }
    [$from, $len] = explode(':', $place);
    // … and it must stand there as a whole: its second sign too (hippoSecond()), or only the shell of a moved one is left
    $second = match ($type) {
        'xfs'   => ['set -- "$@" $(for X in 4 84; do', '  od -An -tu4 --endian=big -j$X -N4 $GOOD-now; done)', '[ $# = 4 ] && [ $(( $1 * $2 )) -le $LEN ] && UUID_AT=32 &&', '  { [ $(( $3 * $4 )) -ge $(( $1 * $2 )) ] ||', '  cmp -n 16 -i $UUID_AT:$(( FROM + ${UUID_AT:?} + $3 * $4 )) $GOOD-now $DISK; } ||'],
        'btrfs' => ['[ $# = 2 ] && [ $(( $1 * $2 )) -le $LEN ] && UUID_AT=65568 &&', '  { [ $(( $1 * $2 )) -le 67112960 ] ||', '  cmp -n 16 -i $UUID_AT:$(( FROM + ${UUID_AT:?} + 67043328 )) $GOOD-now $DISK; } ||'],
        default => ['[ $# = 2 ] && [ $(( $1 * $2 )) -le $LEN ] ||'],
    };
    $lines = $type === 'crypto_LUKS' ? ["for L in \$(echo \"\$T\" |", "  sed -n 's/^[^ ]* *: *start= *$from, *size= *\\([0-9]*\\).*/\\1/p'); do", "  [ \$L -le $len ] || [ \$(( $from + L )) -gt \$(( SIZE / S )) ] || exit", 'done'] : ["[ \$P = $place ] || continue",
        ...($type === 'zfs_member' ? ["set -- \$(zdb -l \$GOOD-now | sed -n 's/^ *asize: \\([0-9]*\\)\$/\\1 + 4718592/p' |", '  sort -n | tail -n 1) $(zdb -l $GOOD-now | grep -c "^ *labels = .*2")', '[ $# = 4 ] && [ $4 = 1 ] && [ $(( $1 + $3 )) -le $LEN ] ||']
            : ['set -- $(', '  blkid -p' . (hippoOwn($e)['besides'] && preg_match('/^[a-z0-9_]{2,20}$/D', $type) ? " -n $type" : '') . ' -s FSLASTBLOCK -s FSBLOCKSIZE -o value -O $FROM -S $LEN $DISK)', ...$second]),
        '  [ "$(wipefs -n -i -O USAGE,UUID $GOOD-now |', "    grep -c ' $uuid *\$')\" = 0 ] || exit"];
    return implode('', array_map(fn (string $l): string => "    $l\n", $lines));
}

/**
 * One command of many steps: each only when the one before it went well; OK — or STOP, and whatever is left isn't done. At its end it forgets what it named ($vars): the next block starts with nothing.
 * A line may end only where an empty one may follow (after &&, |, do, $( …), never with a backslash: pasted with the line ends of Windows every end comes twice, and the backslash takes back the first alone.
 * The last step's line ends with `; then`: alone at its end that line, there twice, would run once more whatever had failed before it, and its own success would be the OK; so it is no command at all then.
 * Nothing in it reads from the keyboard ($asks: one of its steps does): with a line lost a `dd` or `grep` would take the rest of the block for its input.
 * `if … then`, not «&& echo OK || echo STOP»: after a line lost or doubled a shell calls that nonsense and reads on, and the OK alone would still be said
 */
function hippoSheetRun(array $steps, string $vars, bool $asks = false): string
{
    return 'if ' . implode(" &&\n", $steps) . "; then\necho OK; else echo STOP; fi" . ($asks ? '' : ' </dev/null') . "; unset $vars";
}

/**
 * The place from FROM on, LEN bytes, of a disk as a file `wipefs` can look at: as long, and with the same 4 MiB at both ends as hippoSheetReads() has just read (its C) — no more is looked at. What lies between is a hole: 12 MiB of RAM at
 * most. Each piece is read from the disk ONCE, past the cache, its length is looked at, and the copy is compared with that piece: a line left out would leave a hole there, and a hole says «nothing». Never with the disk again: that runs, its
 * file system writes, and two looks at the same place needn't be alike. HOW, TO: dd's words, said once (hippoSheet()); without them it doesn't begin
 */
function hippoSheetCopy(): string
{
    return implode("\n", ['rm -f $GOOD-now; truncate -s $LEN $GOOD-now || exit', 'for X in $FROM $(( FROM + LEN - C )); do', '  rm -f $GOOD-piece',
        '  dd if=$DISK of=$GOOD-piece ${HOW:?} count=$C skip=$X || exit', '  [ "$(stat -c %s $GOOD-piece)" = $C ] || exit',
        '  dd if=$GOOD-piece of=$GOOD-now ${TO:?} seek=$(( X - FROM )) || exit', '  cmp -n $C -i 0:$(( X - FROM )) $GOOD-piece $GOOD-now || exit', "done\n"]);
}

/**
 * Around what is written onto an array disk through md: parity is written from all disks (`reconstruct`), so that it is right again also where the accident went past the array. Set after every check,
 * and whatever happens then the way the driver had is back (trap) — it alone knows it and says it to the kernel's log (`mdcmd dump`); found nowhere: Unraid's default. The driver does so only while no
 * other array disk works, and it spins all of them up: the sheet says it. $in: how far in the lines stand
 */
function hippoSheetParity(string $in): string
{
    return implode("\n$in", ['mdcmd dump', 'WAS=$(dmesg | sed -n \'s/.*\(md_write_method\)=\([01]\)$/\1 \2/p\' | tail -n 1)', 'trap "mdcmd set ${WAS:-md_write_method}" EXIT; mdcmd set md_write_method 1']);
}

/** What the files of a disk's blocks are called: its place and the end of its serial — two disks never share one. Null: none that can stand in a command */
function hippoSheetName(array $e): ?string
{
    $name = (string) ($e['name'] ?? '');
    $end = substr((string) preg_replace('/[^A-Za-z0-9]/', '', (string) ($e['id'] ?? '')), -8);
    return preg_match('/^[A-Za-z0-9][\w.-]{0,39}$/D', $name) && $end !== '' ? "$name-$end" : null;
}

/**
 * The way back for a file system's mark — for a disk whose table is there and that Unraid still can't mount: what `wipefs` (or a tool like it) deletes, nothing else. On an array disk through the
 * array's own device while the array runs, or parity wouldn't know of it. [] without a mark or a uuid, or when nobody knows how big the partition is. One block: it writes only when nothing but zeros
 * stands at every one of the places (or the right bytes already); first it lays onto the flash what stands there (.old: exactly those bytes, for an encrypted disk's keys lie right behind) and what it
 * will write (.new, read again). The places and bytes carry a checksum of their own, asked after everything else is known; at the end the disk goes by the record's uuid, or it isn't OK
 */
function hippoSheetMarks(array $e): array
{
    $e = hippoOwn($e);
    $part = hippoSheetPart($e);
    $marks = array_values(array_filter((array) ($e['marks'] ?? []), fn ($m): bool => is_array($m) && is_int($m[0] ?? null) && is_string($m[1] ?? null) && preg_match('/^(?:[0-9a-f]{2}){1,64}$/D', $m[1])));
    $uuid = hippoSheetUuid($e['uuid'] ?? null);
    if ($part === null || !$marks || (string) $uuid === '') {
        return [];
    }
    $words = array_map(fn (array $m): string => "$m[0]:$m[1]", $marks);
    $besides = $e['besides'];
    // is it one that holds? blkid looks at the superblock's checksum (XFS, btrfs; LUKS and ZFS it takes at their word), wipefs doesn't. Asked for its own type alone (-n): with another's mark beside it, as it was when all
    // was well, blkid has no name for it otherwise, or the other one's. A type he has no word for: as ever, and beside another's mark wipefs is all there is
    $type = HIPPO_TYPES[!empty($e['luks']) ? 'luks' : (string) ($e['fs'] ?? '')] ?? null;
    $last = $type === null && $besides ? "wipefs -n -i -O UUID \$PART | grep -q '^$uuid *\$'" : 'blkid -p ' . ($type === null ? '' : "-n $type ") . "-s UUID -o value \$PART |\n  grep -qx $uuid";
    $lines = array_map(fn (string $w, int $i): string => $i === 0 ? "MARKS=$w" : "MARKS=\"\$MARKS $w\"", $words, array_keys($words));
    $parity = ($e['place'] ?? '') === 'data' ? "  if [ \$DO = write ]; then\n    " . hippoSheetParity('    ') . "\n  fi\n" : '';
    return [['mark', hippoSheetRun([...$part, ...$lines, 'SAVE=/boot/' . hippoSheetName($e) . '-$(date +%Y%m%d-%H%M%S)', 'blockdev --flushbufs $PART', hippoSheetPartReads(), hippoSheetKnown($uuid, $besides, '$PART', 'false'),
        '[ "$(echo $MARKS | md5sum)" = "' . md5(implode(' ', $words) . "\n") . '  -" ]', "( for DO in look write; do\n" . $parity . <<<'SH'
          for K in $MARKS; do
            AT=${K%:*}; HEX=${K#*:}; LEN=$(( ${#HEX} / 2 ))
            if [ $DO = look ]; then
              dd if=$PART of=$SAVE-$AT.old iflag=skip_bytes,count_bytes skip=$AT count=$LEN &&
              printf "$(echo $HEX | sed 's/../\\x&/g')" > $SAVE-$AT.new &&
              [ "$(od -An -v -tx1 $SAVE-$AT.new | tr -d ' \n')" = $HEX ] || exit
            else
              dd if=$SAVE-$AT.new of=$PART bs=64K oflag=seek_bytes seek=$AT conv=fdatasync || exit
            fi
            NOW=$(dd if=$PART iflag=skip_bytes,count_bytes skip=$AT count=$LEN status=none |
              od -An -v -tx1 | tr -d ' \n')
            [ "$NOW" = $HEX ] || { [ $DO = look ] && [ ${#NOW} = ${#HEX} ] &&
              [ -z "${NOW//0/}" ]; } || exit
          done; done )
        SH, $last], 'N PART MARKS SAVE')]];
}

/**
 * The way back for the header of an encrypted disk, from the file in the data folder (or the one downloaded): laid out — it is this disk's, by its uuid —, what stands there now saved, written back.
 * [] when none is kept, when it is over (`over`), or when a whole header of another disk stands there: what happened then, nobody can say. Fetched first, while the array runs: with the array stopped the data folder's pool
 * isn't there. cryptsetup asks and wants a typed YES: left as it is — and always the right answer, for the block has compared before: a header that can still be read must have this uuid AND this
 * main key's checksum. A new password leaves both, `cryptsetup reencrypt` leaves the uuid only, and the old header would then turn every file into noise. cryptsetup writes even when it only reads
 * (LUKS2 with one copy broken: luksUUID, luksDump, isLuks, and luksHeaderRestore before its question, 2.8.8): so it is asked about a copy in /tmp, and about the disk only to write. Then the disk is
 * compared with the file: without it a lost line would be OK. All but the file's last 4 KiB: for LUKS1 it is rounded up to whole ones, and cryptsetup writes back up to the last key slot only. `zcat`, never `gunzip` with a file's name: one letter wrong there, and it puts the only copy of the header away
 */
function hippoSheetHead(array $e): array
{
    $part = hippoSheetPart($e);
    $h = $e['head'] ?? null;
    if ($part === null || !is_array($h) || !hippoUuid((string) ($h['uuid'] ?? '')) || !empty($e['torn']['other']) || !empty($e['over']) || !in_array($e['uuid'] ?? '', ['', $h['uuid']], true)) {
        return [];
    }
    $base = hippoSheetName($e);
    $file = hippoHeadFile((string) $e['id']);
    $dir = dirname($file);
    $good = "GOOD=/tmp/$base";
    $mine = "[ \"\$(cryptsetup luksUUID \$GOOD-header)\" = {$h['uuid']} ]";
    $give = ['cryptsetup luksHeaderRestore $PART --header-backup-file $GOOD-header', 'blockdev --flushbufs $PART'];
    $give = ($e['place'] ?? '') === 'data' ? ['( ' . hippoSheetParity('  ') . "\n  " . implode(" &&\n  ", $give) . ' )'] : $give;
    return [['fetch', hippoSheetRun(['HEADER=' . (preg_match('#^[\w./-]+$#D', $dir) ? $dir : shellQuote($dir)), $good, '(umask 077; zcat "$HEADER/' . basename($file) . '" > $GOOD-header)', $mine], 'HEADER GOOD')],
            ['save', hippoSheetRun([...$part, $good, "SAVE=/boot/$base-\$(date +%Y%m%d-%H%M%S)", $mine, 'head -c $(stat -c %s $GOOD-header) $PART > $SAVE-header.img'], 'N PART GOOD SAVE')],
            ['head', hippoSheetRun([...$part, $good, "( $mine", 'blockdev --flushbufs $PART', hippoSheetPartReads(), hippoSheetKnown($h['uuid'], hippoOwn($e)['besides'], '$PART', 'false'), <<<'SH'
                ( umask 077; trap 'rm -f $GOOD-now' EXIT
                  KEY() {
                    cryptsetup luksDump $1 | sed -n '/^UUID:/p;/^MK /,/^UUID:/p;/^Digests:/,$p'
                  }
                  head -c $(stat -c %s $GOOD-header) $PART > $GOOD-now || exit
                  OLD=$(KEY $GOOD-header); [[ $OLD = *igest:* ]] || exit
                  cryptsetup isLuks $GOOD-now
                  [ $? = 1 ] || [ "$(KEY $GOOD-now)" = "$OLD" ] ) ) </dev/null
                SH, ...$give, 'cmp -n $(($(stat -c %s $GOOD-header) - 4096)) $GOOD-header $PART', 'rm -f $GOOD-header'], 'N PART GOOD', true)]];
}

/**
 * The first steps of a block that goes to the partition a disk's data lies in: it is named and has exactly its size. An array disk's through md, so that parity learns of it (tried on Unraid 7.4.1
 * with the array running) — and that name belongs to a place, not to a disk: the kernel is asked whether the disk with this serial is there,
 * and only after the device itself has answered: with the array stopped there is none, the block stops, and nobody reads /proc/mdstat then (hippoOpStopped() says what that does). A pool disk's by its serial. Null: it can't be named for sure
 */
function hippoSheetPart(array $e): ?array
{
    $size = (int) ($e['psize'] ?? 0);
    $byid = (string) ($e['byid'] ?? '');
    $check = "[ \"\$(blockdev --getsize64 \$PART)\" = $size ]";
    return match (true) {
        $size <= 0 || (int) ($e['part'] ?? 1) < 1 || hippoSheetName($e) === null => null,
        ($e['place'] ?? '') === 'data' && (int) ($e['part'] ?? 1) !== 1 => null,             // a pool's disk that went into the array: what the record has of it stood in another partition than the array's
        ($e['place'] ?? '') === 'data' => preg_match('/^md(\d{1,2})(p1)?$/D', (string) ($e['md'] ?? ''), $m) && ($e['name'] ?? '') === "disk$m[1]" && preg_match('/^[\w.:+=-]{4,120}$/D', (string) ($e['id'] ?? ''))
            ? ["N=$m[1]", 'PART=/dev/md${N}' . ($m[2] ?? ''), $check, "grep -qxF \"rdevId.\$N={$e['id']}\" /proc/mdstat"] : null,
        ($e['place'] ?? '') === 'pool' && hippoSafe($byid) => ["PART=/dev/disk/by-id/$byid-part" . (int) ($e['part'] ?? 1), $check],
        default => null,
    };
}

/** A name of /dev/disk/by-id that can stand in a command as it is */
function hippoSafe(string $byid): bool
{
    return (bool) preg_match('/^(?:ata|nvme|scsi|usb|virtio|mmc)-[A-Za-z0-9][\w.:+=-]{2,120}$/D', $byid) && !preg_match('/-part\d+$/D', $byid);
}
