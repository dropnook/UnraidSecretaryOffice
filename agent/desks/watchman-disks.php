<?php
declare(strict_types=1);

/*
 * The Night Watchman's disks (2.0.4): what fails and Unraid doesn't say, or not what it means. What a disk's or a pool's
 * state is lies in agent/lib/diskstate.php (with the stop boards and where they come from); here: when he looks, what he
 * remembers, what he tells.
 *
 *   hw_unmount  a disk or pool of Unraid's that can't be mounted (fsStatus «Unmountable…») — told, with a board: Unraid offers
 *               ⟦Format⟧ right beside it. Not a new empty disk, not one whose type the user has just changed (a quiet line).
 *   hw_member   a device of a pool that doesn't work, whatever the pool's own state says: ZFS (data, special, dedup, log;
 *               cache and spare a quiet line), btrfs (missing, or its error counters grew) — told once, with what reserve
 *               is left. A device switched off by hand or being replaced right now: a quiet line, or none.
 *
 * Only with the array started (never while it starts, stops, formats or runs in maintenance mode: diskstateReady()), the
 * day's rounds only. Nothing wakes: disks.ini and /sys/fs/btrfs are RAM; `zpool status` and `btrfs filesystem show` are asked
 * about awake pools only, with a time limit; an unmountable disk nobody ever saw mounted is read once, a few MiB, while awake.
 *
 * What he remembers, in state.json `disks`:
 *   mounted  disk id => {n, fs, t}: seen mounted here (how he knows a broken disk from a new one)
 *   blank    disk id => when: looked at, nothing on it
 *   first    key => since when it can't be mounted (one he never saw mounted: told after DISKSTATE_WAIT)
 *   members  a pool device's guid, or <btrfs uuid>:<devid> => {n, id}: its name for when it is gone
 *   errors   <btrfs uuid>:<devid> => its error count at the last look (growth is told, never the count)
 *   known    key => {sit, id, where, t, ok}: what is broken and booked. Ends when he sees it healed, gone or another disk in its place:
 *            the next time it breaks is told anew. While it stays broken it is told once — again only when it got worse.
 */

require_once __DIR__ . '/../lib/diskstate.php';
require_once __DIR__ . '/../lib/where.php';         // waArrayDiskPool()

const WATCH_DISKS_MAX     = 200;            // entries kept in each of his lists
const WATCH_DISKS_TIMEOUT = 15;             // seconds for a look at the pools
const WATCH_DISKS_FORGET  = 400 * 86400;    // a disk not seen mounted for so long

/** His memory in exactly its shape */
function watchmanDisksMem(mixed $m): array
{
    $m = is_array($m) ? $m : [];
    $list = fn (string $k): array => is_array($m[$k] ?? null) ? $m[$k] : [];
    $rows = fn (string $k): array => array_filter($list($k), 'is_array');
    return ['mounted' => $rows('mounted'), 'blank' => array_filter($list('blank'), 'is_int'), 'first' => array_filter($list('first'), 'is_int'),
            'members' => $rows('members'), 'errors' => array_filter($list('errors'), 'is_int'),
            'known' => array_filter($rows('known'), fn ($k) => isset(DISKSTATE_RANK[$k['sit'] ?? '']))];
}

/**
 * The look (outside the lock): null while there is nothing to judge (the array isn't started, no disks.ini).
 *   mounted  disk id => {n, fs} · names: every disk and pool assigned · judged: whose fsStatus says something
 *   unmount  key => {n, id, sit, reason, fs, was} (`blank` for a new one: nothing to tell)
 *   pools    the pools looked at · members: key => {pool, sit, …} · seen: guid => {n, id} · errors: key => count
 */
function watchmanDisksLook(array $paths, array $mem): ?array
{
    if (!isset($paths['disk_state'], $paths['var_ini'], $paths['disks_ini'])) {
        return null;
    }
    $disks = readCfg((string) $paths['disks_ini'], true);
    if (!$disks || !diskstateReady(readCfg((string) $paths['var_ini']))) {
        return null;
    }
    $look = ['mounted' => [], 'names' => [], 'judged' => [], 'unmount' => [], 'blank' => [], 'pools' => [], 'members' => [], 'seen' => [], 'errors' => []];
    $asleep = [];
    foreach ($disks as $section => $d) {
        $name = (string) ($d['name'] ?? $section);
        $asleep[$name] = diskAsleep($d);
        $status = (string) ($d['fsStatus'] ?? '');
        $says = $status === 'Mounted' || str_starts_with($status, 'Unmountable');
        // a pool whose first disk is gone has no serial of its own any more: by its place then
        $id = diskstateId($d) ?: ($says ? "slot:$name" : '');
        if (!in_array($d['type'] ?? '', ['Data', 'Cache'], true) || !preg_match('/^[\w.~-]{1,64}$/D', $name) || $id === '') {
            continue;
        }
        $look['names'][] = $name;
        if ($status === 'Mounted') {
            $look['mounted'][$id] = ['n' => $name, 'fs' => (string) ($d['fsType'] ?? '')];
            $look['judged'][] = $name;
        } elseif ($says) {
            $look['judged'][] = $name;
            $was = $mem['mounted'][$id] ?? (str_starts_with($id, 'slot:') ? array_values(array_filter($mem['mounted'], fn ($m) => ($m['n'] ?? '') === $name))[0] ?? null : null);
            $sit = diskstateUnmountable($d, $was, function () use ($d, $id, $mem, $paths, &$look): string {
                if (isset($mem['blank'][$id])) {
                    return 'blank';
                }
                $c = diskstateContent($d, is_callable($paths['disk_read'] ?? null) ? $paths['disk_read'] : null, (string) ($paths['sys_class_block'] ?? '/sys/class/block'));
                if ($c === 'blank') {
                    $look['blank'][] = $id;
                }
                return $c;
            });
            if ($sit !== null) {
                $look['unmount']["disk:$name"] = ['n' => $name, 'id' => $id, 'sit' => $sit, 'fs' => (string) ($d['fsType'] ?? ''), 'was' => (string) ($was['fs'] ?? ''),
                    'reason' => mb_substr(trim((string) preg_replace('/^Unmountable:?/', '', $status)), 0, 80)];
            }
        }
    }
    watchmanDisksZfs($look, $paths, $disks, $asleep, $mem);
    watchmanDisksBtrfs($look, $paths, $disks, $asleep, $mem);
    return $look;
}

/** The devices of Unraid's awake ZFS pools (a ZFS array disk is a pool of its own, named like the disk) */
function watchmanDisksZfs(array &$look, array $paths, array $disks, array $asleep, array $mem): void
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
    foreach (diskstateZpools($json) ?? [] as $name => $p) {
        $look['pools'][] = (string) $name;
        if ($p['lost'] && !array_filter($p['bad'], fn ($m) => in_array($m['class'], DISKSTATE_NEEDED, true))) {
            // it stands still and every device calls itself ONLINE (recorded: a disk without a second one fails while in use)
            $p['bad'][] = ['guid' => 'pool', 'name' => (string) $name, 'path' => '', 'state' => $p['state'], 'class' => 'data', 'busy' => false, 'here' => false, 'plan' => null, 'left' => 0];
        }
        foreach ($p['bad'] as $m) {
            $who = $mem['members'][$m['guid']] ?? ($m['here'] ? diskstateDisk($m['path'], $disks) : null);
            $look['members']["zfs:{$p['guid']}:{$m['guid']}"] = [
                'pool' => (string) $name, 'fs' => 'zfs', 'sit' => diskstateMember($m, $p, waArrayDiskPool((string) $name)), 'busy' => $m['busy'],
                'n' => (string) ($who['n'] ?? ''), 'id' => (string) ($who['id'] ?? ''), 'dev' => $who === null ? basename($m['path'] ?: $m['name']) : '',
                'state' => $m['state'], 'class' => $m['class'],
                // the pool's reserve, not only its group's: another group may have none
                'left' => in_array($m['class'], DISKSTATE_NEEDED, true) ? ($p['lost'] ? 0 : $p['left']) : $p['left']];
        }
    }
}

/** The devices of Unraid's btrfs pools and array disks: missing, or with more errors than at the last look */
function watchmanDisksBtrfs(array &$look, array $paths, array $disks, array $asleep, array $mem): void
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
        $look['pools'][] = $name;
        $grew = [];
        foreach ($fs['members'] as $devid => $m) {
            $key = "{$fs['uuid']}:$devid";
            if ($m['errors'] !== null) {
                $look['errors'][$key] = $m['errors'];
                $grew[$devid] = isset($mem['errors'][$key]) ? $m['errors'] - (int) $mem['errors'][$key] : 0;
            }
        }
        // who is who: asked once, while the pool is awake (devid => device isn't in /sys)
        $new = array_filter(array_keys($fs['members']), fn ($devid) => !$fs['members'][$devid]['missing'] && !isset($mem['members']["{$fs['uuid']}:$devid"]));
        if ($new && !baseAsleep($name, $asleep)) {
            [$exit, $out] = run([(string) ($paths['btrfs'] ?? 'btrfs'), 'filesystem', 'show', $fs['uuid']], WATCH_DISKS_TIMEOUT);
            foreach ($exit === 0 ? diskstateBtrfsPaths($out) : [] as $devid => $path) {
                if (($who = diskstateDisk($path, $disks)) !== null) {
                    $look['seen']["{$fs['uuid']}:$devid"] = $who;
                }
            }
        }
        foreach ($fs['members'] as $devid => $m) {
            $sit = $m['missing'] ? diskstateMember(['class' => 'data', 'state' => 'MISSING', 'plan' => $fs['plan'], 'left' => $fs['left']], $fs, ($d['type'] ?? '') === 'Data')
                : (($grew[$devid] ?? 0) > 0 ? 'errors' : null);
            if ($sit === null) {
                continue;
            }
            $who = $mem['members']["{$fs['uuid']}:$devid"] ?? $look['seen']["{$fs['uuid']}:$devid"] ?? null;
            $look['members']["btrfs:{$fs['uuid']}:$devid" . ($sit === 'errors' ? ':errors' : '')] = [
                'pool' => $name, 'fs' => 'btrfs', 'sit' => $sit, 'busy' => false, 'n' => (string) ($who['n'] ?? ''), 'id' => (string) ($who['id'] ?? ''),
                'dev' => $who === null ? "devid $devid" : '', 'state' => $m['missing'] ? 'MISSING' : 'ERRORS', 'class' => 'data', 'left' => $fs['left']]
                + ($sit === 'errors' ? ['grew' => $grew[$devid], 'errors' => $m['errors']] : []);
        }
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
    $mem = watchmanDisksMem($st['disks'] ?? null);
    if ($fresh) {
        $mem['known'] = [];
    }
    $added = [];
    $is = [];
    foreach ($look['mounted'] as $id => $m) {
        $mem['mounted'][$id] = $m + ['t' => $now];
        unset($mem['blank'][$id]);              // formatted since
    }
    foreach ($look['blank'] as $id) {
        $mem['blank'][$id] ??= $now;
    }
    foreach ($look['unmount'] as $key => $x) {
        $is[$key] = true;
        $first = $mem['first']["$key|{$x['id']}"] ??= $now;
        if ($first > $now) {
            $first = $mem['first']["$key|{$x['id']}"] = $now;       // the clock was ahead then
        }
        if (in_array($x['sit'], ['unsure', 'unread'], true) && $now - $first < DISKSTATE_WAIT && !isset($mem['known'][$key])) {
            continue;                           // assigned a moment ago, perhaps: the user is at it
        }
        $added[] = watchmanDisksNote($book, $mem, 'hw_unmount', $key, ['name' => $x['n'], 'id' => $x['id'], 'sit' => $x['sit'], 'reason' => $x['reason'],
            'fs' => $x['fs'], 'was' => $x['was']], $x['id'], $x['n'], $now);
    }
    foreach ($look['members'] as $key => $x) {
        $is[$key] = true;
        if ($x['busy'] && !isset($mem['known'][$key])) {
            continue;                           // being replaced: the user is at it
        }
        $p = ['pool' => $x['pool'], 'name' => $x['n'] !== '' ? $x['n'] : $x['dev'], 'id' => $x['id'], 'sit' => $x['sit'], 'state' => $x['state'], 'class' => $x['class'],
              'left' => $x['left'], 'fs' => $x['fs']] + (isset($x['grew']) ? ['grew' => $x['grew'], 'errors' => $x['errors']] : []);
        if ($x['sit'] === 'errors') {
            // the kernel's log says the same (hw_io): once is enough; its entry ends with the day, the next growth is a new one
            $io = watchmanDisksLogged($book, $p, $now);
            $added[] = watchmanHwNote($book, 'hw_member', "hw_member:$key", $p, !$io, $now, 86400);
            continue;
        }
        $added[] = watchmanDisksNote($book, $mem, 'hw_member', $key, $p, $x['id'], $x['pool'], $now);
    }
    // what is over: he looked, and it is healed, replaced or no longer assigned. Not looked at (asleep, starting): stays
    foreach ($mem['known'] as $key => $k) {
        $where = (string) ($k['where'] ?? '');
        $looked = str_starts_with((string) $key, 'disk:') ? in_array($where, $look['judged'], true) : in_array($where, $look['pools'], true);
        if (isset($is[$key]) || (!$looked && in_array($where, $look['names'], true))) {
            continue;
        }
        watchmanDisksOver($book, (string) $key, $now);
        unset($mem['known'][$key]);
    }
    $mem['first'] = array_filter($mem['first'], function (string $f) use ($is, $look): bool {
        $key = explode('|', $f, 2)[0];
        $name = substr($key, 5);                // disk:<name>
        return isset($is[$key]) || (in_array($name, $look['names'], true) && !in_array($name, $look['judged'], true));
    }, ARRAY_FILTER_USE_KEY);
    foreach ($look['seen'] as $guid => $who) {
        unset($mem['members'][$guid]);          // the newest last
        $mem['members'][$guid] = $who;
    }
    $mem['errors'] = array_replace($mem['errors'], $look['errors']);
    $mem['mounted'] = array_filter($mem['mounted'], fn ($m) => clockPast((int) ($m['t'] ?? 0), $now) > $now - WATCH_DISKS_FORGET);
    $st['disks'] = ['v' => 1] + array_map(fn (array $l) => array_slice($l, -WATCH_DISKS_MAX, null, true), $mem);
    return array_values(array_filter($added));
}

/**
 * Something broken: booked once, brought up to date while its entry is open. Another disk in its place, or worse than it was
 * told: told again (a noted entry stays as it is, a new one comes).
 */
function watchmanDisksNote(array &$book, array &$mem, string $kind, string $key, array $p, string $id, string $where, int $now): ?string
{
    $rank = DISKSTATE_RANK[$p['sit']];
    $k = $mem['known'][$key] ?? null;
    $serial = fn (string $x): bool => $x !== '' && !str_starts_with($x, 'slot:');
    if ($k !== null && $serial($id) && $serial((string) ($k['id'] ?? '')) && $k['id'] !== $id) {
        watchmanDisksOver($book, $key, $now);
        $k = null;                              // another disk by now
    }
    $worse = $k !== null && $rank > DISKSTATE_RANK[$k['sit']];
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
    // `ok`: answered (its entry may leave the book after its 90 days, the disk is as broken as before)
    $ok = $k !== null && !$worse && ($noted || !empty($k['ok']));
    $mem['known'][$key] = ['sit' => $p['sit'], 'id' => $id, 'where' => $where, 't' => $worse || $k === null ? $now : (int) $k['t']] + ($ok ? ['ok' => true] : []);
    if ($open !== null) {
        if (($book[$open]['p'] ?? []) !== $p) {
            $book[$open]['p'] = $p;
            $book[$open]['last'] = $now;
        }
        if ($worse) {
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

/** Its open entry, closed by himself: it is over */
function watchmanDisksOver(array &$book, string $key, int $now): void
{
    foreach ($book as $i => $e) {
        if (in_array($e['key'] ?? '', ["hw_unmount:$key", "hw_member:$key"], true) && watchmanOpen($e)) {
            $book[$i]['noted'] = $now;
            $book[$i]['by'] = 'healed';
        }
    }
}

/** Has his book read or write errors of this pool from the kernel's log, within a day (hw_io)? */
function watchmanDisksLogged(array $book, array $p, int $now): bool
{
    foreach ($book as $e) {
        $disk = (string) ($e['p']['disk'] ?? '');
        if (($e['kind'] ?? '') === 'hw_io' && (int) ($e['last'] ?? 0) > $now - 86400 && $disk !== ''
            && ($disk === $p['name'] || preg_replace('/\d+$/', '', $disk) === $p['pool'] || $disk === $p['pool'])) {
            return true;
        }
    }
    return false;
}

// ===================================================================== words

/** An entry's words; `reserve` in words of $lang (null: the page writes it itself) */
function watchmanDisksText(array $e, ?string $lang): array
{
    $p = (array) ($e['p'] ?? []);
    $out = ['name' => (string) ($p['name'] ?? '') ?: '?', 'fs' => diskstateFs((string) ($p['fs'] ?? '')), 'was' => diskstateFs((string) ($p['was'] ?? '')),
            'reason' => (string) ($p['reason'] ?? '')];
    if (($e['kind'] ?? '') === 'hw_member') {
        [$k, $n] = watchmanDisksReserve($p);
        $out += ['pool' => (string) ($p['pool'] ?? ''), 'state' => (string) ($p['state'] ?? ''), 'grew' => (int) ($p['grew'] ?? 0), 'errors' => (int) ($p['errors'] ?? 0),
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

/** Its words' shape: the situation (entry.hw_unmount_lost, entry.hw_member_last …) */
function watchmanDisksVariant(array $e): ?string
{
    $sit = $e['p']['sit'] ?? null;
    return in_array($e['kind'] ?? '', ['hw_unmount', 'hw_member'], true) && isset(DISKSTATE_RANK[$sit]) ? "{$e['kind']}_$sit" : null;
}

/** The stop board under an entry, in words for a notification ('' none) */
function watchmanDisksStop(array $e, string $lang): string
{
    return watchmanDisksVariant($e) === null ? '' : diskstateStopText((string) $e['p']['sit'], watchmanDisksText($e, $lang), $lang);
}

/** At risk now: an alert — data one wrong click or one more failure from being gone */
function watchmanDisksAlert(array $entries): bool
{
    return (bool) array_filter($entries, fn ($e) => watchmanDisksVariant($e) !== null && DISKSTATE_RANK[$e['p']['sit']] >= 2);
}
