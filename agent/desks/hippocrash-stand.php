<?php
declare(strict_types=1);

/*
 * Dr. Hippocrash: ONE state a disk, and ONE way from it. Whatever he says of a partition table — the consultation's board, the disk's file, the sheet, the operating table, the reception — comes from here, with the array running
 * (hippoFileNow()) and stopped (hippoOpState()). No page works anything out for itself: two places that do will sooner or later say two things.
 *
 *   hippoProof()      what stands on the disk: is the record's file system still where the record has it, and does today's table lead to one? He looks, and asks nobody «was that you». The same at every examination, on well and on ill
 *                     disks, and before every operation; it only reads
 *   hippoProofNo()    why he doesn't operate by that
 *   hippoFileStands() the state (hippocrash-file.php): none | ok | gone | lag | alike | changed | mark
 *   hippoWay()        what there is to do then: operate | sheet | forum | examine | restart | wait | null
 *   hippoMayStart()   the array stopped: may it be started, or what comes first
 */

/** The file systems he can read himself: a checksum, or a folder that has to lie just there, speaks for each (hippoWhyLives()). Of any other he knows a name and a number */
const HIPPO_READS = ['xfs', 'btrfs', 'zfs', 'luks'];
/** … and those the sheet's blocks were tried with besides. An NTFS or exFAT begins like a partition table, and there the blocks stop by themselves */
const HIPPO_HANDS = ['ext2', 'ext3', 'ext4'];

/** What speaks against an operation only now */
const HIPPO_LATER = ['test', 'mute', 'unread'];

/** Do the sheet's blocks go through with this file system at all. One nobody knows the name of: they ask the disk */
function hippoHands(array $e): bool
{
    return !empty($e['luks']) || in_array((string) ($e['fs'] ?? ''), ['', 'auto', ...HIPPO_READS, ...HIPPO_HANDS], true);
}

/**
 * $e: a disk's entry with a good table, $k: hippoKernel(), $t: today's table, null: none, $spare: a GPT's second copy, as it stands at the disk's end. Null: the disk didn't answer.
 *   own    the record's file system, where the record has it: whole · bare: only its mark is gone, and that one the sheet brings back · no: it isn't there · null: it is of a kind he can't read
 *   fits   it is no longer than its partition was. An encrypted one never says how long it is: one as long as it was is whole, a longer one was made so by somebody — and that the second copy of a GPT still tells when the first is
 *          lost, and the kernel, as long as it works with the partitions from before
 *   moved  that very file system begins somewhere else by now (a partition editor moves it whole): what still stands at its old place is a shell of it, as whole as it looks, and with the record's table back the files would be lost
 *   torn   its second sign, farther in, isn't where it belongs (hippoSecond()): it was moved, and no table and no kernel knows of the other place any more — or it is damaged
 *   newer  where no GPT begins the disk, a whole second copy of one stands at its end, and it isn't the record's: somebody has divided the disk anew since, and only the beginning of that got lost
 *   leads  where a table that isn't the record's leads: same: to that very file system, it fits in, and the partition has the number Unraid mounts — so nothing happened, whatever else is different (a signature, a number, a name) ·
 *          else: something stands there that the record doesn't know · nowhere. Null: there is none, or it is the good one
 *
 * @return array{own: ?string, fits: bool, moved: bool, torn: bool, newer: bool, leads: ?string}|null
 */
function hippoProof(array $e, array $k, ?array $t, ?array $spare = null): ?array
{
    $good = $e['table'];
    [, $from, $size] = array_column($good['parts'], null, 0)[(int) ($e['part'] ?? 1)] ?? [0, 0, 0];
    $fs = !empty($e['luks']) ? 'luks' : (string) ($e['fs'] ?? '');
    $uuid = hippoWhyPlain((string) ($e['uuid'] ?? ''));
    $mute = 0;                                                  // at how many places it didn't answer
    $on = function (int $start, array $marks = []) use ($k, &$mute): callable {
        return function (int $at, int $n) use ($k, $start, $marks, &$mute): ?string {
            if ($start + $at + $n > $k['size']) {
                return null;
            }
            [$exit, $out] = hippoAsk('spot', $k['dev'], ['at' => $start + $at, 'n' => $n]);
            if ($exit !== 0 || strlen($out) !== $n) {
                $mute++;
            }
            foreach ($mute > 0 ? [] : $marks as [$place, $hex]) {
                $mark = (string) @hex2bin($hex);                    // … with the record's marks back in their places, in memory alone: just what the sheet's block would do, and only where nothing stands
                $out = $place >= $at && $place + strlen($mark) <= $at + $n && trim(substr($out, $place - $at, strlen($mark)), "\0") === '' ? substr_replace($out, $mark, $place - $at, strlen($mark)) : $out;
            }
            return $mute > 0 ? null : $out;
        };
    };
    $s = $size > 0 && $from + $size <= $k['size'] ? hippoWhyStands($on($from), $size) : null;
    $fs = in_array($fs, ['', 'auto'], true) ? (string) hippoWhyLives($s) : $fs;
    $kind = in_array($fs, HIPPO_HANDS, true) ? 'ext' : $fs;
    // is it that very one: true · false · null: of its kind, and more he can't read (a btrfs with a checksum he doesn't reckon among them). An ext's number stands 1128 bytes into it
    $number = fn (?array $s, int $start): string => $kind === 'ext' ? bin2hex(substr((string) $on($start)(0, 4096), 1128, 16)) : hippoWhyUuid($s, $fs);
    $is = function (?array $s) use ($fs, $kind, $uuid): ?bool {
        if (in_array($fs, HIPPO_READS, true) && !($fs === 'btrfs' && ($s['btrfs'] ?? null) !== null && $s['btrfs']['good'] === null)) {
            return $uuid !== '' && hippoWhyLives($s) === $fs && hippoWhyUuid($s, $fs) === $uuid;
        }
        return in_array($kind, hippoWhySigns($s), true) && in_array(hippoWhyUuid($s, $fs), ['', $uuid], true) ? null : false;
    };
    $own = [1 => 'whole', 0 => 'no', -1 => null][(int) ($is($s) ?? -1)];
    $marks = array_filter((array) ($e['marks'] ?? []), fn ($m): bool => is_array($m) && is_int($m[0] ?? null) && is_string($m[1] ?? null));
    if ($own === 'no' && $s !== null && $marks && $is($back = hippoWhyStands($on($from, $marks), $size)) !== false) {
        [$own, $s] = ['bare', $back];
    }
    $need = hippoWhyBytes($s, $fs);
    $long = fn (array $parts): int => max([0, ...array_map(fn (array $p): int => $p[1] === $from ? $p[2] : 0, array_map('array_values', array_values($parts)))]);
    $spare = ($spare['key'] ?? null) === $good['key'] ? null : $spare;
    $once = max($long($t['parts'] ?? []), $long($spare['parts'] ?? []), $long($k['parts']));
    $others = array_map(fn (array $p): array => [$p[1], $p[2]], array_filter($good['parts'], fn (array $p): bool => $p[1] !== $from));
    // every place a partition has today that the record has none at: by the table, by a GPT's second copy, and by the kernel, which may still work with the table of before the accident
    $moved = false;
    $there = [];
    foreach ([...array_values($t['parts'] ?? []), ...array_values($spare['parts'] ?? []), ...array_values($k['parts'])] as $p) {
        [, $at, $len] = array_values($p);
        if ($at !== $from && $at < $k['size'] && !in_array([$at, $len], $others, true) && !array_key_exists("$at $len", $there)) {
            $there["$at $len"] = $x = hippoWhyStands($on($at), min($len, $k['size'] - $at));
            $moved = $moved || $is($x) === true || $is($x) === null && $uuid !== '' && $number($x, $at) === $uuid;
        }
    }
    $torn = in_array($own, ['whole', 'bare'], true) && !hippoSecond($s, $fs, $uuid, $size, $on($from));
    $fits = $fs === 'luks' ? $once <= $size : $need !== null && $need <= $size;
    $leads = null;
    if ($t !== null && $t['key'] !== $good['key']) {
        $leads = 'nowhere';
        $known = array_filter([$uuid, ...array_map(fn (array $b): string => hippoWhyPlain((string) $b[0]), hippoOwn($e)['besides'])]);
        $kinds = [$kind, ...array_map(fn (array $b): string => in_array($b[1], HIPPO_HANDS, true) ? 'ext' : (string) (array_search($b[1], HIPPO_TYPES, true) ?: $b[1]), hippoOwn($e)['besides'])];
        foreach ($t['parts'] as [$n, $at, $len]) {
            $x = $at === $from ? $s : ($there["$at $len"] ?? null);
            $len = min($len, $k['size'] - $at);
            if ($at === $from ? $own !== 'no' : $is($x) === true || $is($x) === null && $uuid !== '' && $number($x, $at) === $uuid) {
                // cut short it can't be mounted, and under another number Unraid doesn't look for it: then it leads nowhere. One that doesn't say how long it is fits where the partition is no shorter than it was
                $bytes = hippoWhyBytes($x, $fs);
                if ($n === (int) ($e['part'] ?? 1) && ($bytes === null ? $len >= $size : $len >= $bytes)) {
                    $leads = 'same';
                    break;
                }
                continue;
            }
            if (in_array([$at, $len], $others, true)) {
                continue;                       // the record's other partitions are where they were: nothing new
            }
            // what the record knows by its number, or by its kind where it goes by none, is no stranger: a part of the old one shows through at another beginning
            // … and where the record's own stands whole, a stranger is only who begins there too: a label at a partition's end, a second copy farther in, are what is left of one from before
            $signs = $own === 'whole' && $fits && !$moved && !$torn ? hippoWhyBegins($x) : hippoWhySigns($x);
            $strange = array_filter($signs, fn (string $y): bool => ($u = hippoWhyUuid($x, $y)) !== '' ? !in_array($u, $known, true) : !in_array($y, $kinds, true));
            $leads = $strange ? 'else' : $leads;
        }
    }
    $newer = ($t === null || $t['label'] === 'mbr' && $t['key'] !== $good['key']) && $spare !== null && !($good['label'] === 'mbr' && ($good['over'] ?? $spare['head']) === $spare['head']);
    return $mute > 0 ? null : ['own' => $own, 'fits' => $fits, 'moved' => $moved, 'torn' => $torn, 'newer' => $newer, 'leads' => $leads];
}

/**
 * Does a second sign of this file system, farther in, stand where it belongs as well. Somebody who moves a partition a little to the right leaves the old beginning behind, whole — but what comes after it is overwritten with itself,
 * shifted: XFS's superblock of the second allocation group, btrfs's copy at 64 MiB, ZFS's third label (its sum holds at its own place alone; the fourth's place could hold the third, moved by just one label) are then not there. Moved
 * farther than that sign, both stand; and an encrypted one has none, nor has an XFS of a single allocation group, neither do ext2 to ext4 get asked: that stays unknown. $read(offset, count) from its beginning on, always 4 KiB and their multiples
 */
function hippoSecond(?array $s, string $fs, string $uuid, int $size, callable $read): bool
{
    $at = match ($fs) {
        'xfs' => ($s['xfs']['second'] ?? 0) >= ($s['xfs']['bytes'] ?? PHP_INT_MAX) ? null : $s['xfs']['second'] ?? 0,
        'btrfs' => min($size, $s['btrfs']['bytes'] ?? $size) > 64 * HIPPO_MIB + 4096 ? 64 * HIPPO_MIB : null,
        'zfs' => 0,
        default => null,
    };
    if ($at === null || $fs === 'zfs') {
        return $at === null || ($s['zfs'][2]['pool'] ?? '') === $uuid;
    }
    return $at > 0 && $at + 4096 <= $size && bin2hex(substr((string) $read($at, 4096), 32, 16)) === $uuid;       // … 4 KiB: a disk of such sectors gives no less
}

/**
 * Why he doesn't operate by what stands there, null: he may.
 *   mine   today's table leads to the record's own file system: there is nothing to bring back · other: to something else, which the good table would take its place from · fs: he can't read this kind, so he proves nothing; the sheet's blocks
 *   ask blkid · bare: the mark is missing too, and that one only the sheet brings back · proof: nothing of it is there any more · long: the record's partition is an old one: it would cut the file system, or that lies somewhere else today ·
 *   torn: its second sign is missing (hippoProof()) · unread: at the last examination the disk didn't answer where he has to look for that
 * $refused: Unraid doesn't take a disk with today's table, though it leads to the right place: then the good one is worth bringing back
 */
function hippoProofNo(array $p, bool $refused = false): ?string
{
    return match (true) {
        !empty($p['unread']) => 'unread',
        ($p['leads'] ?? null) === 'same' && !$refused => 'mine',
        ($p['leads'] ?? null) === 'else', !empty($p['newer']) => 'other',
        $p['moved'] => 'long',
        !empty($p['torn']) => 'torn',
        $p['own'] === null => 'fs',
        $p['own'] !== 'whole' => $p['own'] === 'bare' ? 'bare' : 'proof',
        !$p['fits'] => 'long',
        default => null,
    };
}

/**
 * Where the other table of an entry (`new`) leads. Written down before 2.2.0 nobody asked that: by what stood in the partition he read then, and of an array disk that was the array's own device, which a foreign table doesn't move. So
 * that says nothing: null, and the next examination will. A parity disk's leads to no file anyway
 */
function hippoLeads(array $e): ?string
{
    $seen = (string) ($e['new']['with']['uuid'] ?? '');
    return match (true) {
        in_array($e['new']['leads'] ?? null, ['same', 'else'], true) => $e['new']['leads'],
        ($e['place'] ?? '') === 'parity', $seen !== '' && $seen !== (string) ($e['uuid'] ?? '') => 'else',
        ($e['new']['leads'] ?? null) === 'nowhere' => 'nowhere',
        default => $seen !== '' && ($e['place'] ?? '') === 'pool' ? 'same' : null,
    };
}

/** This start of the array: the server's, and the last line of the office's event scripts. Unlike hippoWhyStart() it stays the same when a parity check begins */
function hippoRun(): string
{
    $lines = explode("\n", trim((string) @file_get_contents($GLOBALS['hippoEvents'] ?? WATCH_ARRAY_EVENTS, false, null, 0, 8192)));
    return hippoBoot() . ' ' . end($lines);
}

/**
 * What there is to do about a disk in this state, by everybody who speaks of it. $cant: why he wouldn't operate (hippoOpCant()), $sheet: has the sheet blocks for its table, $head: … and for its key area, which is broken too
 *   null     nothing                                            · operate  the operating table
 *   sheet    by hand: the blocks go through, and he wouldn't    · forum    neither of them helps: somebody who knows more
 *   examine  the next examination tells more                    · restart  the good table is there, and only the server doesn't know
 *   wait     Unraid builds this disk anew: whatever its table is now, Unraid writes its own
 *   again    he can, as soon as what is in the way now is over: a self-test, something that still holds the disk, a cable
 */
function hippoWay(string $state, ?string $cant, bool $sheet, bool $head = false): ?string
{
    return match (true) {
        $state === 'lag' => 'restart',
        $state === 'asked' => 'examine',
        !in_array($state, ['gone', 'changed'], true) => null,
        $cant === 'placed' => 'wait',
        $state === 'changed' => 'forum',                // … to something that stands there today: the good table would take its place from it
        $cant === null => 'operate',
        in_array($cant, ['examine', 'moved', 'flash'], true) => 'examine',
        in_array($cant, HIPPO_LATER, true) || str_starts_with($cant, 'held') => 'again',
        default => $sheet && (in_array($cant, ['fs', 'bare', 'early'], true) || $cant === 'proof' && $head) ? 'sheet' : 'forum',
    };
}

/**
 * The array is stopped: may it be started? {do, name, pools}. Whatever comes first: one answer for the whole page, for «start it» at one disk would send the user into the next one's trouble.
 *   wait     he works right now, or has just been asked to, or the array starts or stops: whatever he knew before says nothing ($job)
 *   look     nobody has looked at the disks yet, or at this one, or since an operation was broken off (name) · missing  an ill disk has no place now, or isn't there: not without it (name)
 *   first    this one first (name): he can help, or the sheet · ask      an array disk is ill, and neither can: not before somebody knows more (name). Unraid would perhaps build it anew.
 *            own: it was laid out anew and has another file system — if that was the user, all is well, and «That was me» is asked while the array runs
 *   new      Unraid takes one of the record's for a new one, and empties such a disk as soon as the array starts (name) · restart  once, then
 *   unsure   he couldn't look at this one (name): what only the user can know decides, and that is said
 *   start    yes: every disk of the array was looked at since it was stopped, and is well. pools: one that is ill, or that he couldn't look at, can't be mounted then, and nothing is written to it — as long as nobody presses «Format»
 *            there · none: he never examined these, and says so
 * «Start» is never what is left over: a state or a reason nobody has thought of here is `unsure` (testHippoMayStart asks all there are)
 * $rows: hippoOpState()'s disks, $away: its `away`, $bad: the operation that went wrong and nobody looked at since (hippoOpBad()): broken off — he looks first; else its disk comes first, however well it seems.
 * $job: wait, or look — his last one was ended before it could say how the disks are
 */
function hippoMayStart(array $rows, array $away, bool $looked, ?array $bad = null, ?string $job = null): array
{
    $of = [];
    foreach ($rows as $r) {
        $of[hippoStartSays($r)][] = $r['name'];
    }
    $anew = array_column(array_filter($rows, fn (array $r): bool => $r['state'] === 'changed'), 'name');
    foreach (['look', 'operate', 'sheet', 'held', 'new', 'ask', 'restart', 'unsure'] as $k) {
        $$k = $of[$k][0] ?? null;
    }
    $first = $operate ?? $sheet ?? $held;
    return match (true) {
        $job === 'wait' => ['do' => 'wait'],
        !empty($bad['broken']) => ['do' => 'look', 'name' => $bad['name']],
        !$looked || $job !== null => ['do' => 'look'],
        $away !== [] => ['do' => 'missing', 'name' => $away[0]['name']],
        $bad !== null => ['do' => 'first', 'name' => $bad['name']],
        $look !== null => ['do' => 'look', 'name' => $look],
        $first !== null => ['do' => 'first', 'name' => $first],
        $new !== null => ['do' => 'new', 'name' => $new],
        $ask !== null => ['do' => 'ask', 'name' => $ask] + (in_array($ask, $anew, true) ? ['own' => true] : []),
        $restart !== null => ['do' => 'restart'],
        $unsure !== null => ['do' => 'unsure', 'name' => $unsure],
        default => ['do' => 'start', 'pools' => $of['pool'] ?? [], 'none' => $of['none'] ?? []],
    };
}

/** What one disk says of starting the array: `well`, or in whose place of hippoMayStart() it stands */
function hippoStartSays(array $r): string
{
    $alone = $r['place'] === 'pool' && $r['mates'] < 2;             // (what a pool of several makes of a start without this one nobody has tried)
    $cant = (string) $r['cant'];
    return match ($r['state']) {
        'ok', 'alike' => 'well',
        'none' => $alone ? 'well' : 'none',
        'unseen' => 'look',
        'lag' => 'restart',
        'gone', 'changed' => ['wait' => 'well', 'operate' => 'operate', 'again' => 'operate', 'sheet' => 'sheet'][$r['todo'] ?? ''] ?? ($cant === 'new' ? 'new' : ($alone ? 'pool' : 'ask')),
        'unknown' => match (true) {
            str_starts_with($cant, 'held') => 'held',               // he is told to let go of it with the array stopped
            $cant === 'placed' => 'well',                           // whatever is on it, Unraid writes it anew
            $cant === 'new' => 'new',
            default => $alone ? 'pool' : 'unsure',
        },
        default => 'unsure',
    };
}
