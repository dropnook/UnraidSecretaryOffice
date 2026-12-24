<?php
declare(strict_types=1);

/*
 * The Night Watchman's disks (2.0.4): what fails and Unraid doesn't say, or not what it means. What a disk's or a pool's
 * state is lies in agent/lib/diskstate.php (with the stop boards and where they come from); here: when he looks, what he
 * remembers, what he tells.
 *
 *   hw_unmount  a disk or pool of Unraid's that can't be mounted (fsStatus «Unmountable…») — told, with a board: Unraid offers
 *               ⟦Format⟧ right beside it, one button for all of them. One nobody ever saw mounted, at a place where nothing ran before:
 *               most often new and empty — a quiet line after ten minutes, told after a day.
 *   hw_member   a device of a pool that doesn't work, whatever the pool's own state says: ZFS (data, special, dedup, log;
 *               cache and spare a quiet line), btrfs (missing; back, but behind; its error counters grew) — told once, with what
 *               reserve is left. Nothing while the user replaces or removes it. And a device that left its pool, which bears less
 *               since (watchmanDisksPool()): Unraid takes a missing one out by itself, and the pool looks healthy after that. And one that may run on
 *               an old state (`split`): said without ever naming a disk the old one.
 *
 * Only with the array started (never while it starts, stops, formats or runs in maintenance mode: diskstateReady()), the
 * day's rounds only. Nothing wakes and no disk is read: disks.ini and /sys/fs/btrfs are RAM; `zpool status` and `btrfs device
 * stats` are asked about awake pools only, once a round and with a time limit.
 *
 * What he remembers, in state.json `disks`:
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
 *            now), and while it may run on an old state: who had everything and is not part of it
 *   known    key => {sit, id, where, t, rank, ok}: what is broken and booked. Ends when he sees it healed, gone or another disk in its
 *            place: the next time it breaks is told anew. While it stays broken it is told once — again only when it got worse than ever.
 */

require_once __DIR__ . '/../lib/diskstate.php';
require_once __DIR__ . '/../lib/where.php';         // waArrayDiskPool()

const WATCH_DISKS_MAX     = 200;            // entries kept in each of his lists
const WATCH_DISKS_TIMEOUT = 15;             // seconds for a look at the pools
const WATCH_DISKS_OLD     = 10;             // serials kept of disks that left a pool
const WATCH_DISKS_UNSPLIT = ['btrfs', 'last', 'reserve'];     // not said of a pool whose disks may hold different states
const WATCH_DISKS_FORGET  = 400 * 86400;    // a disk not seen mounted for so long
const WATCH_DISKS_BALANCE = 86400;          // a btrfs moving its chunks may be the user removing a device: a missing one is told after this long all the same

/** His memory in exactly its shape */
function watchmanDisksMem(mixed $m): array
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
 */
function watchmanDisksLook(array $paths, array $mem, ?int $now = null): ?array
{
    if (!isset($paths['disk_state'], $paths['var_ini'], $paths['disks_ini'])) {
        return null;
    }
    $now ??= time();
    $disks = readCfg((string) $paths['disks_ini'], true);
    if (!$disks || !diskstateReady(readCfg((string) $paths['var_ini']))) {
        return null;
    }
    $look = ['mounted' => [], 'names' => [], 'judged' => [], 'unmount' => [], 'history' => [], 'pools' => [], 'members' => [], 'seen' => [], 'built' => [], 'gens' => [], 'keep' => [],
             'btrfs' => ['io' => [], 'crc' => [], 'away' => [], 'scrub' => [], 'busy' => []]];
    // his very first look (the update, hired): the backup engine's list of what was ever mounted here — its names never end, so only then
    $there = watchmanDisksThere($paths, $disks);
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
                'others' => $pool ? watchmanDisksOthers($name, $disks) : [], 'old' => $pool ? (watchmanDisksOld($mem, $name, $there, $disks) ?: false) : false,
                'reason' => mb_substr(trim((string) preg_replace('/^Unmountable:?/', '', $status)), 0, 80)];
        }
    }
    watchmanDisksZfs($look, $paths, $disks, $asleep, $mem, $there);
    watchmanDisksBtrfs($look, $paths, $disks, $asleep, $mem, $now, $there);
    return $look;
}

/** The serials of every disk connected to the server: Unraid's places and its unassigned ones */
function watchmanDisksThere(array $paths, array $disks): array
{
    $devs = isset($paths['devs_ini']) ? readCfg((string) $paths['devs_ini'], true) : [];
    return array_values(array_unique(array_filter(array_map('diskstateId', [...array_values(array_filter($disks, fn ($d) => ($d['device'] ?? '') !== '')), ...array_values($devs)]))));
}

/** The serials of the disks behind these paths (devices that are there: a path of one that is gone may be another's) */
function watchmanDisksSerials(array $paths, array $disks): array
{
    return array_values(array_filter(array_map(fn (string $p): string => (string) (diskstateDisk($p, $disks)['id'] ?? ''), $paths)));
}

/** The serials of disks that have a place in Unraid outside this pool: they were emptied for it */
function watchmanDisksElsewhere(string $pool, array $disks): array
{
    return array_values(array_filter(array_map('diskstateId', array_diff_key(array_filter($disks, fn ($d) => ($d['device'] ?? '') !== ''), diskstatePlacesOf($pool, $disks)))));
}

/**
 * Disks that once belonged to this btrfs and are connected again ('' none): each may hold another state of it under the same UUID.
 * Recorded 2026-12-24, Unraid 7.4.1: with one of them only plugged in the pool can't be mounted («cannot import with misplaced devices»).
 * Which of the states is the newer one he doesn't know.
 */
function watchmanDisksOld(array $mem, string $name, array $there, array $disks): string
{
    foreach ($mem['built'] as $key => $b) {
        if (str_starts_with((string) $key, 'btrfs:') && ($b['n'] ?? '') === $name && ($old = array_intersect($b['old'] ?? [], array_diff($there, watchmanDisksElsewhere($name, $disks))))) {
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
function watchmanDisksPool(array &$look, array $mem, array $there, array $disks, string $key, string $name, array $pool, array $now, bool $busy): bool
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
        $look['built'][$key] = ($fell ? ['fell' => $absent] : []) + array_diff_key($was ?? ['n' => $name, 'plan' => $pool['plan'] ?? 0, 'm' => array_map('strval', array_keys($now['m'])), 'old' => [], 'bad' => []], ['fell' => 1]);
        return true;
    }
    if ($pool['plan'] === null || $busy) {
        $look['keep'][] = "$key:shrunk";            // being changed, or a layout nobody knows
        if ($was !== null) {
            $look['built'][$key] = ['bad' => array_values(array_unique([...($was['bad'] ?? []), ...$now['bad']]))] + array_diff_key($was, ['fell' => 1]);       // not filled yet
        }
        return false;
    }
    $ids = array_values(array_filter($now['m']));
    $elsewhere = watchmanDisksElsewhere($name, $disks);
    $left = array_values(array_filter(array_map($who, array_diff($was['m'] ?? [], array_map('strval', array_keys($now['m'])))), fn (array $w) => $w['id'] === '' || !in_array($w['id'], $ids, true)));
    $swapped = array_filter(array_map(fn (string $m) => $who($m)['id'], array_intersect($was['m'] ?? [], array_map('strval', array_keys($now['m'])))));      // another disk has its number now
    // who left it, or was replaced; whoever is a member now is out of the list
    $old = array_values(array_unique(array_filter([...($was['old'] ?? []), ...array_column($left, 'id'), ...$swapped, ...($answered ? array_column($absent, 'id') : [])])));
    $is = ['n' => $name, 'plan' => $pool['plan'], 'm' => array_map('strval', array_keys($now['m'])), 'bad' => $now['bad'], 'old' => array_slice(array_values(array_diff($old, $ids, $elsewhere)), -WATCH_DISKS_OLD)];
    if (!$left || $answered || $pool['plan'] >= $was['plan'] || !array_filter($left, fn (array $w) => !in_array($w['id'], $elsewhere, true))) {
        $look['built'][$key] = $is;                 // as before, more, another layout chosen for the same devices, or the user put them to another use
        return false;
    }
    $look['built'][$key] = array_intersect_key($is, ['n' => 1, 'bad' => 1, 'old' => 1]) + array_diff_key($was, ['fell' => 1]);
    $look['members']["$key:shrunk"] = $row($left, 'shrunk', 'REMOVED') + ['gone' => (bool) array_filter($left, fn (array $w) => $w['id'] !== '' && !in_array($w['id'], $there, true))];
    return false;
}

/**
 * Who a pool's device is: {n, id}, and for one nobody can name `former`, the letter it had — another disk may have it by now, so
 * it is never said alone — or `nr`, btrfs' number. $one: it is the only nameless one gone, so the pool's one empty place is its.
 */
function watchmanDisksWho(?array $known, string $pool, array $disks, bool $here, string $path, bool $one, ?int $nr = null): array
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
function watchmanDisksOthers(string $pool, array $disks): array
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
function watchmanDisksZfs(array &$look, array $paths, array $disks, array $asleep, array $mem, array $there): void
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
    [$exit, $out] = run([$zpool, 'list', '-H', '-o', 'name'], WATCH_DISKS_TIMEOUT);
    $names = $exit === 0 ? array_values(array_intersect(array_map('trim', explode("\n", $out)), array_map('strval', array_keys($names)))) : [];
    if (!$names) {
        return;
    }
    $json = diskstateZpoolStatus($zpool, $names, WATCH_DISKS_TIMEOUT);
    foreach (diskstateZfsPaths($json) as $guid => $path) {
        if (($who = diskstateDisk($path, $disks)) !== null) {
            $look['seen'][(string) $guid] = $who;
        }
    }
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
            $split = watchmanDisksPool($look, $mem, $there, $disks, "zfs:{$p['guid']}", $name, $p, ['m' => $m, 'on' => array_values($on), 'bad' => $bad, 'gen' => $p['gen'], 'apart' => []], $p['filling']);
        }
        $nameless = count(array_filter($p['bad'], fn ($m) => !$m['here'] && !isset($mem['members'][$m['guid']])));
        foreach ($p['bad'] as $m) {
            $who = watchmanDisksWho($mem['members'][$m['guid']] ?? null, $name, $disks, $m['here'], $m['path'] ?: $m['name'], $nameless === 1);
            $sit = diskstateMember($m, $p, $array ? $parity : false);
            if ($split && in_array($sit, WATCH_DISKS_UNSPLIT, true)) {
                continue;                       // which state is which isn't clear: nothing that sends anybody to assign or replace
            }
            $look['members']["zfs:{$p['guid']}:{$m['guid']}"] = $who + [
                'pool' => $name, 'fs' => 'zfs', 'sit' => $sit, 'busy' => $m['busy'], 'filling' => $p['filling'],
                'off' => $m['state'] === 'OFFLINE', 'array' => $array, 'state' => $m['state'], 'class' => $m['class'],
                // the pool's reserve, not only its group's: another group may have none
                'left' => $p['lost'] && in_array($m['class'], DISKSTATE_NEEDED, true) ? 0 : $p['left'],
                'others' => $who['id'] === '' && !$array ? watchmanDisksOthers($name, $disks) : []];
        }
    }
}

/** The devices of Unraid's btrfs pools and array disks: missing, back but behind, or with more errors than at the last look */
function watchmanDisksBtrfs(array &$look, array $paths, array $disks, array $asleep, array $mem, int $now, array $there): void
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
        foreach ($fs === null && ($d['deviceSb'] ?? '') !== '' ? $all : [] as $x) {        // an array disk: Unraid names no UUID
            $fs = in_array($d['deviceSb'], $x['devices'], true) ? $x : $fs;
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
        $stats = baseAsleep($name, $asleep) ? null : diskstateBtrfsStats((string) ($paths['btrfs'] ?? 'btrfs'), (string) ($paths['mnt'] ?? '/mnt') . "/$name", WATCH_DISKS_TIMEOUT);
        if ($stats === null) {
            unset($keep);
            continue;                       // asleep, or no answer: not looked at, everything stays as it was
        }
        $scrub = diskstateScrubClean($fs['uuid'], (string) ($paths['btrfs_scrubs'] ?? '/var/lib/btrfs'));
        $fs = diskstateBtrfsWith(['uuid' => $uuid] + $fs, $stats, $mem['clean'], $mem['away']);
        $look['pools'][] = $name;
        $busy = $fs['busy'] && !(str_starts_with($fs['op'], 'balance') && $now - clockPast($since, $now) >= WATCH_DISKS_BALANCE);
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
            $split = watchmanDisksPool($look, $mem, $there, $disks, "btrfs:$uuid", $name, $fs, ['m' => $m, 'on' => array_values(array_filter($on)), 'bad' => $bad, 'gen' => $fs['gen'], 'apart' => $apart], $busy);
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
                'off' => false, 'array' => $array, 'state' => $state, 'class' => 'data', 'left' => $fs['left'], 'others' => $who['id'] === '' && !$array ? watchmanDisksOthers($name, $disks) : []];
            if ($m['missing']) {
                if ($split) {
                    $keep['away'] += $away !== null ? [$key => $away] : [];
                    continue;
                }
                $keep['away'][$key] = ['t' => $away['t'] ?? $now] + ($busy && !str_starts_with($fs['op'], 'balance') || !empty($away['swap']) ? ['swap' => true] : []);
                if (!$idle) {
                    $look['members']["btrfs:$key"] = $row(watchmanDisksWho($mem['members'][$key] ?? null, $name, $disks, false, '', $fs['missing'] === 1, $devid),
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
 * The look against what he knows ($st['disks']): new entries, those that ended closed by himself. Taken over anew he starts
 * without `known`: a broken disk is never «normal».
 *
 * @return list<string>  the kinds booked new
 */
function watchmanDisksCompare(array &$book, array &$st, ?array $look, int $now, bool $fresh = false): array
{
    if ($look === null) {
        return [];
    }
    $mem = array_diff_key(watchmanDisksMem($st['disks'] ?? null), ['new' => 1]);
    if ($fresh) {
        $mem['known'] = [];
    }
    $added = [];
    $is = array_fill_keys($look['keep'], true);
    foreach ($look['mounted'] as $id => $m) {
        if (!str_starts_with((string) $id, 'place:')) {
            $mem['mounted'][$id] = $m + ['t' => $now];
        }
        $mem['places'][$m['n']] = ['id' => (string) $id, 'fs' => $m['fs'], 't' => $now];
    }
    $mem['places'] += $look['history'];
    foreach ($look['unmount'] as $key => $x) {
        $is[$key] = true;
        $f = "$key|{$x['id']}";
        $first = $mem['first'][$f] ??= $now;
        if ($first > $now) {
            $first = $mem['first'][$f] = $now;       // the clock was ahead then
        }
        if ($x['sit'] === 'emulated') {
            $mem['places'][$x['n']] ??= ['id' => $x['id'], 'fs' => '', 't' => $now];       // what is rebuilt here holds its data
        }
        if ($x['sit'] === 'unsure' && $now - $first < DISKSTATE_WAIT && ($mem['known'][$key]['id'] ?? null) !== $x['id']) {
            continue;                           // assigned a moment ago, perhaps: the user is at it
        }
        $added[] = watchmanDisksNote($book, $mem, 'hw_unmount', $key, ['name' => $x['n']] + array_filter(array_diff_key($x, ['n' => 1]), fn ($v) => $v !== false && $v !== []), $x['n'], $now, $now - $first);
    }
    foreach ($look['members'] as $key => $x) {
        $is[$key] = true;
        if ($x['busy'] && !isset($mem['known'][$key])) {
            continue;                           // being replaced: the user is at it
        }
        $p = ['name' => $x['n']] + array_filter(array_diff_key($x, ['n' => 1, 'busy' => 1]), fn ($v) => $v !== false && $v !== []);
        if (in_array($x['sit'], ['errors', 'checksums'], true)) {
            // the kernel's log says the same (hw_io): once is enough; an event — answered, the next growth a day later is a new one, over
            // (a clean scrub), the next one is new at once
            $last = array_values(array_filter($book, fn ($e) => ($e['key'] ?? '') === "hw_member:$key"));
            $added[] = watchmanHwNote($book, 'hw_member', "hw_member:$key", $p, !watchmanDisksLogged($book, $p), $now, ($last ? end($last)['by'] : null) === 'healed' ? 0 : 86400);
            continue;
        }
        $added[] = watchmanDisksNote($book, $mem, 'hw_member', $key, $p, $x['pool'], $now);
    }
    // a pool that may run on an old state: what else is open about it keeps its line, but sends nobody to do anything (diskstateBoard())
    $split = array_column(array_filter($look['members'], fn (array $x) => $x['sit'] === 'split'), 'pool');
    foreach ($book as $i => $e) {
        if (($e['kind'] ?? '') === 'hw_member' && watchmanOpen($e) && !in_array($e['p']['sit'] ?? '', ['split', 'gone', 'bare'], true) && in_array($e['p']['pool'] ?? null, $look['pools'], true)) {
            $book[$i]['p'] = (in_array($e['p']['pool'], $split, true) ? ['split' => true] : []) + array_diff_key($e['p'], ['split' => 1]);
        }
    }
    // what is over: he looked, and it is healed, replaced or no longer assigned. Not looked at (asleep, starting, its disk gone): stays
    foreach ($mem['known'] as $key => $k) {
        $where = (string) ($k['where'] ?? '');
        $looked = str_starts_with((string) $key, 'disk:') ? in_array($where, $look['judged'], true) : in_array($where, $look['pools'], true);
        if (isset($is[$key]) || (!$looked && in_array($where, $look['names'], true))) {
            continue;
        }
        watchmanDisksOver($book, (string) $key, $now);
        unset($mem['known'][$key]);
    }
    // a scrub found nothing on a btrfs: what its devices lacked is there, their old errors are done with
    foreach ($look['btrfs']['scrub'] as $uuid => $x) {
        $mem['scrubs'][$uuid] = $x['at'];
        foreach ($x['lag'] as $devid => $n) {
            $mem['clean']["$uuid:$devid"] = $n;
            watchmanDisksOver($book, "btrfs:$uuid:$devid:errors", $now, $x['at']);
            watchmanDisksOver($book, "btrfs:$uuid:$devid:checksums", $now, $x['at']);
        }
    }
    $uuids = array_unique(array_map(fn ($k) => explode(':', (string) $k)[0], array_keys($look['btrfs']['io'] + $look['btrfs']['away'])));
    $mem['away'] = array_filter($mem['away'], fn (array $a, string $k) => !in_array(explode(':', $k)[0], $uuids, true) && clockPast((int) ($a['t'] ?? 0), $now) > $now - WATCH_DISKS_FORGET, ARRAY_FILTER_USE_BOTH)
        + $look['btrfs']['away'];
    $mem['built'] = array_replace($mem['built'], $look['built']);
    $mem['gens'] = array_replace($mem['gens'], $look['gens']);
    $mem['io'] = array_replace($mem['io'], $look['btrfs']['io']);
    $mem['crc'] = array_replace($mem['crc'], $look['btrfs']['crc']);
    $mem['places'] = array_intersect_key($mem['places'], array_flip($look['names']));
    $mem['first'] = $look['btrfs']['busy'] + array_filter($mem['first'], function (string $f) use ($is, $look): bool {
        $key = explode('|', $f, 2)[0];
        $name = substr($key, 5);                // disk:<name>
        return isset($is[$key]) || (str_starts_with($key, 'disk:') && in_array($name, $look['names'], true) && !in_array($name, $look['judged'], true));
    }, ARRAY_FILTER_USE_KEY);
    foreach ($look['seen'] as $guid => $who) {
        unset($mem['members'][$guid]);          // the newest last
        $mem['members'][$guid] = $who;
    }
    $mem['mounted'] = array_filter($mem['mounted'], fn ($m) => clockPast((int) ($m['t'] ?? 0), $now) > $now - WATCH_DISKS_FORGET);
    $st['disks'] = ['v' => 1] + array_map(fn (array $l) => array_slice($l, -WATCH_DISKS_MAX, null, true), $mem);
    return array_values(array_filter($added));
}

/**
 * Something broken: booked once, brought up to date while its entry is open. Another disk in its place, or worse than it ever was:
 * told again (an answered entry stays as it is, a new one comes). $age: since when, for what ripens (diskstateRank()) — an answer
 * holds for that too.
 */
function watchmanDisksNote(array &$book, array &$mem, string $kind, string $key, array $p, string $where, int $now, int $age = PHP_INT_MAX): ?string
{
    $rank = diskstateRank($p['sit'], $age);
    $id = (string) ($p['id'] ?? '');
    $k = $mem['known'][$key] ?? null;
    $other = $k !== null && $id !== '' && ($k['id'] ?? '') !== '' && $k['id'] !== $id;       // another disk by now, and broken as well (or rebuilt from the same content)
    $open = null;
    $noted = false;
    foreach ($book as $i => $e) {
        if (($e['key'] ?? '') !== "$kind:$key") {
            continue;
        }
        if (watchmanOpen($e)) {
            $open = $i;
        } elseif ($k !== null && (int) $e['time'] >= (int) $k['t']) {
            $noted = true;
        }
    }
    // answered: its entry may leave the book after its 90 days, the disk is as broken as before. What only got older is no news then
    $answered = $k !== null && !$other && ($noted || !empty($k['ok']));
    $was = $k === null || $other ? -1 : (int) ($k['rank'] ?? 0);
    $worse = $rank > $was && !($answered && $k['sit'] === $p['sit']);
    $ok = $answered && !$worse;
    $mem['known'][$key] = ['sit' => $p['sit'], 'id' => $id !== '' ? $id : (string) ($k['id'] ?? ''), 'where' => $where, 't' => $worse || $k === null ? $now : (int) $k['t'],
                           'rank' => max($rank, $was)] + ($ok ? ['ok' => true] : []);
    if ($open !== null) {
        if (($book[$open]['p'] ?? []) !== $p) {
            $book[$open]['p'] = $p;
            $book[$open]['last'] = $now;
        }
        if ($worse && $k !== null) {
            $book[$open]['told'] = null;
        }
        if ($rank > 0) {
            $book[$open]['important'] = true;
        }
        $mem['known'][$key]['t'] = min((int) $mem['known'][$key]['t'], (int) $book[$open]['time']);
        return null;
    }
    if ($ok) {
        return null;                            // answered, and still as it was. Not answered and gone from the book (an older office dropped it): booked again
    }
    $e = watchmanEntry($kind, "$kind:$key", $now, $p);
    if ($rank > 0) {
        $e['important'] = true;
    }
    $book[] = $e;
    return $kind;
}

/** Its open entry, closed by himself: it is over ($before: only one that stood when that scrub began) */
function watchmanDisksOver(array &$book, string $key, int $now, int $before = PHP_INT_MAX): void
{
    foreach ($book as $i => $e) {
        if (in_array($e['key'] ?? '', ["hw_unmount:$key", "hw_member:$key"], true) && watchmanOpen($e) && (int) $e['time'] <= $before) {
            $book[$i]['noted'] = $now;
            $book[$i]['by'] = 'healed';
        }
    }
}

/** Does an open entry from the kernel's log (hw_io) tell of this very disk already? */
function watchmanDisksLogged(array $book, array $p): bool
{
    foreach ($book as $e) {
        if (($e['kind'] ?? '') === 'hw_io' && watchmanOpen($e) && ($p['name'] ?? '') !== '' && ($e['p']['disk'] ?? null) === $p['name']) {
            return true;
        }
    }
    return false;
}

// ===================================================================== words

/** What an entry calls the device: its name — or, when nobody can name it, that it is unknown and what it was called once ('' without $lang: the page writes it) */
function watchmanDisksName(array $p, ?string $lang): string
{
    if ((string) ($p['name'] ?? '') !== '') {
        // Unraid calls a pool's first disk like the pool itself: with its serial then
        return $p['name'] . (($p['pool'] ?? null) === $p['name'] && empty($p['array']) && ($p['id'] ?? '') !== '' ? " ({$p['id']})" : '');
    }
    if ($lang === null) {
        return '';
    }
    return isset($p['nr']) ? officeNotifyText('', 'disk.unknown_nr', ['nr' => (int) $p['nr']], $lang)
        : (($p['former'] ?? '') !== '' ? officeNotifyText('', 'disk.unknown', ['dev' => (string) $p['former']], $lang) : officeNotifyText('', 'disk.unknown_any', [], $lang));
}

/** An entry's words; `reserve` and what is a sentence of its own in words of $lang (null: the page writes it itself) */
function watchmanDisksText(array $e, ?string $lang): array
{
    $p = (array) ($e['p'] ?? []);
    $out = ['name' => watchmanDisksName($p, $lang), 'fs' => diskstateFs((string) ($p['fs'] ?? ''), $lang), 'was' => diskstateFs((string) ($p['was'] ?? ''), $lang),
            'reason' => (string) ($p['reason'] ?? ''), 'old' => (string) ($p['old'] ?? ''), 'pool' => (string) ($p['pool'] ?? $p['name'] ?? '')];
    if (($e['kind'] ?? '') === 'hw_member') {
        [$k, $n] = watchmanDisksReserve($p);
        $out += ['state' => (string) ($p['state'] ?? ''), 'grew' => (int) ($p['grew'] ?? 0), 'errors' => (int) ($p['errors'] ?? 0),
                 'reserve' => $lang === null ? '' : officeNotifyText('watchman', $k, ['n' => $n], $lang)];
    }
    return $out;
}

/** The pool's reserve: which words, and how many devices more */
function watchmanDisksReserve(array $p): array
{
    $left = $p['left'] ?? null;
    return [$left === null ? 'reserve.unknown' : ($left === 0 ? 'reserve.none' : 'reserve.some'), (int) $left];
}

/** Its words' shape: the situation (entry.hw_unmount_lost, entry.hw_member_last …); switched off, or an array disk: their own */
function watchmanDisksVariant(array $e): ?string
{
    $p = (array) ($e['p'] ?? []);
    $sit = $p['sit'] ?? null;
    if (!in_array($e['kind'] ?? '', ['hw_unmount', 'hw_member'], true) || !isset(DISKSTATE_RANK[$sit])) {
        return null;
    }
    if ($e['kind'] === 'hw_member' && in_array($sit, ['last', 'reserve', 'bare', 'gone'], true)) {
        $sit = !empty($p['array']) ? 'array' : (!empty($p['off']) && $sit !== 'gone' ? 'offline' : $sit);
    }
    return "{$e['kind']}_$sit";
}

/** The stop board of an open entry for the page: calm or not, its sentences' keys (public/lang disk.stop.*) — null: none */
function watchmanDisksBoard(array $e): ?array
{
    return watchmanDisksVariant($e) === null || !watchmanOpen($e) ? null : diskstateBoard((array) $e['p']);
}

/** The board under an entry, in words for a notification ('' none) */
function watchmanDisksStop(array $e, string $lang): string
{
    return watchmanDisksVariant($e) === null ? '' : diskstateBoardText((array) $e['p'], watchmanDisksText($e, $lang), $lang);
}

/** At risk now: an alert — data one wrong click or one more failure from being gone (a pool that shrank: when its disk isn't connected any more) */
function watchmanDisksAlert(array $entries): bool
{
    return (bool) array_filter($entries, fn ($e) => watchmanDisksVariant($e) !== null
        && (DISKSTATE_RANK[$e['p']['sit']] >= 2 || ($e['p']['sit'] === 'shrunk' && !empty($e['p']['gone']) && ($e['p']['left'] ?? null) === 0)));
}
