<?php
declare(strict_types=1);

/*
 * What state a disk or a pool is in, and what must not be done now (2.0.4). Shared: the Night Watchman tells it
 * (watchman-disks.php), Ms. Dustdevil's «Where is what» counts its reserve with it (where.php). Read only: Unraid's own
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
 *    its place goes from the pool: nothing is missing any more, and nothing is mirrored. THE OLD HALF THEN HOLDS AN OLD STATE under the
 *    same UUID: only plugged in, the pool is «Unmountable» («cannot import with misplaced devices», ⟦Format⟧ right beside it); assigned to the
 *    pool again, Unraid mounts the old state, and what was written since is gone from sight — until it is taken off again. A new disk
 *    in its place makes a mirror again (`wipefs`, `btrfs device add`, `btrfs balance`).
 *    A ZFS mirror's missing half is taken out as well (`zpool detach`), but its old half does no harm: plugged in it is left alone, assigned
 *    again Unraid empties it first and fills it from the pool (`wipefs`, `zpool attach`).
 *  - Unraid doesn't look whether a btrfs replace went well: one that btrfs gave up (no free chunk) leaves every place green, the device missing.
 */

const DISKSTATE_WAIT = 600;             // the user may be at it: a disk nobody saw mounted gets its quiet line, a changed type its notification after this long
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
    'gone' => 3, 'split' => 3, 'bare' => 2, 'last' => 2, 'btrfs' => 2, 'reserve' => 1, 'returned' => 1, 'log' => 1, 'array' => 1, 'errors' => 1, 'checksums' => 1, 'shrunk' => 1,   // a pool's device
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
 *   shrunk, shrunk_zfs, old, split, stale  recorded (above): never the old half again, neither plugged in nor assigned; a new empty disk makes it a mirror again
 *   returned  recorded (above); files without checksums can't be repaired — btrfs.readthedocs.io/en/latest/btrfs-scrub.html
 *   gone      the missing devices attached again bring the pool back — ZFS-8000-3C, -6X; a suspended one goes on only after
 *             `zpool clear` or a restart — ZFS-8000-HC
 *   log       «The pool still imports, but sync write performance drops» — zfs-storage (above)
 *   array     a rebuild copies what parity has, damaged files too — …/file-systems/; without parity a replaced disk is empty
 *   checksums a scrub names the damaged files — btrfs-scrub (above)
 *   filling   replacing while a resilver runs: wait for it — openzfs zpool-replace(8)
 */
const DISKSTATE_CALM = ['reserve', 'log', 'array', 'errors', 'checksums', 'returned', 'filling', 'shrunk'];       // how to go on, not «stop»: nothing is one click from being lost

/**
 * The board of an entry ($p: sit, id, fs, was, cache …), or null: nothing to stop (a cache or spare lost). `say` its own sentences,
 * `more` the shared ones, each a key below disk.stop.
 *
 * @return array{calm: bool, say: list<string>, more: list<string>}|null
 */
function diskstateBoard(array $p): ?array
{
    $sit = (string) ($p['sit'] ?? '');
    $fs = diskstatePlain((string) ($p['was'] ?? '') ?: (string) ($p['fs'] ?? ''));
    // XFS and an array disk's btrfs can be checked on the disk's page; ZFS can't, a pool of several is looked at for its disks first
    $check = $fs === 'xfs' || ($fs === 'btrfs' && empty($p['cache']));
    // whoever is sent to a cable: which disk it is, by its serial — or, when nobody knows it, which ones it is not
    $hands = ($p['id'] ?? '') !== '' ? 'hands' : 'hands_unknown';
    $board = !empty($p['filling']) && !in_array($sit, ['bare', 'gone', 'split', 'aside'], true) ? 'filling' : $sit;
    [$say, $more] = match ($board) {
        // a disk that left this pool is back and in the way: that, before anything is looked for elsewhere
        'lost', 'lost_place' => !empty($p['old']) ? [['lost', 'old'], ['hands_all', 'format']] : [['lost', $check ? 'check' : 'parts', 'emptied'], $check ? ['format'] : ['hands_all', 'format']],
        'emulated'  => [['emulated', $check ? 'check' : 'ask'], ['format']],
        'unsure'    => [['unsure'], ['format', 'format_only']],
        'retyped'   => [['retyped'], ['format', 'format_only']],
        'locked'    => [['locked'], ['format']],
        'split' => [[empty($p['old']) ? 'split' : 'stale'], empty($p['old']) ? [] : ['hands_all']],
        'bare', 'returned', 'checksums', 'filling' => [[$board], []],
        'gone'      => [['gone'], ['hands_all']],
        'last', 'reserve', 'log', 'array', 'errors', 'btrfs' => [[$board], [$hands]],
        'shrunk'    => [[$fs === 'zfs' ? 'shrunk_zfs' : 'shrunk'], [$hands]],         // the old half of a btrfs must never come back, a ZFS one may
        default     => [[], []],
    };
    return $say ? ['calm' => in_array($board, DISKSTATE_CALM, true), 'say' => $say, 'more' => [...$more, 'always']] : null;
}

/** The board's words in $lang for a notification ('' without a board) */
function diskstateBoardText(array $p, array $params, string $lang): string
{
    $b = diskstateBoard($p);
    $t = fn (string $k): string => officeNotifyText('', "disk.stop.$k", $params, $lang);
    return $b === null ? '' : $t($b['calm'] ? 'title_calm' : 'title') . "\n" . implode(' ', array_map($t, [...$b['say'], ...$b['more']]));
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

// ===================================================================== btrfs

/*
 * NEVER READ BELOW /sys/fs/btrfs/<uuid>/devinfo/ — not one file, not once. When a missing device is removed from a btrfs (Unraid does that by
 * itself at an array start without it), Linux up to 6.18 at least frees the device and leaves its folder there (fs/btrfs/volumes.c,
 * btrfs_rm_device(): the entry goes only `if (device->bdev_file)`; later kernels remove it for a missing device too). Every read in it
 * is a kernel oops that kills the reader and leaves the kernel damaged (uso-test4, 6.18.64-Unraid, 2026-12-24: 91 of them in half a
 * minute). The folder looks like any other, so there is no telling beforehand. tests/diskstate-tests.php (testNothingReadsDevinfo) keeps
 * all our code out of it. What else is read there is taken down before it is freed, waiting for its readers: allocation/<kind>/<profile>
 * (block-group.c, btrfs_remove_block_group(): kobject_del(), then kobject_put()), devices/ (links alone), exclusive_operation and
 * generation (sysfs.c, btrfs_sysfs_remove_mounted()).
 */

/**
 * Every btrfs the kernel has mounted, from /sys/fs/btrfs (RAM: no command, no disk woken), by its UUID — what it is made of. Its devices
 * say nothing here (members null) until they were asked: diskstateBtrfsWith().
 *   devices  the block devices
 *   profiles the kinds of chunks there really are, data, metadata and system together (data: only the data's) — new data
 *            written while a device was missing lies as «single» beside «raid1»
 *   busy     a device is being replaced, added, removed or its chunks moved: `op`, the kernel's own word (exclusive_operation)
 *   plan     how many devices it can miss as it is built (null: not known)
 *   gen      its generation: grows with everything that is written, never falls (0: not told)
 */
function diskstateBtrfs(string $sys = '/sys/fs/btrfs'): array
{
    $out = [];
    foreach (array_slice(glob("$sys/*", GLOB_ONLYDIR) ?: [], 0, 200) as $dir) {
        $uuid = basename($dir);
        if (!preg_match('/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/D', $uuid)) {
            continue;                       // features, debug
        }
        $profiles = $data = [];
        foreach (glob("$dir/allocation/*/*", GLOB_ONLYDIR) ?: [] as $a) {
            if ((int) trim((string) @file_get_contents("$a/total_bytes")) > 0) {
                $profiles[basename($a)] = true;
                $data += in_array(basename(dirname($a)), ['data', 'mixed'], true) ? [basename($a) => true] : [];
            }
        }
        $op = trim((string) @file_get_contents("$dir/exclusive_operation"));
        $profiles = array_map('strval', array_keys($profiles));
        $out[$uuid] = ['uuid' => $uuid, 'fs' => 'btrfs', 'devices' => array_map('basename', glob("$dir/devices/*") ?: []), 'members' => null,
                       'profiles' => $profiles, 'data' => array_map('strval', array_keys($data)), 'op' => $op, 'gen' => (int) trim((string) @file_get_contents("$dir/generation")),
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

/** The disk of Unraid's behind a device's path: {n: cache2, id: its serial}, or null. A path of a device that is gone may be another disk's: never asked for one */
function diskstateDisk(string $path, array $disks): ?array
{
    $dev = basename($path);
    foreach ($disks as $section => $d) {
        if (($d['device'] ?? '') === '') {
            continue;
        }
        $own = preg_quote((string) $d['device'], '/');
        if ($dev === ($d['deviceSb'] ?? '') || preg_match('/^' . $own . '(?:' . (preg_match('/\d$/', (string) $d['device']) ? 'p' : '') . '\d+)?$/D', $dev)) {
            return ['n' => (string) ($d['name'] ?? $section), 'id' => diskstateId($d)];
        }
    }
    return null;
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
        $assigned = ($d['device'] ?? '') !== '' || ($d['idSb'] ?? '') !== '';         // an empty second slot is DISK_NP_DSBL too, without an id
        if (!$assigned) {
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
