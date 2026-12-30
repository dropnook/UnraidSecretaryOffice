<?php
declare(strict_types=1);

/*
 * What state a disk or a pool is in, and what must not be done now (2.0.4). Shared: the Night Watchman tells it
 * (watchman-disks.php), Dr. Hippocrash explains it, Ms. Dustdevil's «Where is what» counts its reserve with it (where.php). Read only: Unraid's own
 * disks.ini (RAM), `zpool status -j` and `btrfs device stats` of awake pools, /sys/fs/btrfs (RAM). Never a repair, never a command that changes.
 *
 * What it rests on (nothing here is a guess; recorded on Unraid 7.4.0 and 7.4.1, 2026-12-23/24, tests/fixtures/diskstate/):
 *  - Unraid's `monitor` never reads fsStatus: an unmountable disk is told by nobody. Its words are the same for a brand-new empty
 *    disk and a broken one («unsupported or no file system», «wrong or no file system»): only what was there before tells them apart.
 *    The disk itself is never read for it: a dying one stays untouched, a sleeping one asleep.
 *  - Unraid's ⟦Format⟧ is ONE button for every unmountable disk and pool at once (ArrayOperation.page, `unmountable_mask`).
 *  - OpenZFS 2.4 leaves the pool and its mirror ONLINE when a device failed while in use (FAULTED, too many errors); only
 *    a device missing at the import makes them DEGRADED. So a pool's state says nothing about its members.
 *  - OpenZFS calls a device DEGRADED instead of FAULTED when it may hold the only good copy (vdev.c, vdev_fault()).
 *  - While a resilver or a rebuild runs, a device being filled is ONLINE and nothing names it: the reserve isn't known then.
 *  - btrfs: a device that dies while in use is not `missing`, only its write errors grow; one that was away and is back has no
 *    trace at all, all its counters 0 — and lacks what was written meanwhile until a scrub has repaired it. A read-only scrub
 *    says «corrected» too: only one that finds nothing any more proves it.
 *  - Unraid 7.4.1 starts the array without a missing pool device, as long as the pool can bear it («too many wrong or missing devices»
 *    otherwise: it doesn't start, and with the devices back all is as it was). A raidz member is switched off (`zpool offline`) and its
 *    place emptied: the disk plugged in again stays out until the user assigns it to its place again, and Unraid fills it from scratch
 *    (`wipefs`, `zpool replace`). A btrfs mirror is made «single» and the device removed (`btrfs balance`, `btrfs device remove missing`),
 *    its place goes from the pool: nothing is missing any more, and nothing is mirrored. THE TWO HALVES THEN HOLD TWO STATES under the
 *    same UUID: the other one only plugged in, the pool is «Unmountable» («cannot import with misplaced devices», ⟦Format⟧ right beside it);
 *    assigned to the pool again, Unraid mounts one of the states — recorded: the older one, and what was written since was gone from sight.
 *    Which of them is the newer nothing here can tell for sure. A new disk makes a mirror again (`wipefs`, `btrfs device add`, `btrfs balance`)
 *    once the kernel has forgotten the other half (a restart); before that btrfs refuses it, and Unraid shows both places green all the same.
 *    A ZFS mirror's missing half is taken out as well (`zpool detach`); plugged in again it is left alone, assigned again Unraid empties it
 *    first and fills it from the pool (`wipefs`, `zpool attach`) — whatever was on it.
 *  - Unraid doesn't look whether a btrfs replace went well: one that btrfs gave up (no free chunk) leaves every place green, the device missing.
 */

require_once __DIR__ . '/btrfssys.php';          // the only reader below /sys/fs/btrfs

const DISKSTATE_WAIT = 600;             // the user may be at it: a disk nobody saw mounted gets its quiet line, a changed type its notification after this long
const DISKSTATE_SLACK = 10;             // how far a btrfs' generation (ZFS: transaction) may lie below the highest seen: what a power cut can cost is less
const DISKSTATE_UNSURE = 86400;         // … and such a disk is told once it stays so for a day

/** ZFS: the status' sections beside the pool's own tree => what they are here */
const DISKSTATE_SECTIONS = ['special' => 'special', 'dedup' => 'dedup', 'logs' => 'log', 'l2cache' => 'cache', 'spares' => 'spare'];
/** Without one of these the whole pool is lost (docs.unraid.net … optimize-storage/zfs-storage: «The pool becomes unreadable if lost») */
const DISKSTATE_NEEDED = ['data', 'special', 'dedup'];
/** btrfs: how many devices a profile can miss */
const DISKSTATE_PROFILES = ['single' => 0, 'dup' => 0, 'raid0' => 0, 'raid1' => 1, 'raid10' => 1, 'raid5' => 1, 'raid6' => 2, 'raid1c3' => 2, 'raid1c4' => 3];

/** A data disk Unraid emulates from parity (its own is gone, disabled or being rebuilt) */
const DISKSTATE_EMULATED = ['DISK_NP_DSBL', 'DISK_DSBL', 'DISK_DSBL_NEW', 'DISK_INVALID', 'DISK_NP_MISSING'];

/** Situation => how bad (3 lost or nearly, 2 one step from it, 1 to fix, 0 a hint; diskstateRank() lets two of them ripen). One that gets worse is told again */
const DISKSTATE_RANK = [
    'lost' => 2, 'lost_place' => 2, 'emulated' => 2, 'unsure' => 1, 'retyped' => 1, 'locked' => 0,                              // a disk that can't be mounted
    'gone' => 3, 'split' => 3, 'bare' => 2, 'last' => 2, 'btrfs' => 2, 'reserve' => 1, 'returned' => 1, 'log' => 1, 'array' => 1, 'errors' => 1, 'checksums' => 1, 'shrunk' => 1, 'idle' => 1,   // a pool's device
    'aside' => 0,
];

/*
 * The stop boards (public/lang/<code>.json, `disk.stop.*`: the office's own words, so that another desk can show them too): per
 * situation its own sentences, then what several share. THE RULE: whoever does literally what a board says never loses
 * data. First what to leave alone, then the next step. Where each sentence comes from:
 *   lost      «Never format an unmountable disk through the WebGUI!» — docs.unraid.net …/troubleshooting/common-issues/data-recovery/;
 *             a rebuilt disk holds the old one's data (…/array/replacing-disks-in-array/)
 *   check     ⟦Check⟧ on the disk's page, in maintenance mode only, its option preset to look and change nothing (-n, --readonly):
 *             DeviceInfo.page, for XFS and btrfs · parts  ZFS has no such check, a pool lacks a disk more often than it is broken:
 *             openzfs.github.io/openzfs-docs/msg/ZFS-8000-3C, -6X
 *   emptied   a new drive «will show as unmountable until you format it» — …/manage-storage/file-systems/
 *   format    «will create a file system in all Unmountable disks» — ArrayOperation.page (one button, a mask of all of them)
 *   emulated  «If you try to rebuild using an unmountable emulated drive, the new drive will also become unmountable», «Keep the
 *             original disk intact» — …/array/replacing-disks-in-array/
 *   unsure    «Do not format an unmountable drive unless you are okay with losing all the data on it» — …/file-systems/
 *   retyped   changing the type erases all data — the same page; set back to the old type it mounts again (Tower, 2026-12-23)
 *   locked    without its key an encrypted disk can't be opened — …/secure-your-server/securing-your-data/; the box «permit
 *             reformat» stands beside a wrong key: ArrayOperation.page
 *   bare      a device ZFS leaves DEGRADED may hold «the only valid copy of the data» — openzfs vdev.c, vdev_fault(); a stripe: «if any
 *             disk fails, you lose everything» — …/optimize-storage/zfs-storage/
 *   last, reserve  first the cause, then the replacement — openzfs.github.io/openzfs-docs/msg/ZFS-8000-9P
 *             (its place is empty after a start without it, and filled from scratch when it is assigned again: recorded, above)
 *   hands     from the rule: the wrong plug pulled without a reserve takes the pool down
 *   btrfs     started without it, or unassigned, Unraid removes it from the pool: recorded (above); one still attached it even erases,
 *             «delete the partition structure» — …/release-notes/6.10.0/
 *   shrunk, shrunk_zfs, old, split  recorded (above). WHICH DISK IS THE OLD ONE IS NEVER SAID, and none is ever to be erased: he can be
 *             wrong about it (a half fails, the other goes on alone for days, at the next start it is that one that is missing), and the one
 *             copy of the newest files would be gone. So: keep all, look whether everything is there, ask
 *   start     «Missing pool disk … Start will remove the missing pool disk» — ArrayOperation.page, missing_cache(); auto start off before a pool's
 *             disk is touched: forums.unraid.net/topic/94233-solved-rebuild-cache-pool/
 *   emulated (⟦New Config⟧)  after it Unraid offers no rebuild any more — …/array/array-health-and-maintenance/
 *   zero      ⟦Zero Log⟧ is `xfs_repair -L`: it can cost files — man7.org/linux/man-pages/man8/xfs_repair.8.html; the button: DeviceInfo.page
 *   idle      recorded (above): a replace that btrfs gave up, a device it wouldn't add
 *   returned  recorded (above); files without checksums can't be repaired — btrfs.readthedocs.io/en/latest/btrfs-scrub.html
 *   gone      the missing devices attached again bring the pool back — ZFS-8000-3C, -6X; a suspended one goes on only after
 *             `zpool clear` or a restart — ZFS-8000-HC
 *   log       «The pool still imports, but sync write performance drops» — zfs-storage (above)
 *   array     a rebuild copies what parity has, damaged files too — …/file-systems/; without parity a replaced disk is empty
 *   checksums a scrub names the damaged files — btrfs-scrub (above)
 *   filling   replacing while a resilver runs: wait for it — openzfs zpool-replace(8)
 *   disabled  an array disk that failed while parity carries it. The rebuild writes what is computed, right or wrong: so first look whether all is
 *             there; onto a new disk, the old one kept; the same one only after an extended SMART test — …/array/replacing-disks-in-array/ says all
 *             three; ⟦New Config⟧ takes the rebuild away — …/array/array-health-and-maintenance/ · plugged in again it stays out: recorded
 *   parity_off  the same for a parity disk: no file lies on it
 *   overrun   more disks gone than parity carries: recorded (uso-test4, 7.4.1, 2026-12-24) — a disk that had only lost its contact, attached again
 *             before the array was started: everything was back, every file read right. «Can», no promise. Assigned anew at an empty place it is
 *             DISK_DSBL_NEW (recorded), and «Start will start Parity-Sync and/or Data-Rebuild» — ArrayOperation.page: over the copy needed here
 *   exposed   one that gives errors, or is gone, with nothing to protect it. It may still be readable, and a dying disk may not start again: first what
 *             has no backup, only then the server off (as `bare`)
 *   diag      Unraid's diagnostics show the state now, no longer after a restart — …/troubleshooting/diagnostics/capture-diagnostics-and-logs/
 *   unbuilt   recorded: a rebuild that was stopped, every file still read right from parity (uso-test4, 7.4.1, 2026-12-24)
 *             An array disk's situation is told only once it was recorded on a real server (DISKSTATE_ARRAY_TRIED); until then: unknown
 *   unknown   from the rule: what is in none of these isn't advised on (Dr. Hippocrash alone shows it; the Night Watchman tells only what he knows).
 *             ⟦New Config⟧ and ⟦Format⟧ are named because they can't be taken back (above)
 */
/**
 * Which sentence of a text says what: n what to leave alone, s a step, w what is so (why). One letter a sentence, in every language alike
 * (testDiskstateParts) — so that a page can put «leave alone» and «next step» apart without a second version of any board
 */
const DISKSTATE_PARTS = [
    'lost' => 'nn', 'check' => 's', 'parts' => 's', 'ask' => 's', 'emptied' => 'n', 'emulated' => 'nns', 'unsure' => 'nn', 'format' => 'n', 'format_only' => 'n',
    'retyped' => 'ns', 'locked' => 'nsn', 'bare' => 'ns', 'last' => 'nsss', 'reserve' => 'ss', 'btrfs' => 'nss', 'shrunk' => 'nnnssss', 'shrunk_zfs' => 'nssss',
    'split' => 'swns', 'old' => 'ws', 'idle' => 'sns', 'returned' => 'wsss', 'gone' => 'nss', 'log' => 'wws', 'array' => 'snns', 'errors' => 'nss', 'checksums' => 'nss',
    'filling' => 'wsn', 'disabled' => 'nnsssss', 'unbuilt' => 'wns', 'parity_off' => 'wnss', 'overrun' => 'nnssssss', 'exposed' => 'nnsssssss', 'unknown' => 'wns', 'hands' => 'ss', 'hands_all' => 's', 'hands_unknown' => 'sss', 'start' => 'ssss', 'zero' => 's', 'scrub' => 's', 'diag' => 's', 'always' => 's',
];
const DISKSTATE_CALM = ['reserve', 'log', 'array', 'errors', 'checksums', 'returned', 'filling', 'idle', 'parity_off', 'unbuilt'];       // how to go on, not «stop»: nothing is one click from being lost

/**
 * The board of an entry ($p: sit, id, fs, was, cache …), or null: nothing to stop (a cache or spare lost). `say` its own sentences,
 * `more` the shared ones, each a key below disk.stop.
 *
 * @return array{calm: bool, say: list<string>, more: list<string>}|null
 */
function diskstateBoard(array $p): ?array
{
    $sit = (string) ($p['sit'] ?? '');
    if (!empty($p['split'])) {
        return null;                        // its pool may run on an old state: that entry's board alone says what to do
    }
    $fs = diskstatePlain((string) ($p['was'] ?? '') ?: (string) ($p['fs'] ?? ''));
    // XFS and an array disk's btrfs can be checked on the disk's page; ZFS can't, a pool of several is looked at for its disks first
    $check = $fs === 'xfs' || ($fs === 'btrfs' && empty($p['cache']));
    $zero = $fs === 'xfs' ? ['zero'] : [];              // what Unraid offers after a check of XFS may cost files
    // whoever is sent to a cable: which disk it is, by its serial — or, when nobody knows it, which ones it is not; and a pool isn't started
    // without a disk of its own afterwards (an array disk is no pool)
    $start = empty($p['array']) ? ['start'] : [];
    $hands = [($p['id'] ?? '') !== '' ? 'hands' : 'hands_unknown', ...$start];
    $board = !empty($p['filling']) && !in_array($sit, ['bare', 'gone', 'split', 'aside'], true) ? 'filling' : $sit;
    [$say, $more] = match ($board) {
        // a disk that once belonged to this pool is connected: two states of it, and nobody knows here which is the newer
        'lost', 'lost_place' => !empty($p['old']) ? [['lost', 'old'], ['format']]
            : [['lost', $check ? 'check' : (empty($p['cache']) ? 'ask' : 'parts'), 'emptied'], $check || empty($p['cache']) ? [...$zero, 'format'] : ['hands_all', 'start', 'format']],
        'emulated'  => [['emulated', $check ? 'check' : 'ask'], [...$zero, 'format']],
        'unsure'    => [['unsure'], ['format', 'format_only']],
        'retyped'   => [['retyped'], ['format', 'format_only']],
        'locked'    => [['locked'], ['format']],
        'bare', 'returned', 'checksums', 'filling', 'split', 'idle', 'unbuilt', 'unknown' => [[$board], []],
        'gone'      => [['gone'], ['hands_all', 'start']],
        // without a second copy a scrub mends nothing and only strains the disk
        'errors'    => [($p['left'] ?? null) === 0 ? ['errors'] : ['errors', 'scrub'], $hands],
        'last', 'reserve', 'log', 'array', 'btrfs', 'disabled', 'parity_off' => [[$board], $hands],
        'overrun', 'exposed' => [[$board], []],
        // a btrfs' other half must not come back at all (no `start`: it would send him to connect it), ZFS' may once everything is seen to be there
        'shrunk'    => $fs === 'zfs' ? [['shrunk_zfs'], $hands] : [['shrunk'], array_slice($hands, 0, 1)],
        default     => [[], []],
    };
    // the diagnostics before whatever switches the server off or restarts it: after that they no longer show it
    return $say ? ['calm' => in_array($board, DISKSTATE_CALM, true), 'say' => $say, 'more' => ['diag', ...$more, ...($board === 'unknown' ? [] : ['always'])]] : null;         // `unknown` sends to the forum itself
}

/**
 * The board's words in $lang for a notification ('' without a board): what to leave alone, then the diagnostics, then the steps — taken apart by its letters (DISKSTATE_PARTS)
 * before the names go in, so that no name is ever cut
 */
function diskstateBoardText(array $p, array $params, string $lang): string
{
    $b = diskstateBoard($p);
    if ($b === null) {
        return '';
    }
    $t = fn (string $k, array $with): string => officeNotifyText('', "disk.stop.$k", $with, $lang);
    $names = array_map('strval', array_keys($params));
    $hold = array_combine($names, array_map(fn (string $k): string => "\u{1}$k\u{1}", $names));
    $back = array_combine(array_values($hold), array_map('strval', array_values($params)));
    $out = [];
    $diag = in_array('diag', $b['more'], true) ? $t('diag', $params) : '';
    foreach ($b['say'] as $k) {
        $parts = preg_split('/(?<=[.!?])\s+/u', $t($k, $hold)) ?: [];
        foreach ($parts as $i => $s) {
            if ($diag !== '' && count($parts) === strlen(DISKSTATE_PARTS[$k]) && DISKSTATE_PARTS[$k][$i] === 's') {
                $out[] = $diag;
                $diag = '';
            }
            $out[] = strtr($s, $back);
        }
    }
    $rest = array_map(fn (string $k): string => $t($k, $params), array_values(array_diff($b['more'], ['diag'])));
    return $t($b['calm'] ? 'title_calm' : 'title', $params) . "\n" . implode(' ', [...$out, ...($diag !== '' ? [$diag] : []), ...$rest]);
}

/**
 * A board's sentences by what they say, for a page that puts them apart: its keys in their order, the diagnostics first (some boards switch the
 * server off in their own text), each with its letters (DISKSTATE_PARTS)
 *
 * @param array{calm: bool, say: list<string>, more: list<string>} $board
 * @return list<array{0: string, 1: string}>
 */
function diskstateBoardParts(array $board): array
{
    $keys = [...$board['say'], ...$board['more']];
    return array_map(fn (string $k): array => [$k, DISKSTATE_PARTS[$k]], [...array_intersect($keys, ['diag']), ...array_diff($keys, ['diag'])]);
}

/** How bad a situation is after $age seconds: a type just changed is the user's own doing, a disk nobody saw mounted most often a new one */
function diskstateRank(string $sit, int $age): int
{
    return ($sit === 'retyped' && $age < DISKSTATE_WAIT) || ($sit === 'unsure' && $age < DISKSTATE_UNSURE) ? 0 : DISKSTATE_RANK[$sit];
}

/** A file system without its encryption */
function diskstatePlain(string $fs): string
{
    return (string) preg_replace('/^luks:/', '', strtolower($fs));
}

/** A file system's name as people write it, encrypted ones said so in $lang (null: the page says it) */
function diskstateFs(string $fs, ?string $lang = null): string
{
    $plain = diskstatePlain($fs);
    $name = ['xfs' => 'XFS', 'zfs' => 'ZFS', 'btrfs' => 'Btrfs', 'reiserfs' => 'ReiserFS', 'ntfs' => 'NTFS', 'exfat' => 'exFAT'][$plain] ?? $plain;
    return $lang !== null && str_starts_with(strtolower($fs), 'luks:') ? officeNotifyText('', 'disk.fs_encrypted', ['fs' => $name], $lang) : $name;
}

// ===================================================================== a disk that can't be mounted

/**
 * Is anything of disks.ini to be judged now? Only once Unraid has started everything: starting, stopping, formatting and maintenance
 * mode say nothing. By fsState alone (recorded: it is «Started» only after the last mount) — a server of pools without an array has it too
 */
function diskstateReady(array $var): bool
{
    return ($var['fsState'] ?? '') === 'Started' && ($var['startMode'] ?? 'Normal') !== 'Maintenance';
}

/** A disk's own id: its serial as Unraid writes it — the one it had, for a disk that is gone */
function diskstateId(array $d): string
{
    $id = (string) ($d['id'] ?? '') ?: (string) ($d['idSb'] ?? '');
    return preg_match('/^[^\x00-\x1f]{1,120}$/D', $id) ? $id : '';
}

/**
 * What an unmountable disk is, or null: it isn't unmountable. $was: how this very disk was seen mounted here ({fs}); $place: what
 * ran at its place before ({fs}; '' not known), null nothing ever did. A disk that replaced another one may hold its data (a
 * rebuild): at a place with a history it is never taken for a new one.
 */
function diskstateUnmountable(array $d, ?array $was, ?array $place): ?string
{
    if (!str_starts_with((string) ($d['fsStatus'] ?? ''), 'Unmountable')) {
        return null;
    }
    if (in_array((string) ($d['luksState'] ?? '0'), ['2', '3'], true) || stripos((string) $d['fsStatus'], 'encryption key') !== false) {
        return 'locked';                    // no key, or a wrong one
    }
    if (($d['type'] ?? '') === 'Data' && in_array((string) ($d['status'] ?? ''), DISKSTATE_EMULATED, true)) {
        return 'emulated';
    }
    if ($was !== null) {
        // the user chose another type for it, encrypted or not: that is how a disk is reformatted
        [$old, $new] = [strtolower((string) ($was['fs'] ?? '')), strtolower((string) ($d['fsType'] ?? ''))];
        return $old !== '' && $new !== '' && $new !== 'auto' && $new !== $old ? 'retyped' : 'lost';
    }
    return $place !== null ? 'lost_place' : 'unsure';
}

// ===================================================================== ZFS

/**
 * `zpool status -j` of the pools named (none: all), or the plain status brought into the same shape for a ZFS without JSON
 * (before 2.3). Null: no answer in $timeout seconds. The caller names awake pools only.
 */
function diskstateZpoolStatus(string $bin, array $pools = [], int $timeout = 15): ?array
{
    [$exit, $out] = run([$bin, 'status', '-j', ...$pools], $timeout);
    $json = $exit === 0 ? json_decode($out, true) : null;
    if (is_array($json) && is_array($json['pools'] ?? null)) {
        return $json;
    }
    if ($exit === 124) {
        return null;                        // it hangs: not asked a second time
    }
    [$exit, $out] = run([$bin, 'status', '-P', ...$pools], $timeout);
    return $exit === 0 ? diskstateZpoolText($out) : null;
}

/** The plain `zpool status -P` in the shape of its JSON: per pool its tree and the sections beside it, two spaces a level */
function diskstateZpoolText(string $text): array
{
    $pools = $rows = [];
    $name = '';
    $config = false;
    foreach (explode("\n", $text) as $line) {
        if (preg_match('/^\s*pool: (\S+)/', $line, $m)) {
            $name = $m[1];
            $config = false;
            $rows[$name] = [];
            $pools[$name] = ['name' => $name, 'state' => '', 'pool_guid' => $name];
        } elseif ($name === '') {
            continue;
        } elseif (preg_match('/^config:/', $line)) {
            $config = true;
        } elseif (preg_match('/^errors:/', $line)) {
            $config = false;
        } elseif (!$config && preg_match('/^\s*state: (\S+)/', $line, $m)) {
            $pools[$name]['state'] = $m[1];
        } elseif (!$config && preg_match('/^\s*(?:scan: )?resilver (?:\(\S+\) )?in progress/', $line)) {     // «resilver (mirror-0) in progress»: a rebuild
            $pools[$name]['scan_stats'] = ['function' => 'RESILVER', 'state' => 'SCANNING'];
        } elseif ($config && preg_match('/^\t( *)(\S+)\s*(\S*)(.*)$/', $line, $m) && $m[2] !== 'NAME') {
            if (str_contains($m[4], '(awaiting resilver)')) {
                $pools[$name]['scan_stats'] = ['function' => 'RESILVER', 'state' => 'SCANNING'];
            }
            $rows[$name][] = ['depth' => intdiv(strlen($m[1]), 2), 'name' => $m[2], 'state' => $m[3], 'was' => preg_match('#\bwas (/\S+)#', $m[4], $w) ? $w[1] : null,
                              'aux' => str_contains($m[4], 'too many errors') ? 'ERR_EXCEEDED' : (str_contains($m[4], 'external device fault') ? 'EXTERNAL' : '')];
        }
    }
    foreach ($rows as $pool => $list) {
        foreach (diskstateTextTree($list, 0) as $top) {
            if ($top['name'] === (string) $pool) {
                $pools[$pool]['vdevs'] = [$pool => ['vdev_type' => 'root'] + $top];
            } else {
                $pools[$pool][['cache' => 'l2cache'][$top['name']] ?? $top['name']] = $top['vdevs'] ?? [];
            }
        }
    }
    return ['pools' => $pools];
}

/**
 * The rows at $depth with those under them, by name
 *
 * @param list<array{depth: int, name: string, state: string, was: ?string, aux: string}> $rows
 * @return array<string, array>
 */
function diskstateTextTree(array $rows, int $depth): array
{
    $out = [];
    $at = array_keys(array_filter($rows, fn ($r) => $r['depth'] === $depth));
    foreach ($at as $i => $from) {
        $r = $rows[$from];
        $kids = diskstateTextTree(array_slice($rows, $from + 1, ($at[$i + 1] ?? count($rows)) - $from - 1), $depth + 1);
        $type = preg_match('/^(mirror|raidz|draid|replacing|spare|indirect)(?:\d\S*)?-\d+$/', $r['name'], $t) ? $t[1] : 'disk';
        $path = $r['was'] ?? $r['name'];
        $out[$r['name']] = ['name' => $r['name'], 'vdev_type' => $type, 'state' => $r['state']] + ($kids ? ['vdevs' => $kids] : ['guid' => $path, 'path' => $path])
            + ($r['was'] !== null ? ['not_present' => '1'] : []) + ($r['aux'] !== '' ? ['aux' => $r['aux']] : []);
    }
    return $out;
}

/**
 * `zpool status -j` read: per pool its groups with what they can still lose, and the devices that don't work.
 *   plan  what the layout is built to lose, left  what it can lose now (plan minus what failed; null: not known), of the
 *   group that can lose the least among DISKSTATE_NEEDED; lost: one of them lost more than it can
 *   filling  a resilver or a rebuild runs, or a device waits for one · layout, devices: the data groups in words, as before
 *   bad   list of {guid, name, path, state, class, busy, here, plan, left, bare}: busy — being replaced right now (or a spare stands
 *         in), here — the device itself is attached (else its path may be another disk's by now), bare — in its group nothing may
 *         be replaced or pulled: what is still readable there may be the only copy
 *
 * @return array<string, array>|null  null: not a status
 */
function diskstateZpools(mixed $json): ?array
{
    if (!is_array($json) || !is_array($json['pools'] ?? null)) {
        return null;
    }
    $out = [];
    foreach ($json['pools'] as $name => $p) {
        $root = is_array($p) ? ($p['vdevs'][$name] ?? null) : null;
        if (!is_array($root)) {
            continue;
        }
        $filling = diskstateFilling($p);
        $groups = [];
        foreach ((array) ($root['vdevs'] ?? []) as $vname => $v) {
            if (is_array($v)) {
                $class = (string) ($v['class'] ?? 'normal');         // an older status lists the others in here too
                $groups[] = diskstateZfsGroup(['special' => 'special', 'dedup' => 'dedup', 'log' => 'log'][$class] ?? 'data', (string) $vname, $v, $filling);
            }
        }
        foreach (DISKSTATE_SECTIONS as $section => $class) {
            foreach (is_array($p[$section] ?? null) ? $p[$section] : [] as $vname => $v) {
                if (is_array($v)) {
                    $groups[] = diskstateZfsGroup($class, (string) $vname, $v, $filling);
                }
            }
        }
        $groups = array_values(array_filter($groups));
        $need = array_values(array_filter($groups, fn ($g) => in_array($g['class'], DISKSTATE_NEEDED, true)));
        $state = (string) ($p['state'] ?? '');
        $data = array_values(array_filter($groups, fn ($g) => $g['class'] === 'data'));
        $out[(string) $name] = [
            'name' => (string) $name, 'fs' => 'zfs', 'guid' => (string) ($p['pool_guid'] ?? ''), 'state' => $state, 'filling' => $filling,
            // the transaction its make-up was last written in (OpenZFS spa_config_txg): on the disks as well, so it never falls in the same pool
            'gen' => (int) ($p['txg'] ?? 0),
            'layout' => diskstateLayout(array_column($data, 'type')), 'devices' => array_sum(array_column($data, 'n')),
            'plan' => diskstateLeast(array_column($need, 'plan')), 'left' => diskstateLeast(array_column($need, 'left')),
            'lost' => in_array($state, ['SUSPENDED', 'UNAVAIL', 'CANT_OPEN', 'FAULTED'], true) || in_array(true, array_column($need, 'lost'), true),
            'bad' => array_merge(...array_map(fn ($g) => array_map(fn ($m) => $m + ['plan' => $g['plan'], 'left' => $g['left'], 'bare' => $g['bare']], $g['bad']), $groups ?: [['bad' => []]])),
        ];
    }
    return $out;
}

/** Is a device of this pool being filled, or waiting for it (`zpool replace -s`: scan_stats.rebuild_stats; resilver_deferred: zpool_main.c)? */
function diskstateFilling(array $pool): bool
{
    $on = ($pool['scan_stats']['function'] ?? '') === 'RESILVER' && ($pool['scan_stats']['state'] ?? '') === 'SCANNING';
    foreach (is_array($pool['scan_stats']['rebuild_stats'] ?? null) ? $pool['scan_stats']['rebuild_stats'] : [] as $r) {
        $on = $on || (is_array($r) && ($r['state'] ?? '') === 'ACTIVE');
    }
    array_walk_recursive($pool, function (mixed $v, int|string $k) use (&$on): void {
        $on = $on || ($k === 'resilver_deferred' && !in_array($v, [false, 0, '0', '', 'false'], true));
    });
    return $on;
}

/** The least of them: 0 is certain with an unknown beside it, anything else isn't (null) */
function diskstateLeast(array $n): ?int
{
    return in_array(0, $n, true) ? 0 : (!$n || in_array(null, $n, true) ? null : min($n));
}

/** The data groups in words: single, stripe, mirror, 2× raidz1 … */
function diskstateLayout(array $types): string
{
    $by = array_count_values($types);
    if (isset($by['disk'])) {
        return count($types) === 1 ? 'single' : 'stripe';
    }
    return implode(' + ', array_map(fn ($t, $n) => $n > 1 ? "{$n}× $t" : (string) $t, array_keys($by), $by));
}

/** One top-level vdev — null for what a removed device left behind (indirect, hole): nothing to fail there */
function diskstateZfsGroup(string $class, string $name, array $v, bool $filling): ?array
{
    $type = (string) ($v['vdev_type'] ?? '');
    if (in_array($type, ['indirect', 'hole', 'missing'], true)) {
        return null;
    }
    $leaf = in_array($type, ['disk', 'file'], true);
    $kind = $leaf ? 'disk' : (preg_match('/^(mirror|raidz[123]|draid[123])/', $name, $m) ? $m[1] : 'unknown');
    // a top-level disk being replaced shows as its replacing-/spare- group: still one disk
    $single = $leaf || in_array($type, ['replacing', 'spare'], true);
    $kind = $single ? 'disk' : $kind;
    $members = array_map(fn ($x) => diskstateZfsMember($x, $class, $filling), $single ? [$v] : array_values(array_filter((array) ($v['vdevs'] ?? []), 'is_array')));
    $n = count($members);
    $plan = match (true) {
        $kind === 'disk'    => 0,
        $kind === 'mirror'  => max(0, $n - 1),
        $kind === 'unknown' => null,
        default             => (int) substr($kind, -1),
    };
    $out = count(array_filter($members, fn ($m) => !$m['ok'] && !$m['weak']));
    $weak = count(array_filter($members, fn ($m) => $m['weak']));
    $left = $plan === null ? null : max(0, $plan - $out - $weak);
    return [
        'class' => $class, 'type' => $kind, 'n' => $n, 'plan' => $plan,
        'left' => $filling && $left !== 0 ? null : $left,        // one of them is being filled and nothing says which
        'lost' => $plan !== null && $out > $plan,
        // built without a second copy, or ZFS leaves one DEGRADED where nothing else may fail: it may hold the only good copy
        'bare' => $plan === 0 || ($plan !== null && ($out + $weak > $plan || ($weak > 0 && $left === 0))),
        'bad'  => array_merge(...array_map(fn ($m) => $m['bad'], $members ?: [['bad' => []]])),
    ];
}

/** One place in a group: a device, or the pair of an old and a new one while it is replaced */
function diskstateZfsMember(array $v, string $class, bool $filling): array
{
    $kids = array_values(array_filter((array) ($v['vdevs'] ?? []), 'is_array'));
    if (!$kids) {
        $state = ['CANT_OPEN' => 'UNAVAIL', 'CLOSED' => 'UNAVAIL', 'UNKNOWN' => 'UNAVAIL'][$v['state'] ?? 'UNKNOWN'] ?? (string) ($v['state'] ?? 'UNAVAIL');
        $ok = in_array($state, ['ONLINE', 'AVAIL', 'INUSE'], true);
        return ['ok' => $ok, 'weak' => $state === 'DEGRADED', 'bad' => $ok ? [] : [[
            'guid' => (string) ($v['guid'] ?? '') ?: (string) ($v['path'] ?? $v['name'] ?? ''), 'name' => (string) ($v['name'] ?? ''), 'path' => (string) ($v['path'] ?? ''),
            'state' => $state, 'class' => $class, 'busy' => false,
            // only one ZFS still talks to: OFFLINE may be a disk long gone (Unraid sets it so itself when one is missing), its letter given to another
            'here' => $state === 'DEGRADED' || ($state === 'FAULTED' && in_array($v['aux'] ?? '', ['ERR_EXCEEDED', 'EXTERNAL'], true) && empty($v['not_present']))]]];
    }
    $list = array_map(fn ($k) => diskstateZfsMember($k, $class, $filling), $kids);
    // a spare that stepped in counts once it is filled; a new disk replacing an old one never (the pair goes when it is done)
    $ok = $list[0]['ok'] || (($v['vdev_type'] ?? '') === 'spare' && !$filling && in_array(true, array_column($list, 'ok'), true));
    return ['ok' => $ok, 'weak' => !$ok && $list[0]['weak'],
            'bad' => array_map(fn ($b) => ['busy' => true] + $b, array_merge(...array_column($list, 'bad')))];
}

/** Every device of a status that works, guid => path: remembered, so that one that is gone still has its name. $all: those that don't work too */
function diskstateZfsPaths(mixed $json, bool $all = false): array
{
    $out = [];
    $walk = function (array $v) use (&$walk, &$out, $all): void {
        if (isset($v['guid']) && empty($v['vdevs']) && ($all || (isset($v['path']) && in_array($v['state'] ?? '', ['ONLINE', 'AVAIL', 'INUSE'], true)))) {
            $out[(string) $v['guid']] = (string) ($v['path'] ?? '');
        }
        foreach (is_array($v['vdevs'] ?? null) ? $v['vdevs'] : [] as $k) {
            if (is_array($k)) {
                $walk($k);
            }
        }
    };
    foreach (is_array($json) && is_array($json['pools'] ?? null) ? $json['pools'] : [] as $p) {
        foreach (['vdevs', ...array_keys(DISKSTATE_SECTIONS)] as $section) {
            foreach (is_array($p[$section] ?? null) ? $p[$section] : [] as $v) {
                if (is_array($v)) {
                    $walk($v);
                }
            }
        }
    }
    return $out;
}

/**
 * What ZFS counts on devices that work, and damaged files, by pool: devs — «cache2» as Unraid calls it (or the device) => true, one whose
 * read, write or checksum errors aren't 0 (since the pool was imported or `zpool clear`) · files: how many damaged files or blocks ZFS
 * knows of · needed: those of devs its files lie on (no log, cache or spare). A device that failed is told by its state, not by its counters. Only
 * pools with something to say
 *
 * @return array<string, array{files: int, devs: list<string>, needed: list<string>}>
 */
function diskstateZfsErrors(mixed $json, array $disks): array
{
    $out = [];
    foreach (is_array($json) && is_array($json['pools'] ?? null) ? $json['pools'] : [] as $pool => $p) {
        $devs = $needed = [];
        $walk = function (array $v) use (&$walk, &$devs, $disks): void {
            $kids = array_filter(is_array($v['vdevs'] ?? null) ? $v['vdevs'] : [], 'is_array');
            array_map($walk, $kids);
            if (!$kids && in_array($v['state'] ?? '', ['ONLINE', 'AVAIL', 'INUSE'], true)
                && array_filter(['read_errors', 'write_errors', 'checksum_errors'], fn (string $k): bool => !in_array((string) ($v[$k] ?? '0'), ['', '0', '-'], true))) {
                $devs[] = diskstateDisk((string) ($v['path'] ?? ''), $disks)['n'] ?? basename((string) ($v['path'] ?? $v['name'] ?? ''));
            }
        };
        foreach (['vdevs', ...array_keys(DISKSTATE_SECTIONS)] as $section) {
            array_map($walk, array_filter(is_array($p[$section] ?? null) ? $p[$section] : [], 'is_array'));
            $needed = in_array(DISKSTATE_SECTIONS[$section] ?? 'data', DISKSTATE_NEEDED, true) ? $devs : $needed;
        }
        $files = (int) ($p['error_count'] ?? 0);
        if ($devs || $files > 0) {
            $out[(string) $pool] = ['files' => $files, 'devs' => array_values(array_unique($devs)), 'needed' => array_values(array_unique($needed))];
        }
    }
    return $out;
}

// ===================================================================== btrfs

/**
 * Every btrfs the kernel has mounted (btrfssys.php: RAM, no command, no disk woken), by its UUID — what it is made of. Its devices
 * say nothing here (members null) until they were asked: diskstateBtrfsWith().
 *   devices  the block devices
 *   profiles the kinds of chunks there really are, data, metadata and system together (data: only the data's) — new data
 *            written while a device was missing lies as «single» beside «raid1»
 *   busy     a device is being replaced, added, removed or its chunks moved: `op`, the kernel's own word (exclusive_operation)
 *   plan     how many devices it can miss as it is built (null: not known)
 *   gen      its generation: grows with everything that is written, never falls (0: not told)
 */
function diskstateBtrfs(string $sys = BTRFS_SYS): array
{
    $out = [];
    foreach (array_slice(btrfsSysList('', $sys), 0, 200) as $uuid) {
        if (!preg_match('/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/D', $uuid)) {
            continue;                       // features, debug
        }
        $profiles = $data = [];
        foreach (['data', 'metadata', 'system', 'mixed'] as $kind) {
            foreach (btrfsSysList("$uuid/allocation/$kind", $sys) as $profile) {
                if ((int) btrfsSysText("$uuid/allocation/$kind/$profile/total_bytes", $sys) > 0) {
                    $profiles[$profile] = true;
                    $data += in_array($kind, ['data', 'mixed'], true) ? [$profile => true] : [];
                }
            }
        }
        $op = btrfsSysText("$uuid/exclusive_operation", $sys);
        $profiles = array_map('strval', array_keys($profiles));
        $out[$uuid] = ['uuid' => $uuid, 'fs' => 'btrfs', 'devices' => btrfsSysList("$uuid/devices", $sys), 'members' => null,
                       'profiles' => $profiles, 'data' => array_map('strval', array_keys($data)), 'op' => $op, 'gen' => (int) btrfsSysText("$uuid/generation", $sys),
                       'busy' => !in_array($op, ['', 'none', 'resize', 'swap activate'], true), 'behind' => [],
                       'plan' => $profiles ? diskstateLeast(array_map(fn ($p) => DISKSTATE_PROFILES[$p] ?? null, $profiles)) : null, 'left' => null, 'missing' => null];
    }
    return $out;
}

/**
 * The same with its devices ($stats: diskstateBtrfsStats(), null: no answer — nothing is claimed then):
 *   members  devid => {path, missing, io: write, read and flush errors, lag: write and flush errors alone, crc: checksum and
 *            generation errors}
 *   behind   the devids that may lack what was written: writes to them failed (more than $clean says a clean scrub left behind) or
 *            they were away ($away) — the one rule for both
 *   left     how many devices it can miss now (null: not known) · missing how many do
 *
 * @param array<string, int>   $clean  "<uuid>:<devid>" => its write and flush errors when a scrub last found nothing
 * @param array<string, mixed> $away   "<uuid>:<devid>" => …: was missing, no clean scrub since
 */
function diskstateBtrfsWith(array $fs, ?array $stats, array $clean = [], array $away = []): array
{
    if (!$stats) {
        return $fs;
    }
    if (isset($stats[0])) {
        $fs['busy'] = true;                 // devid 0: the new device while a replace runs, none of the members yet
        unset($stats[0]);
    }
    foreach ($stats as $devid => $m) {
        if (!$m['missing'] && (isset($away["{$fs['uuid']}:$devid"]) || $m['lag'] > (int) ($clean["{$fs['uuid']}:$devid"] ?? 0))) {
            $fs['behind'][] = $devid;
        }
    }
    $fs['members'] = $stats;
    $fs['missing'] = count(array_filter($stats, fn ($m) => $m['missing']));
    $left = $fs['plan'] === null ? null : max(0, $fs['plan'] - $fs['missing']);
    $fs['left'] = $left && ($fs['behind'] || $fs['busy']) ? null : $left;
    return $fs;
}

/**
 * The devices of the btrfs mounted at $mount, asked of the kernel itself: `btrfs device stats` opens the mounted folder and makes three
 * ioctls (which filesystem, which device, its counters) — no device opened, no disk read, nothing below /sys (btrfs-progs cmds/device.c,
 * common/utils.c get_fs_info()). Never `btrfs filesystem show <uuid>`: it opens every device, and reads all disks of the server when it
 * doesn't find the UUID mounted (cmds/filesystem.c, devs_only). Only for a pool that is awake; null: no answer.
 */
function diskstateBtrfsStats(string $btrfs, string $mount, int $timeout): ?array
{
    [$exit, $out] = run([$btrfs, '--format', 'json', 'device', 'stats', $mount], $timeout);
    return $exit === 0 ? diskstateBtrfsRead($out) : null;
}

/** Its answer: devid => {path, missing, io, lag, crc}; a missing device has no path, the tool calls it «devid:2» */
function diskstateBtrfsRead(string $json): ?array
{
    $rows = json_decode($json, true)['device-stats'] ?? null;
    $out = [];
    foreach (is_array($rows) ? $rows : [] as $r) {
        if (!is_array($r) || !is_int($r['devid'] ?? null) || !is_int($r['write_io_errs'] ?? null)) {
            return null;                    // another shape than any known: nothing is claimed
        }
        $sum = fn (string ...$k): int => array_sum(array_map(fn ($x) => (int) ($r[$x] ?? 0), $k));
        $path = (string) ($r['device'] ?? '');
        $out[$r['devid']] = ['path' => str_starts_with($path, '/') ? $path : null, 'missing' => !str_starts_with($path, '/'), 'io' => $sum('write_io_errs', 'read_io_errs', 'flush_io_errs'),
                             'lag' => $sum('write_io_errs', 'flush_io_errs'), 'crc' => $sum('corruption_errs', 'generation_errs')];
    }
    ksort($out);
    return $out ?: null;
}

/**
 * When the last scrub of this btrfs began, if it went to its end and found nothing on any device; null otherwise (none, running,
 * stopped, anything found). From btrfs-progs' own record (a file in RAM, gone with a restart). «corrected_errors» is no proof: a
 * read-only scrub writes the very same line as one that repaired (recorded) — the next one that finds nothing is.
 */
function diskstateScrubClean(string $uuid, string $dir = '/var/lib/btrfs'): ?int
{
    $lines = preg_match('/^[0-9a-f-]{36}$/D', $uuid) ? preg_grep('/^' . $uuid . ':\d+\|/', explode("\n", (string) @file_get_contents("$dir/scrub.status.$uuid"))) : [];
    $from = null;
    foreach ($lines ?: [] as $line) {
        preg_match_all('/([a-z_]+):(\d+)/', substr($line, (int) strpos($line, '|')), $m);
        $v = array_combine($m[1], array_map('intval', $m[2]));
        $found = array_sum(array_intersect_key($v, array_flip(['read_errors', 'csum_errors', 'verify_errors', 'super_errors', 'malloc_errors', 'uncorrectable_errors', 'corrected_errors'])));
        if (($v['finished'] ?? 0) !== 1 || ($v['canceled'] ?? 1) !== 0 || $found > 0 || empty($v['t_start'])) {
            return null;
        }
        $from = min($from ?? $v['t_start'], $v['t_start']);
    }
    return $from;
}

// ===================================================================== a pool's device that failed

/**
 * What a failed device means for its pool — the key of its words and of its board (DISKSTATE_RANK). $array: how many disks the
 * array can still lose when it is an array disk's own pool of one (null: no working parity), false for a pool.
 */
function diskstateMember(array $m, array $pool, int|false|null $array = false): string
{
    return match (true) {
        in_array($m['class'], ['cache', 'spare'], true) => 'aside',
        $array !== false && (int) $array > 0 => 'array',        // parity can rebuild it; without, it is one copy like any other
        $m['class'] === 'log'         => 'log',
        !empty($pool['lost'])         => 'gone',
        ($pool['fs'] ?? '') === 'btrfs' => 'btrfs',
        !empty($m['bare'])            => 'bare',
        ($m['left'] ?? 0) === 0       => 'last',
        default                       => 'reserve',
    };
}

/**
 * Is a disk one of a btrfs' devices ($devices: diskstateBtrfs())? $own: its deviceSb in disks.ini. An encrypted one stands there by its name, «mapper/md2p1», and in /sys by the kernel's, «dm-1»:
 * which is which the kernel says itself ($block: /sys/class/block — RAM, nothing woken)
 */
function diskstateHolds(string $own, array $devices, string $block = '/sys/class/block'): bool
{
    if ($own === '' || in_array($own, $devices, true)) {
        return $own !== '';
    }
    $is = fn (string $dev): bool => preg_match('/^dm-\d{1,6}$/D', $dev) === 1 && 'mapper/' . trim((string) @file_get_contents("$block/$dev/dm/name", false, null, 0, 256)) === $own;
    return str_starts_with($own, 'mapper/') && array_filter($devices, $is) !== [];
}

/**
 * The disk of Unraid's behind a device's path: {n: cache2, id: its serial}, or null. A path of a device that is gone may be another disk's: never asked for one. Who names exactly this device (deviceSb)
 * goes first: a disk Unraid starts from too (7.3) stands there twice, as its pool's and as «flash»
 */
function diskstateDisk(string $path, array $disks): ?array
{
    $dev = basename($path);
    $on = null;
    foreach ($disks as $section => $d) {
        if (($d['device'] ?? '') === '') {
            continue;
        }
        $own = preg_quote((string) $d['device'], '/');           // an encrypted array disk is no part of its own device's name: /dev/mapper/md2p1, by its deviceSb alone
        $who = ['n' => (string) ($d['name'] ?? $section), 'id' => diskstateId($d)];
        if ($dev === basename((string) ($d['deviceSb'] ?? ''))) {
            return $who;
        }
        if ($on === null && preg_match('/^' . $own . '(?:' . (preg_match('/\d$/', (string) $d['device']) ? 'p' : '') . '\d+)?$/D', $dev)) {
            $on = $who;
        }
    }
    return $on;
}

/** The places Unraid keeps for this pool (tank, tank2, tank~special …): name => its section */
function diskstatePlacesOf(string $pool, array $disks): array
{
    $out = [];
    foreach ($disks as $section => $d) {
        $name = (string) ($d['name'] ?? $section);
        if (($d['type'] ?? '') === 'Cache' && preg_match('/^' . preg_quote($pool, '/') . '(?:~[a-z]+)?\d*$/D', $name)) {
            $out[$name] = $d;
        }
    }
    return $out;
}

/** The pool's one empty place, or null when none or several are: whose disk is gone when nobody knows its serial */
function diskstateEmptyPlace(string $pool, array $disks): ?string
{
    $empty = array_keys(array_filter(diskstatePlacesOf($pool, $disks), fn ($d) => ($d['device'] ?? '') === ''));
    return count($empty) === 1 ? (string) $empty[0] : null;
}

// ===================================================================== the array

/** The situations of an array disk that were recorded on a real server => their case in tests/fixtures/diskstate/unraid.json (testDiskstateArrayDisk). What isn't here is said to be unknown */
const DISKSTATE_ARRAY_TRIED = ['disabled' => 'array-disabled', 'unbuilt' => 'array-rebuild-stopped', 'parity_off' => 'array-parity-out', 'exposed' => 'array-two-out', 'overrun' => 'array-too-many'];
/** Unraid took this disk out of service: disabled, its own disk still there or not */
const DISKSTATE_DISABLED = ['DISK_DSBL', 'DISK_NP_DSBL'];

/**
 * What an array or parity disk is that failed — or null: it works, it is being built, it can't be mounted (diskstateUnmountable()), or nobody
 * knows this state. $disks: disks.ini by name, $building: waBuilding(). What was not recorded stays `unknown` (diskstateArrayTried()), for every
 * disk it concerns alike: no two boards that say different things.
 *   $fresh   whose errors grew between two looks since the array was started, or whose device is gone — never an old count: that says nothing of now
 *   $faults  … and whoever showed any error lately, unreadable sectors too: a rebuild reads every disk whole
 *
 *   disabled    a data disk Unraid took out of service, its content computed from parity
 *   unbuilt     its rebuild was stopped before the end: the content still comes from parity (recorded: every file read right)
 *               Both send to a rebuild, so only while no other disk of the array shows a fault: with one, nobody knows whether to go on
 *   parity_off  a parity disk out of service, every other disk well
 *   overrun     more out than parity carries (Unraid doesn't start the array then: ERROR:TOO_MANY_MISSING_DISKS)
 *   exposed     a data disk in $fresh while nothing protects it. UNRAID SHOWS IT GREEN: without a reserve it never takes a dead disk out of
 *               service — recorded: DISK_OK, green, «Mounted», nothing on it readable any more, only numErrors grew (from 0 at every array start)
 *   beside      out of service while another one is `exposed`: that one's board counts first, it has none of its own
 *   unknown     errors on a disk, or one that fails, while another is being built · one of two parity disks out together with a data disk · …
 *
 * @param list<string> $fresh
 * @param list<string> $faults
 */
function diskstateArrayDisk(string $name, array $disks, array $building = [], array $fresh = [], array $faults = []): ?string
{
    $mine = array_filter($disks, fn (array $x): bool => in_array($x['type'] ?? '', ['Data', 'Parity'], true) && diskstateAssigned($x));
    $d = $mine[$name] ?? null;
    if ($d === null) {
        return null;
    }
    $a = diskstateArray($disks, $building);
    $is = fn (string $n): string => (string) ($mine[$n]['status'] ?? '');
    $down = fn (string $n): bool => !isset($building[$n]) && in_array($is($n), [...DISKSTATE_DISABLED, 'DISK_INVALID', 'DISK_NP_MISSING'], true);
    $names = array_map('strval', array_keys($mine));
    $fresh = array_values(array_filter($names, fn (string $n): bool => in_array($n, $fresh, true) && ($is($n) === 'DISK_OK' || isset($building[$n]))));
    $work = array_filter($building, fn (array $b): bool => ($b['what'] ?? '') !== 'clear');         // a new disk being cleared: nothing depends on it yet
    if ($work || ($building && !$a['left'])) {
        return ($fresh || array_filter($names, $down)) && (in_array($name, $fresh, true) || $down($name) || isset($work[$name])) ? 'unknown' : null;
    }
    if ($a['works'] < count($a['emulated']) && ($down($name) || in_array($name, $fresh, true))) {
        return 'overrun';
    }
    $exposed = diskstateExposed($disks, $fresh, $a);
    if (in_array($name, $exposed, true)) {
        return 'exposed';
    }
    if (!$down($name)) {
        return null;
    }
    if ($exposed) {
        return 'beside';
    }
    if ($d['type'] === 'Data' && ($d['fsStatus'] ?? '') !== 'Mounted') {
        return null;
    }
    if (array_filter($names, fn (string $n): bool => $n !== $name && ($is($n) !== 'DISK_OK' || in_array($n, $fresh, true) || in_array($n, $faults, true)))) {
        return 'unknown';
    }
    $off = in_array($is($name), DISKSTATE_DISABLED, true);
    return match (true) {
        $d['type'] === 'Parity'      => $off ? 'parity_off' : null,
        $off                         => 'disabled',
        $is($name) === 'DISK_INVALID' => 'unbuilt',
        default                      => null,
    };
}

/**
 * The data disks among $fresh that nothing protects ($a: diskstateArray())
 *
 * @param list<string> $fresh
 * @return list<string>
 */
function diskstateExposed(array $disks, array $fresh, array $a): array
{
    return $a['left'] ? [] : array_values(array_filter($fresh, fn (string $n): bool => ($disks[$n]['type'] ?? '') === 'Data' && ($disks[$n]['status'] ?? '') === 'DISK_OK' && ($disks[$n]['fsStatus'] ?? '') === 'Mounted'));
}

/** Its situation as far as it was recorded; else unknown */
function diskstateArrayTried(?string $sit, array $tried = DISKSTATE_ARRAY_TRIED): string
{
    return $sit !== null && isset($tried[$sit]) ? $sit : 'unknown';
}

/**
 * Does this place of the array have a disk — there, gone, or failed? An empty second parity place is DISK_NP_DSBL too, without any serial. A data
 * disk's place says the same once the array was started without its failed disk (recorded 2026-12-24, 7.4.1: device, id and idSb are all empty
 * then, and it is mounted, computed from parity): an empty data place is DISK_NP. Until 2.0.4 it was taken for an empty one, and parity was said
 * to carry one more
 */
function diskstateAssigned(array $d): bool
{
    return ($d['device'] ?? '') !== '' || ($d['idSb'] ?? '') !== '' || (($d['type'] ?? '') === 'Data' && ($d['status'] ?? '') === 'DISK_NP_DSBL');
}

/**
 * What the array can lose now, from disks.ini: parity counts only when it works (DISK_OK) — not one disabled, invalid, missing or
 * being built —, and each data disk that is emulated uses one up. slots: parity disks assigned (never the empty second place) · works · off: those that
 * don't work, by name · emulated: data disks without their own disk · left: null without a parity disk assigned.
 */
function diskstateArray(array $disks, array $building = []): array
{
    $out = ['slots' => 0, 'works' => 0, 'off' => [], 'emulated' => [], 'left' => null];
    foreach ($disks as $section => $d) {
        $name = (string) ($d['name'] ?? $section);
        $status = (string) ($d['status'] ?? '');
        if (!diskstateAssigned($d)) {
            continue;
        }
        if (($d['type'] ?? '') === 'Parity') {
            $out['slots']++;
            if ($status === 'DISK_OK' && !isset($building[$name])) {
                $out['works']++;
            } else {
                $out['off'][] = $name;
            }
        } elseif (($d['type'] ?? '') === 'Data' && (in_array($status, DISKSTATE_EMULATED, true) || ($building[$name]['what'] ?? '') === 'rebuild')) {
            $out['emulated'][] = $name;
        }
    }
    $out['left'] = $out['slots'] ? max(0, $out['works'] - count($out['emulated'])) : null;
    return $out;
}
