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
 *   hippoProofLess()  what is missing though the table is good
 *   hippoWay()        what there is to do then: operate | sheet | forum | examine | restart | wait | null
 *   hippoRestartFirst() may the server be restarted, or which disk comes first — with the array running and stopped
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
 * The good table stands there, or another one that leads to the same files — and is the disk well, then? Null: what it leads to was found; else what is missing, in hippoProofNo()'s words. $p: hippoProof(), $alone: its pool has no other disk.
 *   A kind he can't read counts as found: its sign and its number are there. Of a record without a number nobody can say what belongs there. Where another table leads to the same files, they may lie elsewhere by now, and be longer; and a disk
 *   of a pool of several says how long the whole pool is, never how long it is itself
 */
function hippoProofLess(array $e, array $p, bool $alone): ?string
{
    $same = ($p['leads'] ?? null) === 'same';
    if (($e['uuid'] ?? '') === '' || $same && !empty($p['moved'])) {
        return null;
    }
    $no = hippoProofNo(['leads' => null] + ($same || !$alone ? ['fits' => true] : []) + $p + ['own' => null, 'fits' => true, 'moved' => false]);
    return $no === 'fs' ? null : $no;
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
        default => $sheet && (in_array($cant, ['fs', 'bare', 'early'], true) || in_array($cant, ['proof', 'keys'], true) && $head) ? 'sheet' : 'forum',
    };
}

/**
 * Nobody here can help, and nobody knows what is left of the files: may it be said that they have a chance as long as nothing is written to the disk. Not of a disk with faults, for every hour takes something from that one; not of one
 * whose key area is lost; nor of one that Unraid itself will write to, or that is well; nor of one of several ($mates), for the others may have them all
 */
function hippoHope(string $state, ?string $todo, ?string $cant, ?string $head, int $mates): bool
{
    return $mates < 2 && in_array($state, ['gone', 'mark'], true) && $todo === 'forum' && !in_array($cant, ['errors', 'keys', 'new', 'placed', 'assigned', 'mine'], true) && !in_array($head, ['lost', 'other'], true);
}

/**
 * May the server be restarted once? It forgets then what it still knows of a disk whose table, mark or key area is gone. So only when every disk is known to be well; else the names of those that come first. One answer for the board, the
 * operation's card, the operating table and the notice, whether the array runs or not. $disks: [{name, state: hippoFileStands(), sure: nothing else is open about it}]
 */
function hippoRestartFirst(array $disks): array
{
    return array_values(array_map('strval', array_column(array_filter($disks, fn (array $x): bool => !$x['sure'] || !in_array($x['state'], ['ok', 'alike', 'lag', 'none'], true)), 'name')));
}

/**
 * … asked with the array running: every disk by what the last examination found on it ($now: hippoFileNow()). Not sure: nobody has examined it, or only an older version, or it didn't answer then · its file system or its key area
 * wasn't found · a partition is missing that the server may start from · Unraid counts errors on it. One that Unraid has shut off is no reason against it: parity stands in for it, before and after.
 * Where the answer isn't the one with the array stopped (hippoRestartStops()), it has its reason: one he never examined, or only an older version — while the array runs one click settles it, and with the array stopped he looks for
 * himself, and where he has no record there is no examination to wait for, so that is said and no more; one that is being built anew — that runs, and a restart would break it off, while with the array stopped it stands still already
 */
function hippoRestartRuns(array $now): array
{
    return hippoRestartFirst(array_map(function (string|int $name, array $x): array {
        $e = $x['e'];
        $well = fn (): bool => $e !== null && !empty($e['ran']) && !$x['mute'] && in_array($x['head'], [null, 'half'], true) && !(hippoLacks($e) !== [] && !empty($e['boots'])) && ($e['table'] === null || hippoProofLess($e, (array) ($e['proof'] ?? ['unread' => true]), max((int) $x['d']['mates'], (int) ($e['mates'] ?? 1)) < 2) === null);
        $off = $x['d']['place'] === 'data' && ($x['d']['status'] ?? '') === 'DISK_DSBL';
        return ['name' => (string) $name, 'state' => $x['state'], 'sure' => $x['d']['place'] === 'parity' || $off || $x['cant'] !== 'placed' && !hippoExamOut($x['d']) && $well()];
    }, array_keys($now), $now));
}

/**
 * … and what is to be done about those that come first ($first: hippoRestartRuns()), beside the board each may have of its own. exam: an examination may settle it — never said of a disk that every examination leaves out (hippoExamOut()) ·
 * stuck: it may not, and nothing else on the page helps: the forum, with the diagnostics
 */
function hippoRestartWay(array $now, array $first): array
{
    $of = array_map(function (string $n) use ($now): array {
        $x = $now[$n];
        $calm = $x['head'] === null && in_array($x['state'], ['ok', 'lag', 'alike', 'none', 'asked'], true);
        $exam = $calm && !hippoExamOut($x['d']) && $x['cant'] !== 'placed' && ($x['mute'] || empty($x['e']['ran']) || !isset($x['e']['proof']) || in_array($x['state'], ['none', 'asked'], true));
        return ['exam' => $exam, 'stuck' => $calm && (!$exam || $x['mute'])];
    }, $first);
    return array_keys(array_filter(['exam' => in_array(true, array_column($of, 'exam'), true), 'stuck' => in_array(true, array_column($of, 'stuck'), true)]));
}

/** … and with it stopped: by the last look. One Unraid has its own word for (hippoOpPlaces()) is lost by no restart, unless it isn't the disk that belongs there; nor is one he never examined — that he says besides. $rows: hippoOpState()'s disks */
function hippoRestartStops(array $rows, array $places): array
{
    $there = array_column($places, 'how', 'name');
    return [...hippoRestartFirst(array_map(fn (array $r): array => ['name' => $r['name'], 'state' => in_array(hippoStartSays($r, $there[$r['name']] ?? ''), ['well', 'none'], true) ? 'ok' : $r['state'], 'sure' => true], $rows)),
            ...array_map('strval', array_keys(array_intersect($there, ['absent', 'swapped'])))];
}

/**
 * The array is stopped: may it be started? {do, name}. One answer for the whole page, for «start it» at one disk would send the user into the next one's trouble.
 * «start» is never what is left over: it is said only when every line of $proven holds. Whatever nobody has thought of is `unknown`, and that is no yes (testHippoMayStart, testHippoPairs).
 *   settle   he has just written, and Unraid still reads that disk anew: what it says of its places for so long is from before (HIPPO_OP_SETTLE, hippoOpState())
 *   wait     he works right now, or has just been asked to, or the array starts or stops: whatever he knew before says nothing ($job)
 *   look     nobody has looked at the disks yet, or at this one, or since a job of his was broken off. name: … and something is known to be wrong already
 *   missing  an ill disk has no place now, or isn't there: not without it
 *   first    this one first: he can help, or the sheet · ask  neither can: not before somebody knows more. own: another file system is there, or none — if the user did that, all is well
 *   new      Unraid takes one of the record's for a new one, and empties such a disk as soon as the array starts
 *   swapped, absent  another disk is in this place, or none (pool: of a pool)
 *   restart  once, then · later: it would take one, and this disk comes first
 *   unsure   he couldn't look at this one: what only the user can know decides, and that is said
 *   wanted   Unraid changes something then, and that may be just what the user wants. what: {empties | emulated | rebuilds: names}
 *   main     Unraid says something about the start that he can't put into words: to be read there first
 * else, beside missing, swapped, absent and later: what is to be done when that isn't possible, or not meant (hippoStartElse())
 *   start    yes. pools: one that is ill, or that he couldn't look at, can't be mounted then, and nothing is written to it — as long as nobody presses «Format» there · none: he never examined these, and says so
 * $rows: hippoOpState()'s disks, $away: its `away`, $places: hippoOpPlaces(), $md: Unraid's own word for the array (mdState), $bad: the operation that went wrong and nobody looked at since (hippoOpBad()): broken off — he looks first; else
 * its disk comes first, however well it seems. $job: wait, or look — his last one was ended before it could say how the disks are; $on: the disk it was about
 */
function hippoMayStart(array $rows, array $away, array $places, string $md, bool $looked, ?array $bad = null, ?string $job = null, string $on = ''): array
{
    $of = $how = [];
    foreach ($places as $x) {
        $how[$x['how']][] = $x['name'];
    }
    $there = array_column($places, null, 'name');
    foreach ($rows as $r) {
        $of[hippoStartSays($r, $there[$r['name']]['how'] ?? '')][] = $r['name'];
    }
    $proven = [
        $job === null && $looked && $bad === null,                          // no job runs, none was broken off, and he has looked since the array was stopped
        $md === 'STOPPED' && $places === [],                                // Unraid itself changes nothing then, at no place
        $away === [],                                                       // no ill disk is missing
        array_diff(array_keys($of), ['well', 'none', 'pool']) === [],       // every disk that is there: its table good, what it leads to found — or never examined, or a pool nobody can help, and that is said
    ];
    $wanted = array_intersect_key($how, ['empties' => 1, 'emulated' => 1, 'rebuilds' => 1]);
    $wants = [$proven[0], $md === 'STOPPED' || $md === 'RECON_DISK' && isset($how['rebuilds']), $how !== [] && $wanted === $how, $proven[2], $proven[3]];
    $all = fn (array $of): bool => !in_array(false, $of, true);
    $besides = ['pools' => $of['pool'] ?? [], 'none' => $of['none'] ?? []];
    $name = fn (string ...$ks): ?array => ($x = array_merge([], ...array_map(fn (string $k): array => $of[$k] ?? $how[$k] ?? [], $ks))) ? ['name' => $x[0]] : null;
    $ill = [...array_column($away, 'name'), ...array_column(array_filter($rows, fn (array $r): bool => !empty($r['hurt'])), 'name')];
    $own = fn (string $n): array => array_filter($rows, fn (array $r): bool => $r['name'] === $n && ($r['state'] === 'changed' || $r['cant'] === 'proof' && $r['state'] === 'mark')) ? ['own' => true] : [];
    $first = hippoRestartStops($rows, $places);
    $unseen = array_column(array_filter($rows, fn (array $r): bool => $r['state'] === 'none' && !isset($there[$r['name']])), 'name');
    $else = fn (string $n): array => ['else' => [hippoStartElse($places, $there[$n], $proven[0] && $proven[2] && $proven[3], $md)]];
    return match (true) {
        $job === 'wait' => ['do' => 'wait'],
        !empty($bad['broken']) => ['do' => 'look', 'name' => $bad['name']],
        $job !== null => ['do' => 'look', 'name' => $on],
        !$looked => ['do' => 'look'] + ($ill ? ['name' => $ill[0]] : []),
        $away !== [] => ['do' => 'missing', 'name' => $away[0]['name'], 'else' => ['stuck']],
        $bad !== null => ['do' => 'first', 'name' => $bad['name']],
        ($x = $name('look')) !== null => ['do' => 'look'] + $x,
        ($x = $name('operate', 'sheet', 'held')) !== null => ['do' => 'first'] + $x,
        ($x = $name('new')) !== null => ['do' => 'new'] + $x,
        ($x = $name('ask')) !== null => ['do' => 'ask'] + $x + $own($x['name']),
        ($x = $name('swapped') ?? $name('absent')) !== null => ['do' => isset($how['swapped']) ? 'swapped' : 'absent'] + $x + ($there[$x['name']]['place'] === 'pool' ? ['pool' => true] : []) + $else($x['name']) + $besides,
        isset($of['restart']) => $first === [] ? ['do' => 'restart', 'none' => $unseen] : ['do' => 'later', 'name' => $first[0], 'else' => ['stuck']],
        ($x = $name('unsure')) !== null && $wanted === $how => ['do' => 'unsure'] + $x,       // (what Unraid has to say comes before «start it if all was well»)
        $all($wants) => ['do' => 'wanted', 'what' => $wanted] + $besides,
        !$proven[1] => ['do' => 'main'],
        $all($proven) => ['do' => 'start'] + $besides,
        default => ['do' => 'unknown'],
    };
}

/**
 * A disk is missing, or another one is in its place, and that is meant, or can't be helped: what then. $x: its place (hippoOpPlaces()), $calm: nothing else speaks against the start.
 *   parity  Unraid starts without it, and parity stands in for it · meant  Unraid builds its files anew on the other one — both only where this is all there is, and Unraid says just that (mdState)
 *   files   without a working parity disk its files are missing then · read  whatever Unraid makes of it stands on its own page · stuck  something else speaks against the start as well: the forum
 */
function hippoStartElse(array $places, array $x, bool $calm, string $md): string
{
    return match (true) {
        !$calm => 'stuck',
        count($places) > 1 => 'read',
        $x['how'] === 'absent' && ($x['parity'] ?? null) === false => 'files',
        $x['how'] === 'absent' && ($x['parity'] ?? null) === true && $md === 'DISABLE_DISK' => 'parity',
        $x['how'] === 'swapped' && ($x['parity'] ?? null) === true && $md === 'RECON_DISK' => 'meant',
        default => 'read',
    };
}

/**
 * What one disk says of starting the array: `well`, or in whose place of hippoMayStart() it stands. $how: what Unraid does at its place then (hippoOpPlaces()). Where it empties it, builds it anew or does without it, that is asked there —
 * unless something is known to be wrong with the disk. Any other word of Unraid's makes no disk well that he couldn't read
 */
function hippoStartSays(array $r, string $how = ''): string
{
    $place = in_array($how, ['empties', 'emulated', 'rebuilds'], true);
    $alone = $r['place'] === 'pool' && $r['mates'] < 2;             // (what a pool of several makes of a start without this one nobody has tried)
    $cant = (string) $r['cant'];
    return match ($r['state']) {
        'ok', 'alike' => 'well',
        'none' => $alone || $how !== '' ? 'well' : 'none',
        'unseen' => 'look',
        'lag' => 'restart',
        'gone', 'changed', 'mark' => ['wait' => $place ? 'well' : null, 'operate' => 'operate', 'again' => 'operate', 'sheet' => 'sheet'][$r['todo'] ?? ''] ?? ($cant === 'new' ? 'new' : ($alone ? 'pool' : 'ask')),
        'unknown' => match (true) {
            str_starts_with($cant, 'held') => 'held',               // he is told to let go of it with the array stopped
            $cant === 'new' => 'new',
            $place => 'well',
            default => $alone ? 'pool' : 'unsure',
        },
        default => 'unsure',
    };
}
