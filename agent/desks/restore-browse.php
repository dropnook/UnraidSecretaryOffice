<?php
declare(strict_types=1);

/*
 * Mr. Restori's file browser (the restore matrix of 2026-10, gap 4: cells A1, A2, A3) — functions only, loaded by
 * restore.php. Single files and folders at any depth of a moment come back from the page, three ways like one path out
 * of Kopia (restore-paths.php): next to what is there (<name>.restored-<time>), swapped in (what is there put aside
 * first, «Put back» puts it back), or into a restore folder of the office's share (restore/files/<…>-<time>/…).
 *
 *   local     a moment of a share, an app's or a VM's folder: a local snapshot (ZFS .zfs/snapshot/<name>/…, a btrfs
 *             disk's snapshot folder), what Kopia brought back, or what was pulled back from a partner (its read-only
 *             mount) — the moments of step 4 (rsMoments). A folder's content is the union of its parts on the share's
 *             pools and disks, like shfs shows it. A dataset inside is looked up in its own snapshots (rsLocate of the
 *             deep path).
 *   named     Ms. Snapshotini's link (`zsnap`): exactly that ZFS snapshot, by its name — no list of the others, no cap, only
 *             the place it lies on, one mount per request (rsNamedFrom() and below).
 *   kept      a partner's copy kept here (the door's datasets, never mounted): the moment's snapshot mounted read-only
 *             in RAM (RUN_DIR) for the look and unmounted again, like rspPeek; a pick of it only goes into the restore
 *             folder — the partner's copy is never touched, nothing of it replaces anything here.
 *   at partner  my copy at a partner comes over whole first (Restori's «At <partner>» → «Bring back…», the door sends a
 *             unit, never a path); once here it is a moment of the share like any other.
 *
 * Browsing lists ONE folder per request (a page's request in the agent's round — never in the tick), paged and with a
 * search over the whole folder. Names come from the moment only in exactly their shape: no . or .., no control character
 * (named in `left`, never offered); a link is shown as a link (its text), never followed — no folder of the path may be
 * one. A sleeping pool or disk is never read: said, with «wake» (rsWake, only on the user's tick).
 */

const RS_BROWSE_PAGE = 200;         // entries of one folder per page
const RS_BROWSE_READ = 20000;       // names of one folder read at most (more: the search narrows it)
const RS_PICK_MAX = 100;            // files and folders picked at once
const RS_PICK_DIR = 'restore/files';                     // the restore folder in the office's share
const RS_PEEK_RE = '/^restore-peek-[0-9a-z-]{1,40}$/D';  // a kept moment mounted in RAM for a look or a copy

// ===================================================================== names and links

/**
 * The files and folders picked, as the page sends them: paths below the browse's start, each a clean relative path
 * (rsKopiaRel), each once, none inside another one picked (the folder brings it along)
 *
 * @return list<string>
 */
function rsPickItems(mixed $v): array
{
    if (!is_array($v) || !$v || count($v) > RS_PICK_MAX || !array_is_list($v)) {
        throw new Problem(is_array($v) && count($v) > RS_PICK_MAX ? 'restore_pick_too_many' : 'restore_nothing_chosen', ['max' => RS_PICK_MAX]);
    }
    $items = [];
    foreach ($v as $x) {
        $rel = rsKopiaRel($x);
        if ($rel === '') {
            throw new Problem('unknown_target', ['target' => '/']);
        }
        $items[$rel] = true;
    }
    $items = array_keys($items);
    sort($items, SORT_STRING);
    $out = [];
    foreach ($items as $rel) {
        $rel = (string) $rel;
        if (!array_filter($out, fn ($o) => under($rel, $o))) {
            $out[] = $rel;
        }
    }
    return $out;
}

/**
 * One folder of a moment: the union of what its parts hold there (the first part's entry when a name lies on two, the
 * primary storage first), folders first, by name; a search ($q, any part of a name, case ignored) over the whole folder.
 * What he leaves himself (the storeroom, <name>.restored-/.aside-/.putback-<time>, .zfs) is left out; a name with a
 * control character is named in `left` (as `ls -b` shows it), never offered.
 *
 * @param list<array{base:string, path:string}> $dirs
 * @return array{entries: list<array{name:string, type:string, bytes:?int, time:?int, link:?string, bases:list<string>}>, total:int, offset:int, more:int, cut:bool, left:list<string>}
 */
function rsBrowseList(array $dirs, string $q, int $offset): array
{
    $names = $left = [];
    $cut = false;
    $q = mb_strtolower(trim($q));
    foreach ($dirs as $d) {
        $h = @opendir($d['path']);
        if (!$h) {
            continue;
        }
        while (($n = readdir($h)) !== false) {
            if ($n === '.' || $n === '..' || $n === '.zfs' || $n === RS_STOREROOM || $n === OFFICE_STOREROOM_OLD || preg_match(RS_OWN_LEFTOVER, $n)) {
                continue;
            }
            if (preg_match('/[\x00-\x1f\x7f]/', $n) || strlen($n) > RS_NAME_MAX) {
                $left[rsNameShown($n)] = true;
                continue;
            }
            if ($q !== '' && !str_contains(mb_strtolower($n), $q)) {
                continue;
            }
            if (isset($names[$n])) {
                $names[$n]['bases'][] = (string) $d['base'];
                continue;
            }
            if (count($names) >= RS_BROWSE_READ) {
                $cut = true;
                continue;
            }
            $st = @lstat("{$d['path']}/$n");
            $mode = $st ? $st['mode'] & 0170000 : 0;
            $type = $mode === 0120000 ? 'l' : ($mode === 0040000 ? 'd' : 'f');
            $names[$n] = ['name' => $n, 'type' => $type, 'bytes' => $type === 'f' && $st ? (int) $st['size'] : null, 'time' => $st ? (int) $st['mtime'] : null,
                          'link' => null, 'bases' => [(string) $d['base']], 'dir' => $d['path']];
        }
        closedir($h);
    }
    $list = array_values($names);
    usort($list, fn ($a, $b) => [$a['type'] !== 'd', mb_strtolower($a['name'])] <=> [$b['type'] !== 'd', mb_strtolower($b['name'])] ?: strcmp($a['name'], $b['name']));
    $total = count($list);
    $offset = max(0, min($offset, max(0, $total - 1)));
    $page = array_slice($list, $offset, RS_BROWSE_PAGE);
    foreach ($page as &$e) {
        if ($e['type'] === 'l') {
            $t = @readlink("{$e['dir']}/{$e['name']}");      // shown, never followed
            $e['link'] = $t === false ? '' : mb_strcut(rsNameShown($t), 0, 300, 'UTF-8');
        }
        unset($e['dir']);
    }
    unset($e);
    $left = array_keys($left);
    sort($left, SORT_STRING);
    return ['entries' => $page, 'total' => $total, 'offset' => $offset, 'more' => max(0, $total - $offset - count($page)), 'cut' => $cut, 'left' => $left];
}

// ===================================================================== where a browse starts

/**
 * Where a browse or a pick starts: a unit of his (an app's or VM's folder, a share an app binds whole) or a share of his
 * «Shares» tile (`path`), or Ms. Snapshotini's snapshot (`zsnap`, rsNamedFrom()). Never the office's share or the backup
 * place (their packages come back as earlier versions), never a pool's own top.
 *
 * @return array{root:string, owner:array, snap:string, named?:array}
 */
function rsBrowseFrom(array $r, array $state, array $ctx): array
{
    $z = optText($r, 'zsnap');
    if ($z === '') {
        $root = rtrim(textField($r, 'path'), '/');
        $owner = rsUnitOwner($state, $root) ?? rsShareOwner($state, $root);
        if (!$owner || !rsCleanPath($root)) {
            throw new Problem('unknown_target', ['target' => $root]);
        }
        return ['root' => $root, 'owner' => $owner, 'snap' => optText($r, 'snap')];
    }
    return rsNamedFrom($z, $r, $state, $ctx);
}

// ===================================================================== one ZFS snapshot by its name (Ms. Snapshotini's link)

/**
 * The ZFS datasets mounted now, by the mount table (RAM — no command, no disk): mountpoint => dataset
 *
 * @return array<string, string>
 */
function rsZfsMounted(): array
{
    $out = [];
    foreach (rspMounts() as $ds => $points) {
        foreach (str_contains((string) $ds, '@') ? [] : $points as $mp) {
            $out[(string) $mp] = (string) $ds;
        }
    }
    return $out;
}

/**
 * Where a browse or a pick of one named snapshot starts (`zsnap` <dataset>@<name>; `share` = the plain folder, for a pool's
 * or disk's root dataset; `guid` = the snapshot the link was made for): the folder its dataset is mounted at, as a share path
 * — nothing above it, it isn't in this snapshot. Only a dataset mounted in a share of his list on one of Unraid's pools and
 * disks (never the office's share or the backup place). No disk is touched, no snapshot looked at.
 *
 * @return array{root:string, owner:array, snap:string, named:array{snapshot:string, name:string, guid:string, base:string, mp:string, live:string, at:string}}
 */
function rsNamedFrom(string $z, array $r, array $state, array $ctx): array
{
    $guid = optText($r, 'guid');
    $share = optText($r, 'share');
    if (!preg_match('#^([A-Za-z0-9][A-Za-z0-9_.:/ -]{0,249})@([A-Za-z0-9_.:+ -]{1,200})$#D', $z, $m) || ($guid !== '' && !preg_match('/^\d{1,20}$/D', $guid))
        || str_contains($share, '/') || ($share !== '' && rsKopiaRel($share) !== $share)) {
        throw new Problem('unknown_target', ['target' => mb_substr($z, 0, 300)]);
    }
    $mnt = rtrim((string) ($ctx['mnt'] ?? '/mnt'), '/');
    $mounted = rsZfsMounted();
    foreach (array_keys($mounted, $m[1], true) as $mp) {
        $mp = (string) $mp;
        if (!preg_match('#^' . preg_quote($mnt, '#') . '/([^/]+)(?:/(.+))?$#D', $mp, $x) || ($ctx['fs'][$x[1]] ?? '') !== 'zfs'
            || (!empty($ctx['disks']) && !isset($ctx['disks'][$x[1]])) || isset($x[2]) === ($share !== '')) {
            continue;
        }
        $below = $x[2] ?? $share;
        if ($share !== '' && isset($mounted["$mp/$share"])) {
            throw new Problem('restore_browse_own_dataset', ['share' => $share]);       // the folder there is another dataset's now
        }
        $parts = explode('/', $below);
        $root = "/mnt/user/$parts[0]";
        // the unit nearest to it: the share's top folder an app or VM owns, else the share itself
        $owner = (isset($parts[1]) ? rsUnitOwner($state, "$root/$parts[1]") : null) ?? rsUnitOwner($state, $root) ?? rsShareOwner($state, $root);
        if ($owner && rsCleanPath("/mnt/user/$below")) {
            return ['root' => "/mnt/user/$below", 'owner' => $owner, 'snap' => rsMomentKey(['name' => $m[2], 'ours' => backupIsEngineSnap($m[2], $ctx['prefixes'] ?? [])]),
                    'named' => ['snapshot' => $z, 'name' => $m[2], 'guid' => $guid, 'base' => $x[1], 'mp' => $mp, 'live' => "$mnt/$x[1]/$below", 'at' => "$mnt/$x[1]/"]];
        }
    }
    throw new Problem('restore_browse_not_share', ['snapshot' => $z]);
}

/** A snapshot asked by its name alone: {guid, time, txg}; null: there is none of that name (any other failure is a Problem) */
function rsNamedLook(string $snapshot): ?array
{
    [$exit, $out, $err] = run([$GLOBALS['rs']['zfs_bin'] ?? rspZfs(), 'list', '-Hp', '-t', 'snapshot', '-o', 'name,guid,creation,createtxg', $snapshot], 60);
    foreach ($exit === 0 ? rows($out) : [] as $f) {
        if (count($f) >= 4 && $f[0] === $snapshot) {
            return ['guid' => $f[1], 'time' => num($f[2]), 'txg' => $f[3]];
        }
    }
    if ($exit !== 0 && !str_contains($err, 'does not exist')) {
        throw new Problem('restore_peek_failed', ['snapshot' => $snapshot]);
    }
    return null;
}

/**
 * Were two snapshots of the same name — a dataset's and that of one mounted inside it — taken together? A name alone says
 * nothing (`manual` on each, days apart). The office's engine and Ms. Snapshotini take all of a pool in one command: the
 * same transaction (createtxg, comparable only within one pool). One command per dataset or pool (Sanoid's
 * `recursive = yes`): at most RS_SAME_RUN apart. The engine's own, one command per pool, are known by their run's stamp (`ours`).
 *
 * @param array{time:int, txg:string} $a  rsNamedLook() of $snapA
 * @param array{time:int, txg:string} $b  … of $snapB
 */
function rsSameMoment(string $snapA, array $a, string $snapB, array $b): bool
{
    return (rsSnapPool($snapA) === rsSnapPool($snapB) && $a['txg'] === $b['txg']) || abs($a['time'] - $b['time']) <= RS_SAME_RUN;
}

/** The pool of a dataset or snapshot */
function rsSnapPool(string $name): string
{
    return (string) preg_replace('#[/@].*$#s', '', $name);
}

/**
 * The datasets the folder $sub (below the start) lies in by what is mounted now, the innermost first, the named one last:
 * mountpoint => dataset
 *
 * @return array<string, string>
 */
function rsNamedChain(array $named, string $sub): array
{
    $live = $named['live'] . $sub;
    $in = array_filter(rsZfsMounted(), fn ($at) => strlen((string) $at) > strlen($named['mp']) && $at !== $named['live']
        && under((string) $at, $named['live']) && under($live, (string) $at), ARRAY_FILTER_USE_KEY);
    uksort($in, fn ($a, $b) => strlen((string) $b) <=> strlen((string) $a));
    return $in + [$named['mp'] => explode('@', $named['snapshot'], 2)[0]];
}

/**
 * The one moment of a named snapshot, in the shape of rsBrowseMoments() — by its name: the others aren't listed, none is
 * looked into, only its own pool and that of the datasets on the way to $subs (never none) may be «asleep» (with «wake»
 * woken first; asked before ZFS is). Gone, or another one under the same name by now (its guid isn't the link's): refused.
 *
 * @return array{moments: list<array>, moment: ?array, asleep: list<string>, woken: list<string>, share: string, failed: list<string>}
 */
function rsNamedMoment(array $from, bool $wake, array &$ctx, array $subs): array
{
    $n = $from['named'];
    $woke = ['woken' => [], 'failed' => []];
    $pools = [$n['base']];
    foreach ($subs as $sub) {
        array_push($pools, ...array_map('rsSnapPool', array_values(rsNamedChain($n, $sub === '' ? '' : "/$sub"))));
    }
    $sleeping = function () use ($pools, &$ctx): array {         // by reference: asked again after the waking
        return array_values(array_filter(array_unique($pools), fn ($p) => baseAsleep($p, $ctx['asleep'] ?? [])));
    };
    if ($wake && $sleeping()) {
        $woke = rsWake($sleeping(), $ctx);
        if ($woke['woken'] && !empty($ctx['zfs_kept'])) {
            rsContextZfs($ctx, $woke['woken']);         // a plan's look at the server: its datasets too
        }
        $ctx['now'] = [];
    }
    $out = ['moments' => [], 'moment' => null, 'asleep' => [], 'woken' => $woke['woken'], 'share' => explode('/', $from['root'])[3], 'failed' => $woke['failed']];
    if ($sleeping()) {
        return ['asleep' => $sleeping()] + $out;
    }
    $is = rsNamedLook($n['snapshot']);
    if ($is === null) {
        throw new Problem('restore_snapshot_gone', ['snapshot' => $n['snapshot']]);
    }
    if ($n['guid'] !== '' && $n['guid'] !== $is['guid']) {
        throw new Problem('restore_snapshot_other', ['snapshot' => $n['snapshot']]);
    }
    $top = "$n[mp]/.zfs/snapshot/$n[name]";
    $moment = ['id' => $from['snap'], 'key' => $from['snap'], 'name' => $n['name'], 'time' => $is['time'], 'ours' => str_starts_with($from['snap'], 'run:'), 'kopia' => false, 'aside' => null,
               'parts' => [$n['base'] => ['path' => $top . substr($n['live'], strlen($n['mp'])), 'snap' => $n['snapshot'], 'name' => $n['name'], 'time' => $is['time'], 'top' => $top]],
               'named' => ['guid' => $is['guid'], 'time' => $is['time'], 'txg' => $is['txg'], 'ours' => str_starts_with($from['snap'], 'run:')] + $n];
    return ['moments' => [$moment], 'moment' => $moment] + $out;
}

/**
 * Where the folder (or item) $sub lies in a named snapshot: for a dataset mounted inside, in that dataset's snapshot of the
 * same name when it was taken with it (rsSameMoment()) — its own time and guid go along; else in the named snapshot itself,
 * as it lay there then (`stub`: where that dataset is mounted now — an empty folder there says nothing about its files).
 * One snapshot either way.
 *
 * @return list<array{base:string, path:string, snap:string, top:string, guid:string, time:int, stub:?string, own:string}>
 */
function rsNamedItem(array $named, string $sub): array
{
    $live = $named['live'] . $sub;
    $stub = null;
    foreach (rsNamedChain($named, $sub) as $mp => $ds) {
        $mp = (string) $mp;
        $snap = "$ds@$named[name]";
        $is = $mp === $named['mp'] ? $named : rsNamedLook($snap);
        if ($is !== null && ($named['ours'] || rsSameMoment($snap, $is, $named['snapshot'], $named))) {
            $top = "$mp/.zfs/snapshot/$named[name]";
            return [['base' => $named['base'], 'path' => $top . substr($live, strlen($mp)), 'snap' => $snap, 'top' => $top, 'guid' => $is['guid'], 'time' => $is['time'],
                     'stub' => $stub === null ? null : $top . substr($stub, strlen($mp)), 'own' => $stub === null ? '' : substr($stub, strlen($named['at']))]];
        }
        $stub = $mp;
    }
    return [];
}

/**
 * His usual browser, a dataset inside: its snapshot of the moment's name with its own time and guid — null when there is
 * none any more, false when it is another moment's (a `name:` moment only: the engine's carry their run's minute)
 */
function rsInnerSource(array $s, array $moment, array $asleep): array|false|null
{
    $is = rsNamedLook((string) $s['snap']);
    $of = (string) (($moment['parts'][$s['base']] ?? array_values($moment['parts'])[0] ?? [])['snap'] ?? '');
    if ($is !== null && str_starts_with((string) $moment['key'], 'name:') && $of !== $s['snap']) {
        $was = str_contains($of, '@') && !baseAsleep(rsSnapPool($of), $asleep) ? rsNamedLook($of) : null;
        if ($was === null || !rsSameMoment((string) $s['snap'], $is, $of, $was)) {
            return false;
        }
    }
    return $is === null ? null : ['guid' => $is['guid'], 'time' => $is['time']] + $s;
}

/** A moment as the page lists it */
function rsBrowseMoment(array $m): array
{
    return ['id' => $m['id'], 'name' => $m['name'], 'time' => $m['time'], 'ours' => $m['ours'], 'kopia' => $m['kopia'], 'aside' => $m['aside'] ?? null,
            'partner' => $m['partner'] ?? null, 'usb' => $m['usb'] ?? null, 'bases' => array_map('strval', array_keys($m['parts']))];
}

/**
 * The folder (or item) $rel below $root in a moment, in each part holding it: the chosen moment's parts plus the path
 * below (located for the start already — no other snapshot touched, review 1.81.0, S2); only a dataset of its own inside
 * $root is looked up in its own snapshots (rsLocate of the deep path), what Kopia or a partner brought back by the path
 * inside it; a snapshot named in the link in itself alone (rsNamedItem()). A dataset inside whose snapshot of that name is
 * another moment's (or whose folder lay empty in the snapshot): refused, `restore_browse_own_dataset`. Never through a
 * link — from the moment's top down (rsLinkBelow(), S1).
 *
 * @return array{0: list<array{base:string, path:string, snap:?string, top:?string, guid?:string, time?:int}>, 1: bool}  [where, a link was in the way]
 */
function rsBrowseSources(array $moment, string $root, string $rel, array &$ctx, bool $item = false, string $tag = 'browse'): array
{
    $sub = $rel === '' ? '' : "/$rel";
    $named = isset($moment['named']);
    $inner = false;
    if ($named) {
        $src = rsNamedItem($moment['named'], $sub);
    } elseif (!$moment['kopia'] && $rel !== '' && rsBrowseInner($root, "$root/$rel", $ctx)) {
        [$src] = rsItemSources($moment, rsLocate("$root/$rel", $ctx), $sub);
        $inner = true;
    } else {
        $src = rsMomentItem($moment, $sub);
    }
    $ok = [];
    $link = false;
    foreach ($src as $s) {
        // the folder itself and every folder above it inside the moment; an item picked may be a link (copied as one)
        $top = (string) ($s['top'] ?? '');
        if ($top === '') {
            $link = true;
            continue;
        }
        // a ZFS snapshot under a mount of the office's own, never its automount (restore-mounts.php): the paths given
        // back are that mount's, held for $tag (the browse: rsBrowse() lets go; a plan: rsPlan() names them back)
        if (under((string) $s['path'], $top)) {
            $which = $named ? rsSnapReadWhich($top, $ctx['asleep'] ?? null) : null;
            if (is_array($which) && $which['snapshot'] !== $s['snap']) {
                throw new Problem('restore_browse_not_share', ['snapshot' => $s['snap']]);      // two datasets on one mountpoint: never the other one
            }
            $real = rsSnapReal($top, $tag, $ctx['asleep'] ?? null);
            if ($real === null) {
                if (($s['snap'] ?? null) === ($moment['named']['snapshot'] ?? false)) {
                    throw new Problem('restore_peek_failed', ['snapshot' => $s['snap']]);       // there, but no mount of it: never «not in it»
                }
                continue;                   // its pool asleep now, the snapshot gone: not offered
            }
            $s['path'] = $real . substr((string) $s['path'], strlen($top));
            $s['top'] = $real;
            $stub = isset($s['stub']) ? $real . substr((string) $s['stub'], strlen($top)) : null;
            if ($stub !== null && is_dir($stub) && !rsLinkBelow($real, $stub) && count(@scandir($stub) ?: []) === 2) {
                throw new Problem('restore_browse_own_dataset', ['share' => $s['own']]);
            }
        }
        // a named snapshot's dataset inside may be taken whole (its top); his usual browser refuses that
        if (rsLinkBelow((string) $s['top'], $item && !($named && $s['path'] === $s['top']) ? dirname((string) $s['path']) : (string) $s['path'])) {
            $link = true;
        } else {
            $is = $inner && str_contains((string) $s['snap'], '@') ? rsInnerSource($s, $moment, $ctx['asleep'] ?? []) : $s;
            if ($is === false) {
                $at = rtrim((string) ($ctx['mnt'] ?? '/mnt'), '/') . "/$s[base]/";
                throw new Problem('restore_browse_own_dataset', ['share' => substr((string) preg_replace('#/\.zfs/snapshot/.*$#sD', '', $top), strlen($at))]);
            }
            if ($is !== null && ($item ? rsThere((string) $s['path']) : is_dir($s['path']))) {
                $ok[] = $is;
            }
        }
    }
    return [$ok, $link];
}

/**
 * Does $deep lie in a dataset of its own inside $root's dataset, on any of the share's bases? Then the parent's snapshot
 * holds only its empty stub: the dataset's own snapshots are the moment's (rsLocate of the deep path)
 */
function rsBrowseInner(string $root, string $deep, array &$ctx): bool
{
    $sp = rsSharePath($root, $ctx);
    if (!$sp || !str_starts_with($root, '/mnt/user/')) {
        return false;
    }
    $mnt = rtrim((string) ($ctx['mnt'] ?? '/mnt'), '/');
    foreach ($sp[2] !== null ? [$sp[2]] : rsShareBases($sp[0], $ctx) as $base) {
        $liveRoot = "$mnt/$base/" . substr($root, strlen('/mnt/user/'));
        $liveDeep = "$mnt/$base/" . substr($deep, strlen('/mnt/user/'));
        foreach ($ctx['zfs'] ?? [] as $mp => $ds) {
            if ($mp !== $liveRoot && under((string) $mp, $liveRoot) && under($liveDeep, (string) $mp)) {
                return true;
            }
        }
    }
    return false;
}

/**
 * The moments of a unit and the one asked for (else the newest whose parts hold it) — and the sleeping parts (named,
 * never read; with «wake» woken first and waited for)
 *
 * @return array{moments: list<array>, moment: ?array, asleep: list<string>, woken: list<string>, share: string, failed: list<string>}
 */
function rsBrowseMoments(string $root, string $snap, bool $wake, array &$ctx, ?array $owner = null): array
{
    $sp = rsSharePath($root, $ctx);
    if (!$sp || $sp[2] !== null) {
        throw new Problem('unknown_target', ['target' => $root]);
    }
    $share = $sp[0];
    $woke = ['woken' => [], 'failed' => []];
    if ($wake) {
        $sleeping = array_values(array_filter(array_map('strval', rsShareBases($share, $ctx)), fn ($b) => baseAsleep($b, $ctx['asleep'] ?? [])));
        if ($sleeping) {
            $woke = rsWake($sleeping, $ctx);
            $z = array_values(array_filter($woke['woken'], fn ($b) => ($ctx['fs'][$b] ?? '') === 'zfs'));
            if ($z) {
                rsContextZfs($ctx, $z);
            }
            $ctx['now'] = [];
        }
    }
    $places = rsLocate($root, $ctx);
    $asleep = array_values(array_map(fn ($p) => (string) $p['base'], array_filter($places, fn ($p) => $p['asleep'])));
    $moments = rsMoments($places, array_merge(rsKopiaRestored($root, $ctx), rspRestored($root), rsFilesStates($root, $owner, $ctx)));
    $moment = null;
    foreach ($moments as $m) {
        if ($snap !== '' ? $m['id'] === $snap : (bool) rsItemSources($m, $places)[0]) {
            $moment = $m;
            break;
        }
    }
    if ($snap !== '' && !$moment && !$asleep) {
        throw new Problem('unknown_target', ['target' => $snap]);
    }
    return ['moments' => $moments, 'moment' => $moment, 'asleep' => $asleep, 'woken' => $woke['woken'], 'failed' => $woke['failed'], 'share' => $share];
}

// ===================================================================== a partner's copy kept here

/** A kept unit's moment: the pair, the unit, its snapshot named in his look — [kept, unit, snapshot] or a Problem */
function rsKeptMoment(string $id, string $unit, string $snap): array
{
    $k = isset($GLOBALS['rs']['kept_one']) ? ($GLOBALS['rs']['kept_one'])($id) : rspKeptOne($id);
    if (!$k) {
        throw new Problem('unknown_target', ['target' => $id]);
    }
    foreach ($k['units'] as $u) {
        if ($u['unit'] !== $unit) {
            continue;
        }
        if ($k['asleep']) {
            return [$k, $u, null];
        }
        foreach ($u['snaps'] as $s) {
            if ($s['name'] === $snap) {
                return [$k, $u, $s + ['id' => "{$u['dataset']}@{$s['name']}"]];
            }
        }
    }
    throw new Problem('unknown_target', ['target' => "$unit@$snap"]);
}

/** Where a kept moment is mounted for a look or a copy: RAM, never the pool (an array stop must never wait for it) */
function rsPeekDir(string $tag): string
{
    $dir = ($GLOBALS['rs']['peek_root'] ?? RUN_DIR) . "/restore-peek-$tag";
    if (!preg_match(RS_PEEK_RE, basename($dir))) {
        throw new Problem('unknown_target', ['target' => $tag]);
    }
    return $dir;
}

/** A kept moment mounted read-only at $dir (tests: a folder of their own stands in) */
function rsPeekMount(string $snapshot, string $dir): bool
{
    if (isset($GLOBALS['rs']['peek_mount'])) {
        return ($GLOBALS['rs']['peek_mount'])($snapshot, $dir);
    }
    clearstatcache(true, $dir);
    if (is_link($dir) || file_exists($dir) && !is_dir($dir) || !is_dir($dir) && !@mkdir($dir, 0700, true)) {
        return false;
    }
    if (array_intersect([$dir, realpath($dir) ?: $dir], rspMounts()[$snapshot] ?? [])) {
        return true;
    }
    return run([partnerBin('mount') ?? 'mount', '-t', 'zfs', '-o', RSP_MOUNT_OPTIONS, $snapshot, $dir], 60)[0] === 0;
}

/** …and unmounted again, its folder gone */
function rsPeekUnmount(string $dir): bool
{
    if (isset($GLOBALS['rs']['peek_umount'])) {
        return ($GLOBALS['rs']['peek_umount'])($dir);
    }
    if (!preg_match(RS_PEEK_RE, basename($dir))) {
        return false;
    }
    // the kernel names it by its real path (/var/run is Unraid's link to /run)
    $names = array_unique([$dir, realpath($dir) ?: $dir]);
    $ok = true;
    $umount = partnerBin('umount') ?? 'umount';
    foreach (rspMounts() as $mounts) {
        // busy (something of the job still reading): lazily, as rspPeek() does (review 1.81.0, N2) — never left holding the pool
        if (array_intersect($names, $mounts) && run([$umount, $dir], 60)[0] !== 0 && run([$umount, '-l', $dir], 60)[0] !== 0) {
            $ok = false;
        }
    }
    if ($ok) {
        @rmdir($dir);
    }
    return $ok;
}

// ===================================================================== «Browse…»: one folder per request

/**
 * One folder of a moment for his file browser (a page's request in the agent's round, never the tick): local — a
 * unit's or share's moments, the chosen one (else the newest holding it), the folder's entries; kept — a partner's moment
 * kept here, mounted read-only in RAM for the look. Paged (`offset`), a search over the whole folder (`q`).
 */
function rsBrowse(array $r): array
{
    $rel = rsKopiaRel($r['rel'] ?? '');
    $q = optText($r, 'q');
    $offset = is_int($r['offset'] ?? null) ? max(0, $r['offset']) : 0;
    $wake = ($r['wake'] ?? false) === true;
    $settings = $GLOBALS['rs']['settings'] ?? backupReadSettings(BACKUP_DATA_DIR . '/settings.ini');
    // one named snapshot: no list of the pools' datasets and snapshots — what is mounted says the mount table
    $ctx = $GLOBALS['rs']['ctx'] ?? rsContext($settings, optText($r, 'zsnap') === '');
    if (optText($r, 'usb') !== '') {
        return rsfBrowse($r, $rel, $q, $offset, $wake);          // a state of any unit on a USB disk of plain files (restore-files.php)
    }
    if (optText($r, 'kept') !== '') {
        return rsBrowseKept($r, $rel, $q, $offset, $wake, $ctx);
    }
    $state = $GLOBALS['rs']['state'] ?? (readJson(deskFile('restore')) ?: rsScan());
    $from = rsBrowseFrom($r, $state, $ctx);
    $named = isset($from['named']);
    $mo = $named ? rsNamedMoment($from, $wake, $ctx, [$rel]) : rsBrowseMoments($from['root'], $from['snap'], $wake, $ctx, $from['owner']);
    $out = ['ok' => true, 'from' => 'local', 'root' => $from['root'], 'share' => $mo['share'], 'owner' => ['kind' => $from['owner']['kind'], 'name' => $from['owner']['name']],
            'rel' => $rel, 'q' => $q, 'moments' => array_map('rsBrowseMoment', $mo['moments']), 'snap' => $mo['moment']['id'] ?? null,
            'moment' => $mo['moment'] ? rsBrowseMoment($mo['moment']) : null, 'asleep' => $mo['asleep'], 'woken' => $mo['woken'], 'failed' => $mo['failed'],
            // my copies at a partner holding it: the share's unit, or the app's or VM's own (pulled first, then a moment here)
            'at_partner' => $named ? [] : rspChips((array) ($state['partners'] ?? []), [$mo['share']], $from['owner']['kind'] === 'vm' ? $from['owner']['name'] : null,
                $from['owner']['kind'] === 'app' ? $from['owner']['name'] : null), 'pulled' => $named ? 0 : count(rspRestored($from['root'])),
            'live' => $rel === '' ? $from['root'] : "{$from['root']}/$rel", 'here' => false, 'link' => false, 'own_dataset' => null, 'usb_no' => null,
            'entries' => [], 'total' => 0, 'offset' => 0, 'more' => 0, 'cut' => false, 'left' => []];
    if (!$mo['moment']) {
        return $out;
    }
    try {
        // a state on a USB disk of plain files: the disk opened for this look (not plugged in, asleep: said in the list's place)
        if (isset($mo['moment']['usb']) && ($no = rsfMomentOpen($mo['moment'], $wake, $usbNotes)) !== null) {
            $out['usb_no'] = $no;
            return $out;
        }
        $out['usb_notes'] = $usbNotes ?? [];
        // looked into and listed in one go: a USB disk that falls silent is given up once (rsfRead()), anything else is read right here
        $read = function () use ($mo, $from, $rel, &$ctx, $q, $offset): array {
            [$dirs, $link] = rsBrowseSources($mo['moment'], $from['root'], $rel, $ctx);
            return [$dirs, $link, $dirs ? rsBrowseList($dirs, $q, $offset) : []];
        };
        [$dirs, $link, $list] = isset($mo['moment']['usb']) ? rsfRead((string) $mo['moment']['parts']['kopia']['path'], $read) : $read();
        $out['link'] = $link;
        $out['here'] = (bool) $dirs;
        $times = array_column($dirs, 'time');
        if ($times && max($times) !== $out['moment']['time']) {       // a dataset inside: its own snapshot's time
            $out['moment']['time'] = max($times);
            foreach ($out['moments'] as $i => $m) {
                $m['id'] === $out['snap'] && $out['moments'][$i]['time'] = max($times);
            }
        }
        return array_merge($out, $list);
    } catch (Problem $p) {
        if ($p->key === 'restore_files_silent') {
            $out['usb_no'] = ['key' => $p->key, 'params' => $p->params];
            return $out;
        }
        if ($p->key !== 'restore_browse_own_dataset') {
            throw $p;
        }
        $out['own_dataset'] = $p->params['share'];          // said in the list's place: the way back up stays
        return $out;
    } finally {
        rsSnapReadRelease('browse');        // the snapshot mounts of this one folder's look
        rsSnapReadRelease();
        rsfReleaseAll();                    // a USB disk opened for it (the agent keeps it a moment: the next folder costs no mount)
    }
}

/** «Browse…» in a partner's moment kept here: mounted read-only in RAM, one folder listed, unmounted again */
function rsBrowseKept(array $r, string $rel, string $q, int $offset, bool $wake, array &$ctx): array
{
    $id = textField($r, 'kept');
    $unit = textField($r, 'unit');
    $snap = textField($r, 'ksnap');
    [$k, $u, $s] = rsKeptMoment($id, $unit, $snap);
    $woken = [];
    if ($s === null && $wake) {
        $woken = rsWake([$k['pool']], $ctx)['woken'];
        [$k, $u, $s] = rsKeptMoment($id, $unit, $snap);
    }
    $out = ['ok' => true, 'from' => 'kept', 'kept' => $id, 'partner' => $k['name'], 'unit' => $unit, 'ksnap' => $snap, 'rel' => $rel, 'q' => $q,
            'time' => $s['creation'] ?? null, 'asleep' => $s === null ? [$k['pool']] : [], 'woken' => $woken, 'here' => false, 'link' => false,
            'entries' => [], 'total' => 0, 'offset' => 0, 'more' => 0, 'cut' => false, 'left' => []];
    if ($s === null) {
        return $out;
    }
    $dir = rsPeekDir('b' . bin2hex(random_bytes(4)));
    if (!rsPeekMount($s['id'], $dir)) {
        @rmdir($dir);
        throw new Problem('restore_peek_failed', ['snapshot' => $s['id']]);
    }
    try {
        $path = $rel === '' ? $dir : "$dir/$rel";
        $out['link'] = rsLinkBelow($dir, $path);
        $out['here'] = !$out['link'] && is_dir($path);
        if ($out['here']) {
            $out = array_merge($out, rsBrowseList([['base' => $k['pool'], 'path' => $path]], $q, $offset));
        }
    } finally {
        rsPeekUnmount($dir);
    }
    return $out;
}

// ===================================================================== «Restore…» of what was picked

/** Where a pick goes in the restore folder: /mnt/user/<office's share>/restore/files/<label>-<time> */
function rsPickFolder(string $label, string $stamp, array $ctx): string
{
    $name = trim((string) preg_replace('/[^A-Za-z0-9_.-]+/', '_', $label), '_.') ?: 'restore';
    return rtrim((string) ($ctx['user'] ?? '/mnt/user'), '/') . '/' . BACKUP_OFFICE_SHARE . '/' . RS_PICK_DIR . '/' . mb_strcut($name, 0, 80) . "-$stamp";
}

/**
 * The restore folder's share: there (the office never makes it — only on the user's click elsewhere), its parts awake
 * (or woken), no link on the way to $folder inside it (review 1.81.0, M1: whoever writes the office's share could make
 * `restore` or `restore/files` a link and have root fill a folder elsewhere; the one link allowed is an exclusive
 * share's own, rsLinkOnWay()) — blockers into $plan; the room there
 */
function rsPickFolderCheck(array &$plan, array &$ctx, bool $wake, string $folder = ''): ?int
{
    $share = BACKUP_OFFICE_SHARE;
    $now = rsShareNow($share, $ctx);
    if ($now['state'] === 'missing') {
        $plan['blockers'][] = ['key' => 'restore_pick_no_folder', 'params' => ['share' => $share]];
        return null;
    }
    $user = rtrim((string) ($ctx['user'] ?? '/mnt/user'), '/');
    $link = $folder !== '' ? rsLinkOnWay($folder, "$user/$share") : null;
    if ($link !== null) {
        $plan['blockers'][] = ['key' => 'restore_path_link', 'params' => ['path' => '/mnt/user' . substr($folder, strlen($user)), 'link' => '/mnt/user' . substr($link, strlen($user))]];
    }
    $sleeping = array_values(array_filter(array_map('strval', rsShareBases($share, $ctx)), fn ($b) => baseAsleep($b, $ctx['asleep'] ?? [])));
    if ($sleeping && $wake) {
        $woke = rsWake($sleeping, $ctx);
        $plan['options']['woken'] = array_values(array_unique(array_merge($plan['options']['woken'] ?? [], $woke['woken'])));
        $sleeping = $woke['failed'];
    }
    if ($sleeping) {
        $plan['options']['asleep'] = array_values(array_unique(array_merge($plan['options']['asleep'] ?? [], $sleeping)));
        $plan['blockers'][] = ['key' => $wake ? 'restore_wake_failed' : 'restore_asleep', 'params' => ['base' => implode(', ', $sleeping)]];
    }
    return rsShareSpace($share, $ctx)['free'];
}

/**
 * Bytes of what was picked in a kept moment (mounted for the plan): files by their size, folders walked — at most
 * 200 000 entries, else null (not known: no room check, said)
 */
function rsPickWalk(array $paths): ?int
{
    $sum = 0;
    $seen = 0;
    foreach ($paths as $p) {
        $st = @lstat($p);
        if (!$st) {
            continue;
        }
        if (($st['mode'] & 0170000) !== 0040000) {
            $sum += (int) $st['size'];
            continue;
        }
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($p, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
        try {
            foreach ($it as $f) {
                if (++$seen > 200000) {
                    return null;
                }
                if (!$f->isLink() && $f->isFile()) {
                    $sum += $f->getSize();
                }
            }
        } catch (Throwable) {
            return null;
        }
    }
    return $sum;
}

/** What a pick is called in his journal: the start's name, the items (three at most, then how many more) */
function rsPickWhat(string $label, array $items): string
{
    $shown = array_slice($items, 0, 3);
    return $label . ': ' . implode(', ', $shown) . (count($items) > 3 ? ' (+' . (count($items) - 3) . ')' : '');
}

/**
 * The plan of a pick (kind «pick» asked, a «files» restore made): what was ticked in a moment of a unit or share — next to
 * what is there («copy», <name>.restored-<time>), swapped in («swap»: copied beside first, then what binds it stops, what
 * is there goes aside as <name>.aside-<time> and the copy takes its place; nothing there: put in place) or into the
 * restore folder («folder», the paths below the start kept); a partner's kept moment only into the restore folder.
 */
function rsPlanPick(array $r, string $stamp): array
{
    $items = rsPickItems($r['items'] ?? null);
    $mode = in_array($r['mode'] ?? '', ['copy', 'swap', 'folder'], true) ? (string) $r['mode'] : '';
    $wake = ($r['wake'] ?? false) === true;
    $settings = $GLOBALS['rs']['settings'] ?? backupReadSettings(BACKUP_DATA_DIR . '/settings.ini');
    $ctx = $GLOBALS['rs']['ctx'] ?? rsContext($settings);
    if (optText($r, 'usb') !== '') {
        return rsfPlanPick($r, $items, $wake, $stamp, $ctx);
    }
    if (optText($r, 'kept') !== '') {
        return rsPlanPickKept($r, $items, $wake, $stamp, $ctx);
    }
    $state = $GLOBALS['rs']['state'] ?? rsScan();
    $ctx['kopia_restore'] = $state['kopia']['restore']['source'] ?? null;      // never a target (rsGuardPaths())
    $from = rsBrowseFrom($r, $state, $ctx);
    return rsPlanPickFor($from['root'], $from['owner'], $from['snap'], $items, $mode, $wake, $stamp, $ctx, isset($from['named']) ? $from : null);
}

/** rsPlanPick() for a local moment (tests call it with their own server); $named: the start of one named snapshot (rsNamedFrom()) */
function rsPlanPickFor(string $root, array $owner, string $snap, array $items, string $mode, bool $wake, string $stamp, array &$ctx, ?array $named = null): array
{
    $user = rtrim((string) ($ctx['user'] ?? '/mnt/user'), '/');
    $label = substr($root, strlen('/mnt/user/'));
    $plan = rsPlanBase('files', rsPickWhat($label, $items), ['path' => $root, 'snap' => $snap, 'mode' => $mode, 'wake' => $wake,
                                                              'owner' => $owner['kind'], 'id' => $owner['id'], 'items' => $items, 'pick' => true]);
    $plan['pick'] = true;
    $mo = $named ? rsNamedMoment($named, $wake, $ctx, $items) : rsBrowseMoments($root, $snap, $wake, $ctx, $owner);
    $share = $mo['share'];
    // a named snapshot is read on its own place alone — but what goes into the share may touch every part of it: those asleep
    // are said (and woken on the tick) unless it only goes into the restore folder
    $dark = $mo['asleep'];
    if ($named && !$dark) {
        $dark = array_values(array_filter(array_map('strval', rsShareBases($share, $ctx)), fn ($b) => baseAsleep($b, $ctx['asleep'] ?? [])));
        if ($dark && $wake && $mode !== 'folder') {
            $woke = rsWake($dark, $ctx);
            $mo['woken'] = array_merge($mo['woken'], $woke['woken']);
            $z = array_values(array_filter($woke['woken'], fn ($b) => ($ctx['fs'][$b] ?? '') === 'zfs'));
            if ($z) {
                rsContextZfs($ctx, $z);
            }
            $dark = $woke['failed'];
        }
    }
    $now = rsShareNow($share, $ctx);
    $plan['share_now'] = $now;
    $plan['options'] = ['way' => ['copy', 'swap', 'folder'], 'asleep' => $mode === 'folder' ? $mo['asleep'] : $dark, 'woken' => $mo['woken'], 'nothing_live' => false,
                        'share' => $share, 'items' => [], 'folder' => null];
    $moment = $mo['moment'];
    if (!$moment) {
        $plan['blockers'][] = $mo['asleep'] ? ['key' => $wake ? 'restore_wake_failed' : 'restore_asleep', 'params' => ['base' => implode(', ', $mo['asleep'])]]
            : ['key' => 'restore_no_snapshot', 'params' => []];
        return $plan;
    }
    $plan['target']['snap'] = $moment['id'];
    $named && $plan['target']['zsnap'] = $moment['named']['snapshot'];
    if (isset($moment['usb'])) {            // a state on a USB disk of plain files: opened now, its folder and record read again
        $no = rsfMomentOpen($moment, $wake, $usbNotes);
        if ($no !== null) {
            $plan['blockers'][] = $no;
            $plan['options']['asleep'] = $no['key'] === 'restore_files_asleep' ? [(string) $moment['usb']['name']] : $plan['options']['asleep'];    // «wake» offered
            return $plan;
        }
        array_push($plan['notes'], ...$usbNotes);
    }
    $plan['moment'] = ['id' => $moment['id'], 'name' => $moment['name'], 'time' => $moment['time'], 'ours' => $moment['ours'], 'kopia' => $moment['kopia'],
                       'aside' => $moment['aside'] ?? null, 'partner' => $moment['partner'] ?? null, 'usb' => $moment['usb'] ?? null, 'parts' => []];
    $folder = rsPickFolder($label, $stamp, $ctx);

    // per item: where it lies in the moment (never through a link), whether something is there now
    $infos = [];
    $sleeping = $mo['asleep'];      // where it is read
    $look = function (string $rel) use ($moment, $root, &$ctx): array {
        [$src, $link] = rsBrowseSources($moment, $root, $rel, $ctx, true, 'plan');
        return [$src, $link, $src && (is_link($src[0]['path']) || !is_dir($src[0]['path']))];
    };
    // on a USB disk all items looked at (and measured) in one go: one that falls silent is given up once (rsfRead())
    $usb = !isset($moment['usb']) ? null : rsfRead((string) $moment['parts']['kopia']['path'], function () use ($items, $look): array {
        $at = array_map($look, $items);
        foreach ($at as $x) {
            $x[0] && rsfSizeOf((string) $x[0][0]['path']);
        }
        return array_combine($items, $at);
    });
    foreach ($items as $rel) {
        $own = null;
        $file = false;
        try {
            [$src, $link, $file] = $usb[$rel] ?? $look($rel);
        } catch (Problem $p) {
            if ($p->key !== 'restore_browse_own_dataset') {
                throw $p;
            }
            [$src, $link, $own] = [[], false, $p];
        }
        $T = $user . substr("$root/$rel", strlen('/mnt/user'));
        clearstatcache(true, $T);
        $there = !$dark && (file_exists($T) || is_link($T));
        $infos[$rel] = ['src' => $src, 'link' => $link, 'T' => $T, 'there' => $there, 'file' => $file,
                        'content' => $there && (!is_dir($T) || is_link($T) || rsDirHasEntries($T))];
        $plan['options']['items'][] = ['rel' => $rel, 'kind' => $file ? 'file' : 'dir', 'there' => $dark ? null : $infos[$rel]['content'], 'found' => (bool) $src];
        if ($own) {
            $b = ['key' => $own->key, 'params' => $own->params];         // said once, however many are from there
            in_array($b, $plan['blockers'], true) || $plan['blockers'][] = $b;
        } elseif ($link) {
            $plan['blockers'][] = ['key' => 'restore_browse_link', 'params' => ['path' => $rel]];
        } elseif (!$src) {
            $plan['blockers'][] = $sleeping ? ['key' => $wake ? 'restore_wake_failed' : 'restore_asleep', 'params' => ['base' => implode(', ', $sleeping)]]
                : ['key' => 'restore_not_in_snapshot', 'params' => ['path' => "$root/$rel"]];
        }
    }
    // a dataset inside: its own snapshot's time — the moment's when all is from there, else said at its line
    $times = array_map(fn ($i) => max([0, ...array_column($i['src'], 'time')]) ?: $moment['time'], array_values($infos));
    if (count(array_unique($times)) === 1) {
        $plan['moment']['time'] = $times[0];
    } else {
        foreach ($times as $i => $at) {
            $at !== $moment['time'] && $plan['options']['items'][$i]['time'] = $at;
        }
    }
    $nothingLive = !array_filter($infos, fn ($i) => $i['content']);
    $plan['options']['nothing_live'] = $nothingLive;
    if ($mode === '') {
        $mode = $nothingLive && !$dark ? 'swap' : 'copy';
    }
    $plan['target']['mode'] = $mode;
    $plan['method'] = $mode;
    if ($plan['blockers']) {
        return $plan;
    }

    // where it goes and the room there: the share (Unraid places it; never a sleeping part unasked), or the restore folder
    $free = null;
    if ($mode === 'folder') {
        $free = rsPickFolderCheck($plan, $ctx, $wake, $folder);
        $plan['options']['folder'] = $folder;
    } else {
        if ($now['state'] === 'missing') {
            $plan['blockers'][] = ['key' => 'restore_share_missing', 'params' => ['share' => $share]];
            return $plan;
        }
        if ($dark) {
            $plan['blockers'][] = ['key' => $wake ? 'restore_wake_failed' : 'restore_asleep', 'params' => ['base' => implode(', ', $dark)]];
        }
        // never through a link on the way into the share (looked at again by every step that writes: `within`), never at, in
        // or above the office's own folders (code review of 1.72.0, H2 and H4)
        $guard = rsGuardPaths($ctx['kopia_restore'] ?? null);
        foreach ($dark ? [] : $items as $rel) {
            $T = $infos[$rel]['T'];
            $link = rsLinkOnWay($T, "$user/$share");
            if ($link !== null) {
                $plan['blockers'][] = ['key' => 'restore_path_link', 'params' => ['path' => "$root/$rel", 'link' => '/mnt/user' . substr($link, strlen($user))]];
            }
            $office = null;
            foreach (array_merge([$T], array_map(fn ($p) => (string) $p['live'], rsLocate("$root/$rel", $ctx, false))) as $at) {     // the places only: no snapshot touched (S2)
                $office ??= rsGuardHit($at, $guard);
            }
            if ($office !== null) {
                $plan['blockers'][] = ['key' => 'restore_office_data', 'params' => ['path' => "$root/$rel", 'office' => $office]];
            }
        }
        $space = rsShareSpace($share, $ctx);
        if (($odd = rsZfsName($share, $space, $ctx)) !== null) {
            $plan['blockers'][] = $odd;
        }
        $free = $space['free'];
        $plan['notes'][] = ['key' => $space['secondary'] !== null ? 'note.files_place2' : 'note.files_place',
                            'params' => ['path' => "/mnt/user/$share", 'primary' => $space['primary'], 'secondary' => (string) $space['secondary']]];
    }

    // the copies (the union of a folder's parts; a file or a link from the first part holding it)
    $steps = $paths = $restored = $asides = $targets = $userPaths = $openPaths = $places = [];
    foreach ($items as $rel) {
        $it = $infos[$rel];
        $to = $mode === 'folder' ? "$folder/$rel" : rsBeside($it['T'], "restored-$stamp");
        if (!rsCleanPath($to)) {
            throw new Problem('unknown_target', ['target' => $to]);
        }
        clearstatcache(true, $to);
        if (($mode === 'folder' || !$dark) && (file_exists($to) || is_link($to))) {
            $plan['blockers'][] = ['key' => 'restore_exists', 'params' => ['path' => $to]];
        }
        $from = $it['file'] ? [$it['src'][0]] : $it['src'];
        $src = array_column($from, 'path');
        // `within` = the share written into: the restore folder lies in the office's share (review 1.81.0, M1); `tops` =
        // per source the moment's top, looked at again for a link on the way right before the copy (S1)
        $steps[] = ['do' => 'copy', 'from' => implode(' + ', $src), 'sources' => $src, 'to' => $to, 'dataset' => null, 'tops' => array_map(fn ($x) => $x['top'] ?? null, $from),
                    'like' => $src[0] === ($from[0]['top'] ?? null) ? '' : dirname($src[0]), 'like_depth' => count(explode('/', $rel)) - 1] + ($it['file'] ? ['file' => true] : [])
                    + ['within' => $mode === 'folder' ? $user . '/' . BACKUP_OFFICE_SHARE : "$user/$share"]
                    + (array_column($from, 'guid') ? ['guids' => array_column($from, 'guid', 'snap')] : []);
        array_push($paths, ...$src);
        $restored[] = $to;
        $targets[] = $it['T'];
    }
    if (isset($moment['usb'])) {
        $below = $away = [];
        foreach ($items as $rel) {
            $below[] = $at = substr("$root/$rel", strlen('/mnt/user/'));
            if ($mode === 'swap' && $infos[$rel]['there']) {
                $away[$at] = rsBeside($infos[$rel]['T'], "aside-$stamp");
            }
        }
        rsfUnitsNote($plan, $moment['usb'], $below, $user, $away);
    }
    $sizes = rsSizes();
    $plan['sizes'] = rsSizesNeed(array_values(array_unique($paths)), $sizes, [], false) + ['free' => $free, 'what' => 'files'];
    foreach ($plan['sizes']['paths'] as $p) {
        if (rsSizeOf($sizes, $p) === null) {
            rsDuQueue($p);
        }
    }
    if (!$plan['sizes']['measuring'] && $free !== null && (int) $plan['sizes']['need'] > $free * 0.95) {
        $plan['blockers'][] = ['key' => 'restore_no_space', 'params' => ['need' => (int) $plan['sizes']['need'], 'free' => $free]];
    }
    if ($mode === 'folder') {
        $plan['steps'] = $steps;
        $plan['notes'][] = ['key' => 'note.pick_folder', 'params' => ['path' => $folder]];
        $plan['after'][] = ['key' => 'after.pick_folder', 'params' => ['path' => $folder]];
        return $plan;
    }
    if ($mode === 'copy') {
        $plan['steps'] = $steps;
        $plan['notes'][] = ['key' => 'note.pick_copy', 'params' => []];
        $plan['after'][] = ['key' => 'after.files_copy', 'params' => ['path' => implode(', ', $restored)]];
        return $plan;
    }

    // swap: what is there goes aside (a dataset of its own, or one holding one, stays — step 4 does those); the places
    // only, no snapshot touched (S2)
    foreach ($items as $rel) {
        $it = $infos[$rel];
        foreach (rsLocate("$root/$rel", $ctx, false) as $p) {
            if ($p['own_dataset']) {
                $plan['blockers'][] = ['key' => 'restore_kopia_swap_dataset', 'params' => ['dataset' => (string) $p['dataset'], 'share' => $share]];
            } elseif ($p['inner']) {
                $plan['blockers'][] = ['key' => 'restore_swap_inner', 'params' => ['list' => implode(', ', $p['inner'])]];
            }
            $places[] = (string) $p['live'];
            if ($p['exists']) {
                $openPaths[] = (string) $p['live'];
            }
        }
        $userPaths[] = "$root/$rel";
        if ($it['there']) {
            $openPaths[] = $it['T'];
        }
    }
    $paths = array_values(array_unique(array_merge($targets, $places)));
    $vms = rsVmsUsing($paths);
    foreach ($vms as $v) {
        if ($v['state'] !== 'shut off') {
            $plan['blockers'][] = ['key' => 'restore_vm_uses', 'params' => ['name' => $v['name'], 'state' => $v['state'], 'path' => $v['path']]];
        }
    }
    $openPaths = array_values(array_unique($openPaths));
    $holders = $openPaths ? rsOpenHolders($openPaths) : [];
    if ($holders) {
        $plan['blockers'][] = ['key' => 'restore_in_use', 'params' => ['names' => implode(', ', $holders), 'path' => implode(', ', $targets)]];
    }
    foreach (rsLoopHolders($paths) as $h) {
        $plan['blockers'][] = rsLoopBlocker($h);          // docker.img, libvirt.img, an attached image (review 1.72.0, M3)
    }
    [$users, $parents] = rsUsers(array_values(array_unique(array_merge($userPaths, $places))), []);
    if ($vms) {
        $steps[] = ['do' => 'vms_off', 'paths' => $paths, 'names' => array_column($vms, 'name')];
    }
    if ($openPaths) {
        $steps[] = ['do' => 'not_open', 'paths' => $openPaths];
    }
    if ($users) {
        $steps[] = ['do' => 'stop', 'containers' => $users];
    }
    foreach ($items as $i => $rel) {
        $it = $infos[$rel];
        if ($it['there']) {
            $asideP = rsBeside($it['T'], "aside-$stamp");
            $steps[] = ['do' => 'aside', 'path' => $it['T'], 'to' => $asideP, 'within' => "$user/$share"];
            $plan['aside'][] = ['what' => $it['content'] ? ($it['file'] ? 'file' : 'folder') : 'empty', 'from' => $it['T'], 'to' => $asideP];
            $asides[] = $asideP;
        }
        $steps[] = ['do' => 'move', 'from' => $restored[$i], 'to' => $it['T'], 'within' => "$user/$share"];
    }
    if ($users) {
        $steps[] = ['do' => 'start', 'containers' => $users, 'only_stopped' => true];
        $plan['putback_pre'] = [['do' => 'stop', 'containers' => $users]];
        $plan['putback_post'] = [['do' => 'start', 'containers' => $users, 'only_stopped' => true]];
    }
    if ($parents) {
        $plan['notes'][] = ['key' => 'note.files_parents', 'params' => ['names' => implode(', ', $parents)]];
    }
    $plan['notes'][] = ['key' => $nothingLive ? 'note.files_place_in' : 'note.files_swap', 'params' => ['aside' => '']];
    $plan['stops'] = $users;
    $plan['downtime'] = $users ? 20 : 0;
    $plan['after'][] = $asides ? ['key' => 'after.files_swap', 'params' => ['aside' => implode(', ', $asides)]] : ['key' => 'after.files_place', 'params' => ['path' => implode(', ', $targets)]];
    if ($owner['kind'] === 'vm') {
        $plan['target']['vm'] = $owner['name'];
    }
    $plan['steps'] = $steps;
    return $plan;
}

/**
 * A pick out of a partner's moment kept here: only into the restore folder (his copy stays exactly as it is, nothing of
 * it replaces anything here). The job mounts the moment read-only in RAM, copies, and unmounts it again — also when a
 * copy fails or the array stops (rsJob's end: rsPeekRelease()).
 */
function rsPlanPickKept(array $r, array $items, bool $wake, string $stamp, array &$ctx): array
{
    $id = textField($r, 'kept');
    $unit = textField($r, 'unit');
    $snap = textField($r, 'ksnap');
    [$k, $u, $s] = rsKeptMoment($id, $unit, $snap);
    $woken = [];
    if ($s === null && $wake) {
        $woken = rsWake([$k['pool']], $ctx)['woken'];
        [$k, $u, $s] = rsKeptMoment($id, $unit, $snap);
    }
    $label = $k['name'] . '-' . rspUnitName($unit);
    $plan = rsPlanBase('files', rsPickWhat($k['name'] . ' ' . rspUnitName($unit), $items),
        ['kept' => $id, 'unit' => $unit, 'ksnap' => $snap, 'mode' => 'folder', 'wake' => $wake, 'owner' => 'kept', 'id' => $id, 'items' => $items, 'pick' => true]);
    $plan['pick'] = true;
    $plan['method'] = 'folder';
    $plan['options'] = ['way' => ['folder'], 'asleep' => $s === null ? [$k['pool']] : [], 'woken' => $woken, 'nothing_live' => false, 'items' => [], 'folder' => null,
                        'partner' => $k['name']];
    if ($s === null) {
        $plan['blockers'][] = ['key' => $wake ? 'restore_wake_failed' : 'restore_asleep', 'params' => ['base' => $k['pool']]];
        return $plan;
    }
    $plan['moment'] = ['id' => $s['id'], 'name' => $snap, 'time' => (int) $s['creation'], 'ours' => true, 'kopia' => false, 'aside' => null,
                       'partner' => null, 'kept' => $k['name'], 'parts' => []];
    $folder = rsPickFolder($label, $stamp, $ctx);
    $plan['options']['folder'] = $folder;
    $free = rsPickFolderCheck($plan, $ctx, $wake, $folder);
    $within = rtrim((string) ($ctx['user'] ?? '/mnt/user'), '/') . '/' . BACKUP_OFFICE_SHARE;
    // looked at once now (mounted for a moment); the job mounts it again at the same place
    $dir = rsPeekDir("j$stamp");
    $look = rsPeekDir('p' . bin2hex(random_bytes(4)));
    if (!rsPeekMount($s['id'], $look)) {
        @rmdir($look);
        throw new Problem('restore_peek_failed', ['snapshot' => $s['id']]);
    }
    $steps = [['do' => 'peek_mount', 'snapshot' => $s['id'], 'path' => $dir]];
    $need = 0;
    try {
        $there = [];
        foreach ($items as $rel) {
            $p = "$look/$rel";
            $depth = count(explode('/', $rel));
            if (rsLinkBelow($look, dirname($p))) {
                $plan['blockers'][] = ['key' => 'restore_browse_link', 'params' => ['path' => $rel]];
                continue;
            }
            clearstatcache(true, $p);
            if (!file_exists($p) && !is_link($p)) {
                $plan['blockers'][] = ['key' => 'restore_not_in_snapshot', 'params' => ['path' => $rel]];
                continue;
            }
            $file = is_link($p) || !is_dir($p);
            $there[] = $p;
            $plan['options']['items'][] = ['rel' => $rel, 'kind' => $file ? 'file' : 'dir', 'there' => false, 'found' => true];
            $to = "$folder/$rel";
            if (!rsCleanPath($to)) {
                throw new Problem('unknown_target', ['target' => $to]);
            }
            clearstatcache(true, $to);
            if (file_exists($to) || is_link($to)) {
                $plan['blockers'][] = ['key' => 'restore_exists', 'params' => ['path' => $to]];
            }
            $steps[] = ['do' => 'copy', 'from' => "$dir/$rel", 'sources' => ["$dir/$rel"], 'to' => $to, 'dataset' => null, 'tops' => [$dir],
                        'like' => dirname("$dir/$rel"), 'like_depth' => $depth - 1, 'within' => $within, 'foreign' => true] + ($file ? ['file' => true] : []);
        }
        $need = rsPickWalk($there);
    } finally {
        rsPeekUnmount($look);
    }
    $steps[] = ['do' => 'peek_umount', 'path' => $dir];
    $plan['sizes'] = ['need' => $need, 'free' => $free, 'measuring' => false, 'what' => 'files'];
    if ($need === null) {
        $plan['notes'][] = ['key' => 'note.pick_size_unknown', 'params' => []];
    } elseif ($free !== null && $need > $free * 0.95) {
        $plan['blockers'][] = ['key' => 'restore_no_space', 'params' => ['need' => $need, 'free' => $free]];
    }
    $plan['notes'][] = ['key' => 'note.pick_kept', 'params' => ['name' => $k['name'], 'path' => $folder]];
    $plan['after'][] = ['key' => 'after.pick_folder', 'params' => ['path' => $folder]];
    $plan['steps'] = $steps;
    return $plan;
}

// ===================================================================== the job's steps

/** A kept moment mounted read-only in RAM for the copies that follow — noted, so the job's end unmounts it in any case */
function rsDoPeekMount(array &$j, array $s): array
{
    $snap = (string) ($s['snapshot'] ?? '');
    $dir = (string) ($s['path'] ?? '');
    if (!preg_match('#^[A-Za-z0-9_.:/-]+@[A-Za-z0-9_.:-]+$#D', $snap) || !str_contains($snap, '/' . PARTNER_PARENT . '/') && !isset($GLOBALS['rs']['peek_mount'])
        || !preg_match(RS_PEEK_RE, basename($dir))) {
        return rsFail('mount_failed', ['path' => $dir]);
    }
    $j['peek'] = $dir;
    rsJournalWrite($j);
    return rsPeekMount($snap, $dir) ? ['state' => 'ok'] : rsFail('mount_failed', ['path' => $dir]);
}

function rsDoPeekUmount(array &$j, array $s): array
{
    $dir = (string) ($s['path'] ?? '');
    if (!rsPeekUnmount($dir)) {
        return ['state' => 'warning', 'note' => 'peek_busy'];
    }
    unset($j['peek']);
    return ['state' => 'ok'];
}

/** At a job's end (done, failed, stopped): a kept moment it mounted is unmounted — RAM never holds the pool at an array stop */
function rsPeekRelease(array &$j): void
{
    if (is_string($j['peek'] ?? null) && preg_match(RS_PEEK_RE, basename($j['peek']))) {
        if (rsPeekUnmount($j['peek'])) {
            unset($j['peek']);
        }
    }
}
