<?php
declare(strict_types=1);

/*
 * The look at Unraid's disks and pools, and the memory it needs (2.1.0; until then the Night Watchman's own, watchman-disks.php).
 * Shared, so that there is ONE judgement of what is broken: the Night Watchman tells it, Dr. Hippocrash explains it. What a state
 * means lies in diskstate.php; here it is read from the server and compared with what was seen before.
 *
 * Nothing wakes and no disk is read: disks.ini and /sys/fs/btrfs are RAM; `zpool status` and `btrfs device stats` are asked about
 * awake pools only, with a time limit. Each desk keeps a memory of its own (diskLookMem(), diskRemember()) — or reads the watchman's
 * through diskLookKnown(). In it:
 *   mounted  disk id => {n, fs, t}: seen mounted here
 *   places   disk or pool name => {id, fs, t}: what ran at this place last (a rebuilt disk is new and holds the old one's data).
 *            Ends when the place is empty or gone from Unraid
 *   first    key => since when it can't be mounted, or a btrfs is being changed (diskstateRank(), DISKSTATE_WAIT)
 *   members  a pool device's guid, or <btrfs uuid>:<devid> => {n, id}: its name for when it is gone
 *   io, crc  <btrfs uuid>:<devid> => its counters at the last look (growth is told, never the count)
 *   away     <btrfs uuid>:<devid> => {t, back, swap}: was missing — back since when, or being replaced. Ends with a clean scrub
 *            begun after it came back, or another disk in its place
 *   clean    <btrfs uuid>:<devid> => its write errors when a scrub found nothing; `scrubs`: <btrfs uuid> => when that one began
 *   gens     <zfs or btrfs>:<its id> => the highest generation or transaction seen
 *   built    <zfs or btrfs>:<its id> => {n, plan, m, bad, old, fell}: its name, how many devices it could miss as it was built, which it
 *            had (members' keys), the serials of those that may lack something, of those that left it or were replaced (none of them a member
 *            now), while it may run on an old state `fell`: who had everything and is not part of it, and `ans`: the user answered that once
 *   known    key => {sit, …, ok}: only `ok` counts here — a `split` or `shrunk` pool the user answered: what runs is right from then on
 */

require_once __DIR__ . '/diskstate.php';
require_once __DIR__ . '/where.php';         // waArrayDiskPool()

const DISKLOOK_MAX     = 200;            // entries kept in each of his lists
const DISKLOOK_TIMEOUT = 15;             // seconds for a look at the pools
const DISKLOOK_OLD     = 10;             // serials kept of disks that left a pool
const DISKLOOK_UNSPLIT = ['btrfs', 'last', 'reserve'];     // not said of a pool whose disks may hold different states
const DISKLOOK_FORGET  = 400 * 86400;    // a disk not seen mounted for so long
const DISKLOOK_BALANCE = 86400;          // a btrfs moving its chunks may be the user removing a device: a missing one is told after this long all the same

/** A desk's memory in exactly its shape; `new`: it has none yet */
function diskLookMem(mixed $m): array
{
    $new = !is_array($m);
    $m = is_array($m) ? $m : [];
    $list = fn (string $k, callable $ok): array => array_filter(is_array($m[$k] ?? null) ? $m[$k] : [], $ok);
    return ['mounted' => $list('mounted', 'is_array'), 'places' => $list('places', 'is_array'), 'first' => $list('first', 'is_int'), 'members' => $list('members', 'is_array'),
            'io' => $list('io', 'is_int'), 'crc' => $list('crc', 'is_int'), 'away' => $list('away', 'is_array'), 'clean' => $list('clean', 'is_int'), 'scrubs' => $list('scrubs', 'is_int'), 'gens' => $list('gens', 'is_int'),
            'built' => $list('built', fn ($b) => is_int($b['plan'] ?? null) && is_array($b['m'] ?? null)),
            'known' => $list('known', fn ($k) => is_array($k) && isset(DISKSTATE_RANK[$k['sit'] ?? '']))] + ($new ? ['new' => ['new' => 1]] : []);
}

/**
 * The look (outside the lock): null while there is nothing to judge (the array isn't started, no disks.ini).
 *   mounted  disk id => {n, fs} · names: every place assigned, a pool's own also without its disk · judged: whose fsStatus says something
 *   unmount  key => {n, id, sit, reason, fs, was, cache} · history: names whose place had something before, by other records
 *   pools    the pools looked at · members: key => {pool, sit, …} · seen: guid => {n, id} · built, btrfs: what to remember of them
 *   keep     keys nobody could judge this time: their entries stay
 *   zfs_errors  pool => {files, devs}: what ZFS counts on a pool whose devices all work (diskstateZfsErrors())
 */
function diskLook(array $paths, array $mem, ?int $now = null): ?array
{
    if (!isset($paths['disk_state'], $paths['var_ini'], $paths['disks_ini'])) {
        return null;
    }
    $now ??= time();
    $disks = readCfg((string) $paths['disks_ini'], true);
    if (!$disks || !diskstateReady(readCfg((string) $paths['var_ini']))) {
        return null;
    }
    $look = ['mounted' => [], 'names' => [], 'judged' => [], 'unmount' => [], 'history' => [], 'pools' => [], 'members' => [], 'seen' => [], 'built' => [], 'gens' => [], 'keep' => [], 'zfs_errors' => [],
             'btrfs' => ['io' => [], 'crc' => [], 'away' => [], 'scrub' => [], 'busy' => [], 'clean' => []]];
    // his very first look (the update, hired): the backup engine's list of what was ever mounted here — its names never end, so only then
    $there = diskLookThere($paths, $disks);
    $ever = isset($mem['new'], $paths['engine']) ? (array) (readJson($paths['engine'] . '/state/disks-seen.json')['disks'] ?? []) : [];
    $asleep = [];
    foreach ($disks as $section => $d) {
        $name = (string) ($d['name'] ?? $section);
        $asleep[$name] = diskAsleep($d);
        $id = diskstateId($d);
        $status = (string) ($d['fsStatus'] ?? '');
        $says = $status === 'Mounted' || str_starts_with($status, 'Unmountable');
        // a pool stays a place of its own when its (first) disk is gone and with it the serial; a slot of the array without a disk is none
        $pool = ($d['type'] ?? '') === 'Cache' && isset($d['fsStatus']);
        if (!in_array($d['type'] ?? '', ['Data', 'Cache'], true) || !preg_match('/^[\w.~-]{1,64}$/D', $name) || ($id === '' && !$says && !$pool)) {
            continue;
        }
        $look['names'][] = $name;
        if (!$says) {
            continue;
        }
        $look['judged'][] = $name;
        $fs = (string) ($d['fsType'] ?? '');
        if ($status === 'Mounted') {
            $look['mounted'][$id !== '' ? $id : "place:$name"] = ['n' => $name, 'fs' => $fs];
            continue;
        }
        $was = $id !== '' ? $mem['mounted'][$id] ?? null : null;
        $place = $mem['places'][$name] ?? null;
        if ($place === null && (($pool && ($d['uuid'] ?? '') !== '') || ($ever[$name]['by'] ?? null) === 'mounted')) {
            $place = ['id' => '', 'fs' => '', 't' => $now];        // Unraid knows a file system of this pool; the engine saw this place mounted
            $look['history'][$name] = $place;
        }
        $sit = diskstateUnmountable($d, $was, $place);
        if ($sit !== null) {
            $look['unmount']["disk:$name"] = ['n' => $name, 'id' => $id, 'sit' => $sit, 'fs' => $fs, 'was' => (string) (($was ?? $place)['fs'] ?? ''), 'cache' => $pool,
                'others' => $pool ? diskLookOthers($name, $disks) : [], 'old' => $pool ? (diskLookOld($mem, $name, $there, $disks) ?: false) : false,
                'reason' => mb_substr(trim((string) preg_replace('/^Unmountable:?/', '', $status)), 0, 80)];
        }
    }
    diskLookZfs($look, $paths, $disks, $asleep, $mem, $there);
    diskLookBtrfs($look, $paths, $disks, $asleep, $mem, $now, $there);
    return $look;
}

/** The serials of every disk connected to the server: Unraid's places and its unassigned ones */
function diskLookThere(array $paths, array $disks): array
{
    $devs = isset($paths['devs_ini']) ? readCfg((string) $paths['devs_ini'], true) : [];
    return array_values(array_unique(array_filter(array_map('diskstateId', [...array_values(array_filter($disks, fn ($d) => ($d['device'] ?? '') !== '')), ...array_values($devs)]))));
}

/** The serials of the disks behind these paths (devices that are there: a path of one that is gone may be another's) */
function diskLookSerials(array $paths, array $disks): array
{
    return array_values(array_filter(array_map(fn (string $p): string => (string) (diskstateDisk($p, $disks)['id'] ?? ''), $paths)));
}

/** The serials of disks that have a place in Unraid outside this pool: they were emptied for it */
function diskLookElsewhere(string $pool, array $disks): array
{
    return array_values(array_filter(array_map('diskstateId', array_diff_key(array_filter($disks, fn ($d) => ($d['device'] ?? '') !== ''), diskstatePlacesOf($pool, $disks)))));
}

/**
 * Disks that once belonged to this btrfs and are connected again ('' none): each may hold another state of it under the same UUID.
 * Recorded 2026-12-24, Unraid 7.4.1: with one of them only plugged in the pool can't be mounted («cannot import with misplaced devices»).
 * Which of the states is the newer one he doesn't know.
 */
function diskLookOld(array $mem, string $name, array $there, array $disks): string
{
    foreach ($mem['built'] as $key => $b) {
        if (str_starts_with((string) $key, 'btrfs:') && ($b['n'] ?? '') === $name && ($old = array_intersect($b['old'] ?? [], array_diff($there, diskLookElsewhere($name, $disks))))) {
            return implode(', ', $old);
        }
    }
    return '';
}

/**
 * What became of a pool since his last look — nothing, or one of two:
 *
 *   split    it may run on an old state while newer files lie on a disk that isn't part of it now. HE NEVER SAYS WHICH DISK IS THE OLD ONE:
 *            the one that is missing may just as well be the newer (a mirror's half fails, the other goes on alone for days, and at the
 *            next start it is the other that is missing). Any of these is enough, whatever else is wrong with the pool:
 *            - its generation (btrfs) or transaction (ZFS) is clearly below the highest he saw;
 *            - it runs only on disks that had missed something (they had left it, or had failed), without one that hadn't (but not when a
 *              btrfs' generation is as high as ever);
 *            - a device is missing though its disk is connected ($now['apart']).
 *            It stays until one of the disks that hadn't missed anything is back, or the user answers: from then on what runs counts.
 *   shrunk   it bears less than it did, because a device left it. Unraid does that by itself when one is missing at the array's start
 *            (recorded 2026-12-24, 7.4.1): a mirror goes on with one, its place goes from the pool, and everything calls itself healthy.
 *            The user taking one out leaves the same traces: `gone` says whether the disk is still connected. Nothing, when each of them
 *            has another place in Unraid by now.
 *
 * $key: zfs:<guid> or btrfs:<uuid> · $now: m its members' keys => serial ('' not known) · on the serials it runs on · bad those that may lack
 * something · gen · apart [{n, id}]. A ZFS device left alone takes the guid its mirror had (recorded), so who left goes by the serial.
 * Returns whether it is `split`: nothing else is said of the pool then.
 */
function diskLookPool(array &$look, array $mem, array $there, array $disks, string $key, string $name, array $pool, array $now, bool $busy): bool
{
    $was = $mem['built'][$key] ?? null;
    $high = (int) ($mem['gens'][$key] ?? 0);
    $answered = !empty($mem['known']["$key:split"]['ok']);
    $row = fn (array $who, string $sit, string $state): array => ['n' => implode(', ', array_unique(array_filter(array_column($who, 'n')))), 'id' => implode(', ', array_unique(array_filter(array_column($who, 'id')))),
        'pool' => $name, 'fs' => explode(':', $key)[0], 'sit' => $sit, 'busy' => false, 'filling' => false, 'off' => false, 'array' => false, 'state' => $state, 'class' => 'data', 'left' => $pool['left'], 'others' => []];
    $who = fn (string $m): array => ['n' => (string) ($mem['members'][$m]['n'] ?? ''), 'id' => (string) ($mem['members'][$m]['id'] ?? '')];

    // the disks that had everything when he last looked, and are not part of it now
    $missed = [...($was['old'] ?? []), ...($was['bad'] ?? [])];
    $good = $was['fell'] ?? array_values(array_filter(array_map($who, $was['m'] ?? []), fn (array $w) => $w['id'] !== '' && !in_array($w['id'], $missed, true)));
    $absent = array_values(array_filter($good, fn (array $w) => !in_array($w['id'], $now['on'], true)));
    // a btrfs as new as he ever saw it is no old state (a disk that left once took the other's place); ZFS' number moves only when the pool's make-up changes: no proof
    $newest = str_starts_with($key, 'btrfs:') && $high > 0 && $now['gen'] >= $high;
    $fell = !$answered && (($now['gen'] > 0 && $now['gen'] + DISKSTATE_SLACK < $high)
        || (isset($was['fell']) && count($absent) === count($good))
        || (!isset($was['fell']) && $absent && $now['on'] && !array_diff($now['on'], $missed) && !$newest));
    $look['gens'][$key] = $answered ? $now['gen'] : max($high, $now['gen']);
    if ($fell || $now['apart']) {
        $look['members']["$key:split"] = $row($now['apart'] ?: $absent, 'split', 'SPLIT');
        $look['built'][$key] = ($fell ? ['fell' => $absent] : []) + array_diff_key($was ?? ['n' => $name, 'plan' => $pool['plan'] ?? 0, 'm' => array_map('strval', array_keys($now['m'])), 'old' => [], 'bad' => []], ['fell' => 1, 'ans' => 1]);
        return true;
    }
    $ans = $answered || !empty($was['ans']) ? ['ans' => true] : [];
    if ($pool['plan'] === null || $busy) {
        $look['keep'][] = "$key:shrunk";            // being changed, or a layout nobody knows
        if ($was !== null) {
            $look['built'][$key] = ['bad' => array_values(array_unique([...($was['bad'] ?? []), ...$now['bad']]))] + $ans + array_diff_key($was, ['fell' => 1]);       // not filled yet
        }
        return false;
    }
    $ids = array_values(array_filter($now['m']));
    $elsewhere = diskLookElsewhere($name, $disks);
    $left = array_values(array_filter(array_map($who, array_diff($was['m'] ?? [], array_map('strval', array_keys($now['m'])))), fn (array $w) => $w['id'] === '' || !in_array($w['id'], $ids, true)));
    $swapped = array_filter(array_map(fn (string $m) => $who($m)['id'], array_intersect($was['m'] ?? [], array_map('strval', array_keys($now['m'])))));      // another disk has its number now
    // who left it, or was replaced; whoever is a member now is out of the list
    $old = array_values(array_unique(array_filter([...($was['old'] ?? []), ...array_column($left, 'id'), ...$swapped, ...($answered ? array_column($absent, 'id') : [])])));
    $is = ['n' => $name, 'plan' => $pool['plan'], 'm' => array_map('strval', array_keys($now['m'])), 'bad' => $now['bad'], 'old' => array_slice(array_values(array_diff($old, $ids, $elsewhere)), -DISKLOOK_OLD)];
    if (!$left || $answered || $pool['plan'] >= $was['plan'] || !array_filter($left, fn (array $w) => !in_array($w['id'], $elsewhere, true))) {
        $look['built'][$key] = $is + $ans;          // as before, more, another layout chosen for the same devices, or the user put them to another use
        return false;
    }
    $look['built'][$key] = array_intersect_key($is, ['n' => 1, 'bad' => 1, 'old' => 1]) + $ans + array_diff_key($was, ['fell' => 1]);
    $look['members']["$key:shrunk"] = $row($left, 'shrunk', 'REMOVED') + ['gone' => (bool) array_filter($left, fn (array $w) => $w['id'] !== '' && !in_array($w['id'], $there, true))];
    return false;
}

/**
 * Who a pool's device is: {n, id}, and for one nobody can name `former`, the letter it had — another disk may have it by now, so
 * it is never said alone — or `nr`, btrfs' number. $one: it is the only nameless one gone, so the pool's one empty place is its.
 */
function diskLookWho(?array $known, string $pool, array $disks, bool $here, string $path, bool $one, ?int $nr = null): array
{
    if ($known !== null) {
        return ['n' => (string) ($known['n'] ?? ''), 'id' => (string) ($known['id'] ?? '')];
    }
    if ($here) {
        return diskstateDisk($path, $disks) ?? ['n' => basename($path), 'id' => ''];
    }
    $place = $one ? diskstateEmptyPlace($pool, $disks) : null;
    return $place !== null ? ['n' => $place, 'id' => ''] : ['n' => '', 'id' => ''] + ($nr !== null ? ['nr' => $nr] : ['former' => basename($path)]);
}

/** The pool's disks that are there, with their serials: what to tell a nameless one from */
function diskLookOthers(string $pool, array $disks): array
{
    $out = [];
    foreach (diskstatePlacesOf($pool, $disks) as $name => $d) {
        if (($d['device'] ?? '') !== '') {
            $out[] = trim("$name " . diskstateId($d));
        }
    }
    return array_slice($out, 0, 30);
}

/** The devices of Unraid's awake ZFS pools (a ZFS array disk is a pool of its own, named like the disk) */
function diskLookZfs(array &$look, array $paths, array $disks, array $asleep, array $mem, array $there): void
{
    $names = [];
    foreach ($disks as $section => $d) {
        $name = explode('~', (string) ($d['name'] ?? $section))[0];         // cache~special: a part of cache
        if (in_array($d['type'] ?? '', ['Data', 'Cache'], true) && in_array($d['fsType'] ?? '', ['zfs', 'luks:zfs'], true) && !baseAsleep($name, $asleep)
            && preg_match('/^[A-Za-z][\w.-]{0,63}$/D', $name)) {
            $names[$name] = true;
        }
    }
    if (!$names) {
        return;
    }
    $zpool = (string) ($paths['zpool'] ?? 'zpool');
    [$exit, $out] = run([$zpool, 'list', '-H', '-o', 'name'], DISKLOOK_TIMEOUT);
    $names = $exit === 0 ? array_values(array_intersect(array_map('trim', explode("\n", $out)), array_map('strval', array_keys($names)))) : [];
    if (!$names) {
        return;
    }
    $json = diskstateZpoolStatus($zpool, $names, DISKLOOK_TIMEOUT);
    foreach (diskstateZfsPaths($json) as $guid => $path) {
        if (($who = diskstateDisk($path, $disks)) !== null) {
            $look['seen'][(string) $guid] = $who;
        }
    }
    $look['zfs_errors'] = diskstateZfsErrors($json, $disks);
    $parity = diskstateArray($disks)['left'];
    foreach (diskstateZpools($json) ?? [] as $name => $p) {
        $name = (string) $name;
        $look['pools'][] = $name;
        $array = waArrayDiskPool($name);
        if ($p['lost'] && !array_filter($p['bad'], fn ($m) => in_array($m['class'], DISKSTATE_NEEDED, true))) {
            // it stands still and every device calls itself ONLINE (recorded: a disk without a second one fails while in use)
            $p['bad'][] = ['guid' => 'pool', 'name' => $name, 'path' => $name, 'state' => $p['state'], 'class' => 'data', 'busy' => false, 'here' => true, 'plan' => null, 'left' => 0, 'bare' => true];
        }
        $split = false;
        if (!$array) {
            // what its files lie on, no cache or log
            $one = ['pools' => [$name => array_intersect_key((array) ($json['pools'][$name] ?? []), ['vdevs' => 1, 'special' => 1, 'dedup' => 1])]];
            $on = array_filter(array_map(fn (string $path): string => (string) (diskstateDisk($path, $disks)['id'] ?? ''), diskstateZfsPaths($one)));
            $m = [];
            foreach (array_keys(diskstateZfsPaths($one, true)) as $guid) {
                $m[$guid] = $on[$guid] ?? (string) ($mem['members'][$guid]['id'] ?? '');
            }
            $bad = array_values(array_filter(array_map(fn ($x) => in_array($x['class'], DISKSTATE_NEEDED, true) ? ($m[$x['guid']] ?? '') : '', $p['bad'])));
            $split = diskLookPool($look, $mem, $there, $disks, "zfs:{$p['guid']}", $name, $p, ['m' => $m, 'on' => array_values($on), 'bad' => $bad, 'gen' => $p['gen'], 'apart' => []], $p['filling']);
        }
        $nameless = count(array_filter($p['bad'], fn ($m) => !$m['here'] && !isset($mem['members'][$m['guid']])));
        foreach ($p['bad'] as $m) {
            $who = diskLookWho($mem['members'][$m['guid']] ?? null, $name, $disks, $m['here'], $m['path'] ?: $m['name'], $nameless === 1);
            $sit = diskstateMember($m, $p, $array ? $parity : false);
            if ($split && in_array($sit, DISKLOOK_UNSPLIT, true)) {
                continue;                       // which state is which isn't clear: nothing that sends anybody to assign or replace
            }
            $look['members']["zfs:{$p['guid']}:{$m['guid']}"] = $who + [
                'pool' => $name, 'fs' => 'zfs', 'sit' => $sit, 'busy' => $m['busy'], 'filling' => $p['filling'],
                'off' => $m['state'] === 'OFFLINE', 'array' => $array, 'state' => $m['state'], 'class' => $m['class'],
                // the pool's reserve, not only its group's: another group may have none
                'left' => $p['lost'] && in_array($m['class'], DISKSTATE_NEEDED, true) ? 0 : $p['left'],
                'others' => $who['id'] === '' && !$array ? diskLookOthers($name, $disks) : []];
        }
    }
}

/** The devices of Unraid's btrfs pools and array disks: missing, back but behind, or with more errors than at the last look */
function diskLookBtrfs(array &$look, array $paths, array $disks, array $asleep, array $mem, int $now, array $there): void
{
    if (!isset($paths['sys_btrfs'])) {
        return;
    }
    $all = diskstateBtrfs((string) $paths['sys_btrfs']);
    foreach ($disks as $section => $d) {
        $name = (string) ($d['name'] ?? $section);
        if (!in_array($d['fsType'] ?? '', ['btrfs', 'luks:btrfs'], true) || ($d['fsStatus'] ?? '') !== 'Mounted' || !preg_match('/^[\w.-]{1,64}$/D', $name)) {
            continue;
        }
        $fs = $all[(string) ($d['uuid'] ?? '')] ?? null;
        foreach ($fs === null ? $all : [] as $x) {        // an array disk: Unraid names no UUID
            $fs = diskstateHolds((string) ($d['deviceSb'] ?? ''), $x['devices'], (string) ($paths['sys_block'] ?? $paths['block'] ?? '/sys/class/block')) ? $x : $fs;
        }
        if ($fs === null) {
            continue;
        }
        // its own UUID: while the kernel remembers another device of this file system it mounts a single one under a made-up one («temp-fsid»)
        $uuid = preg_match('/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/D', (string) ($d['uuid'] ?? '')) ? (string) $d['uuid'] : $fs['uuid'];
        $keep = &$look['btrfs'];
        // the user is replacing or removing a device; moved chunks alone only for a while
        $since = $mem['first']["op:$uuid"] ?? $now;
        if ($fs['busy']) {
            $keep['busy']["op:$uuid"] = $since;
        }
        $stats = baseAsleep($name, $asleep) ? null : diskstateBtrfsStats((string) ($paths['btrfs'] ?? 'btrfs'), (string) ($paths['mnt'] ?? '/mnt') . "/$name", DISKLOOK_TIMEOUT);
        if ($stats === null) {
            unset($keep);
            continue;                       // asleep, or no answer: not looked at, everything stays as it was
        }
        $scrub = diskstateScrubClean($fs['uuid'], (string) ($paths['btrfs_scrubs'] ?? '/var/lib/btrfs'));
        $keep['clean'][$uuid] = $scrub;
        $fs = diskstateBtrfsWith(['uuid' => $uuid] + $fs, $stats, $mem['clean'], $mem['away']);
        $look['pools'][] = $name;
        $busy = $fs['busy'] && !(str_starts_with($fs['op'], 'balance') && $now - clockPast($since, $now) >= DISKLOOK_BALANCE);
        $array = ($d['type'] ?? '') === 'Data';
        $grown = false;
        $split = false;
        $idle = [];
        if (!$array) {
            $m = $on = $gone = [];
            foreach ($fs['members'] as $devid => $x) {
                $id = (string) ($x['path'] !== null ? diskstateDisk($x['path'], $disks)['id'] ?? '' : $mem['members']["$uuid:$devid"]['id'] ?? '');
                $m["$uuid:$devid"] = $id;
                if ($x['missing']) {
                    $gone[] = ['n' => (string) ($mem['members']["$uuid:$devid"]['n'] ?? ''), 'id' => $id];
                } else {
                    $on[] = $id;
                }
            }
            // Unraid's places for this pool whose disk is there, and no part of the file system (only when every device of it could be named)
            foreach (in_array('', $on, true) || $busy ? [] : diskstatePlacesOf($name, $disks) as $n => $x) {
                if (($x['device'] ?? '') !== '' && ($id = diskstateId($x)) !== '' && !in_array($id, $on, true)) {
                    $idle[$id] = ['n' => (string) $n, 'id' => $id];
                }
            }
            $apart = $busy ? [] : (array_values(array_filter($gone, fn (array $w) => $w['id'] !== '' && in_array($w['id'], $there, true)))
                ?: (array_filter($gone, fn (array $w) => $w['id'] === '') ? array_values($idle) : array_values(array_intersect_key($idle, array_flip($mem['built']["btrfs:$uuid"]['old'] ?? [])))));
            $bad = array_values(array_filter(array_map(fn ($devid) => $m["$uuid:$devid"], [...$fs['behind'], ...array_keys(array_filter($fs['members'], fn ($x) => $x['missing']))])));
            $split = diskLookPool($look, $mem, $there, $disks, "btrfs:$uuid", $name, $fs, ['m' => $m, 'on' => array_values(array_filter($on)), 'bad' => $bad, 'gen' => $fs['gen'], 'apart' => $apart], $busy);
            // assigned, shown green, and not in the file system: a replace that btrfs gave up, a device it wouldn't add (both recorded). Being added just now, perhaps: that takes a moment
            $since = $mem['first']["idle:$uuid"] ?? $now;
            if ($idle && !$split) {
                $keep['busy']["idle:$uuid"] = $since;
                if ($gone || $now - clockPast($since, $now) >= DISKSTATE_WAIT) {
                    $x = array_values($idle)[0];
                    $look['members']["btrfs:$uuid:idle"] = $x + ['pool' => $name, 'fs' => 'btrfs', 'sit' => 'idle', 'busy' => false, 'filling' => false, 'off' => false, 'array' => false, 'state' => 'IDLE',
                        'class' => 'data', 'left' => $fs['left'], 'others' => []];
                }
            }
        }
        foreach ($fs['members'] as $devid => $m) {
            $key = "$uuid:$devid";
            $away = $mem['away'][$key] ?? null;
            $who = $m['path'] !== null ? diskstateDisk($m['path'], $disks) : null;
            $row = fn (array $who, string $sit, string $state): array => $who + ['pool' => $name, 'fs' => 'btrfs', 'sit' => $sit, 'busy' => $busy, 'filling' => $busy,
                'off' => false, 'array' => $array, 'state' => $state, 'class' => 'data', 'left' => $fs['left'], 'others' => $who['id'] === '' && !$array ? diskLookOthers($name, $disks) : []];
            if ($m['missing']) {
                if ($split) {
                    $keep['away'] += $away !== null ? [$key => $away] : [];
                    continue;
                }
                $keep['away'][$key] = ['t' => $away['t'] ?? $now] + ($busy && !str_starts_with($fs['op'], 'balance') || !empty($away['swap']) ? ['swap' => true] : []);
                if (!$idle) {
                    $look['members']["btrfs:$key"] = $row(diskLookWho($mem['members'][$key] ?? null, $name, $disks, false, '', $fs['missing'] === 1, $devid),
                        diskstateMember(['class' => 'data', 'bare' => false, 'left' => $fs['left']], $fs), 'MISSING');
                }
                continue;
            }
            if ($who !== null) {
                $look['seen'][$key] = $who;
            }
            $named = $who ?? $mem['members'][$key] ?? null;
            $named = $named !== null ? ['n' => (string) ($named['n'] ?? ''), 'id' => (string) ($named['id'] ?? '')] : ['n' => '', 'id' => '', 'nr' => $devid];
            if ($away !== null) {
                $old = (string) ($mem['members'][$key]['id'] ?? '');
                $back = min((int) ($away['back'] ?? $now), $now);
                // another serial, or a replace was seen and nobody can say that it is the old one after all (a replace given up)
                $same = $old !== '' && $old === $named['id'];
                $replaced = !$same && (($old !== '' && $named['id'] !== '') || !empty($away['swap']));
                if (!$replaced && !($scrub !== null && $scrub >= $back)) {
                    $keep['away'][$key] = ['back' => $back] + $away;
                    if (!$split) {
                        $look['members']["btrfs:$key:back"] = $row($named, 'returned', 'BEHIND');
                    }
                }                                           // else: replaced, or a clean scrub since — it is over
            }
            foreach (['io' => 'errors', 'crc' => 'checksums'] as $c => $sit) {
                $keep[$c][$key] = $m[$c];
                $grew = isset($mem[$c][$key]) ? $m[$c] - (int) $mem[$c][$key] : 0;
                $grown = $grown || ($c === 'io' && $grew > 0);
                // a scrub that repairs one that is behind counts every block it mends: that is the cure, not a new fault
                if ($grew > 0 && !$split && !($sit === 'checksums' && in_array($devid, $fs['behind'], true))) {
                    $look['members']["btrfs:$key:$sit"] = ['busy' => false] + $row($named, $sit, 'ERRORS') + ['grew' => $grew, 'errors' => $m[$c]];
                }
            }
        }
        if ($scrub !== null && $scrub > (int) ($mem['scrubs'][$uuid] ?? 0) && !$grown) {
            $keep['scrub'][$uuid] = ['at' => $scrub, 'lag' => array_map(fn ($m) => $m['lag'], $fs['members'])];
        }
        unset($keep);
    }
}

/**
 * What to remember of a look, for the next one: the memory brought up to date (all but `known`, which is the desk's own business)
 */
function diskRemember(array $mem, array $look, int $now): array
{
    foreach ($look['mounted'] as $id => $m) {
        if (!str_starts_with((string) $id, 'place:')) {
            $mem['mounted'][$id] = $m + ['t' => $now];
        }
        $mem['places'][$m['n']] = ['id' => (string) $id, 'fs' => $m['fs'], 't' => $now];
    }
    $mem['places'] += $look['history'];
    foreach ($look['unmount'] as $key => $x) {
        $f = "$key|{$x['id']}";
        $mem['first'][$f] = min($mem['first'][$f] ?? $now, $now);       // in the future: the clock was ahead then
        if ($x['sit'] === 'emulated') {
            $mem['places'][$x['n']] ??= ['id' => $x['id'], 'fs' => '', 't' => $now];       // what is rebuilt here holds its data
        }
    }
    foreach ($look['btrfs']['scrub'] as $uuid => $x) {
        $mem['scrubs'][$uuid] = $x['at'];
        foreach ($x['lag'] as $devid => $n) {
            $mem['clean']["$uuid:$devid"] = $n;
        }
    }
    $uuids = array_unique(array_map(fn ($k) => explode(':', (string) $k)[0], array_keys($look['btrfs']['io'] + $look['btrfs']['away'])));
    $mem['away'] = array_filter($mem['away'], fn (array $a, string $k) => !in_array(explode(':', $k)[0], $uuids, true) && clockPast((int) ($a['t'] ?? 0), $now) > $now - DISKLOOK_FORGET, ARRAY_FILTER_USE_BOTH)
        + $look['btrfs']['away'];
    $mem['built'] = array_replace($mem['built'], $look['built']);
    $mem['gens'] = array_replace($mem['gens'], $look['gens']);
    $mem['io'] = array_replace($mem['io'], $look['btrfs']['io']);
    $mem['crc'] = array_replace($mem['crc'], $look['btrfs']['crc']);
    $mem['places'] = array_intersect_key($mem['places'], array_flip($look['names']));
    $mem['first'] = $look['btrfs']['busy'] + array_filter($mem['first'], function (string $f) use ($look): bool {
        $key = explode('|', $f, 2)[0];
        $name = substr($key, 5);                // disk:<name>
        return isset($look['unmount'][$key]) || (str_starts_with($key, 'disk:') && in_array($name, $look['names'], true) && !in_array($name, $look['judged'], true));
    }, ARRAY_FILTER_USE_KEY);
    foreach ($look['seen'] as $guid => $who) {
        unset($mem['members'][$guid]);          // the newest last
        $mem['members'][$guid] = $who;
    }
    $mem['mounted'] = array_filter($mem['mounted'], fn ($m) => clockPast((int) ($m['t'] ?? 0), $now) > $now - DISKLOOK_FORGET);
    return array_map(fn (array $l) => array_slice($l, -DISKLOOK_MAX, null, true), $mem);
}

/**
 * The Night Watchman's memory of the disks, read only — as waPoolsKnown() does: for a desk that explains what he tells, so that the two never
 * judge the same pool differently, and what the user answered him counts. Null: he isn't hired, or hasn't looked yet
 */
function diskLookKnown(?string $data = null, ?bool $hired = null): ?array
{
    if (!($hired ?? deskHired('watchman'))) {
        return null;
    }
    $mem = diskLookMem((readJson(($data ?? DATA_DIR) . '/watchman/state.json') ?? [])['disks'] ?? null);
    return isset($mem['new']) ? null : $mem;
}

/**
 * Of a memory: the pools that may run on an old state (`split`) by what it saw before, and that nobody answered — «zfs:<guid>», «btrfs:<uuid>»
 *
 * @return list<string>
 */
function diskLookOpen(array $mem): array
{
    $pools = array_map(fn ($key): string => (string) preg_replace('/:split$/D', '', (string) $key), array_keys(array_filter($mem['known'], fn (array $k, $key): bool => ($k['sit'] ?? '') === 'split' && empty($k['ok'])
        && str_ends_with((string) $key, ':split'), ARRAY_FILTER_USE_BOTH)));
    return array_values(array_filter($pools, fn (string $p): bool => isset($mem['built'][$p]['fell'])));
}

/** $mem with what $from saw of these pools before: who comes later sees the same old state, instead of taking it for how it always was */
function diskLookTake(array $mem, array $from, array $pools): array
{
    foreach ($pools as $p) {
        $mem['built'][$p] = $from['built'][$p];
        $mem['gens'][$p] = max((int) ($mem['gens'][$p] ?? 0), (int) ($from['gens'][$p] ?? 0));
        $mem['members'] += array_intersect_key($from['members'], array_flip($from['built'][$p]['m']));
    }
    return $mem;
}

/**
 * The Night Watchman's memory, before his look: a pool he never saw yet, and that Dr. Hippocrash (if he works here) has open as «may run on an old state». So that hiring
 * him doesn't make it go away — and there is a place to answer it, for only he takes answers
 */
function diskLookSeed(array $mem, ?string $data = null, ?bool $hired = null): array
{
    if (!($hired ?? deskHired('hippocrash'))) {
        return $mem;
    }
    $his = diskLookMem((readJson(($data ?? DATA_DIR) . '/hippocrash-memory.json') ?? [])['disks'] ?? null);
    return diskLookTake($mem, $his, array_values(array_filter(diskLookOpen($his), fn (string $p): bool => !isset($mem['built'][$p]))));
}
