<?php
declare(strict_types=1);

/*
 * Mr. Restori: a folder that lay empty in a state although it held data then (2.0.1, F18) — functions only, loaded by
 * restore.php. An app's or VM's folder can be a ZFS dataset of its own. Destroyed with its snapshots (or gone with them from a
 * new server), only the snapshots of the dataset around it are left, and there it is nothing but the empty mountpoint: brought
 * back from there it is an empty folder, and it said «done». Such a state is no source: not counted, not offered, never
 * preselected, and in a whole share the folder is named as not being in it.
 *
 * An empty folder alone proves nothing - it may have been empty. It is a gap (rsGapWhy()) only by a fact:
 *   vm       its package says a disk of the VM lies in it, and no disk is there
 *   dataset  the pool's own history (`zpool history -i`: created, renamed, destroyed, each with its transaction group) says a
 *            dataset stood there when the snapshot was taken - or the datasets the last backup run listed say so
 *            (<backup place>/server/zfs-list.txt), for a snapshot no newer than that list
 * An empty folder without such a fact stays restorable; another state that holds something is chosen before it, and he says
 * that it is empty.
 */

const RS_HISTORY_WAIT = 20.0;       // s: a pool's history is read no longer (then nothing is claimed)

/** A folder with nothing at all in it (no link, readable) */
function rsEmptyPlace(string $real): bool
{
    clearstatcache(true, $real);
    if (is_link($real) || !is_dir($real) || ($h = @opendir($real)) === false) {
        return false;
    }
    while (($n = readdir($h)) !== false) {
        if ($n !== '.' && $n !== '..') {
            closedir($h);
            return false;
        }
    }
    closedir($h);
    return true;
}

/**
 * What a pool's history (`zpool history -i`) says of its datasets: when which dataset stood in which place, by transaction
 * group. A place is its parent dataset and its name in it: a parent renamed (put aside, swapped in) keeps its own, and a new
 * dataset of the same name starts with none. The history's oldest lines may be gone (it is a ring): what is destroyed or
 * renamed without ever being made was there from the beginning.
 *
 * @param iterable<string> $lines
 * @return array{names: array<string, string>, was: array<string, list<array{0: int, 1: ?int}>>}  names: a dataset's mark by its
 *         name now; was: «<parent's mark>/<name>» => from, to (null: still there)
 */
function rsHistoryRead(iterable $lines): array
{
    $mark = $since = $was = $dead = [];
    // the dataset standing at a name; one the history doesn't know from its making: there from the beginning
    $at = function (string $name) use (&$mark, &$since): string {
        if (!isset($mark[$name])) {
            $mark[$name] = "?$name";
            $since[$name] = 0;
        }
        return $mark[$name];
    };
    $place = fn (string $name): ?string => ($cut = strrpos($name, '/')) === false ? null : $at(substr($name, 0, $cut)) . substr($name, $cut);
    $leave = function (string $name, int $txg) use (&$was, &$since, $place): void {
        if (($p = $place($name)) !== null) {
            $was[$p][] = [$since[$name] ?? 0, $txg];
        }
    };
    foreach ($lines as $l) {
        if (!preg_match('/^\S+ \[txg:(\d+)\] (create|receive|clone|destroy|rename) (?!swap )([^@#%()]+) \((\d+)\)(?: -> ([^@#%()]+?))?\s*(?:\(.*|origin=.*)?$/D', $l, $m)) {
            continue;
        }
        [$txg, $do, $name, $to] = [(int) $m[1], $m[2], $m[3], $m[5] ?? ''];
        if (preg_match('#/[0-9a-f]{64}(-init)?$#D', $name)) {
            continue;                           // a layer of Docker's own (its zfs driver): thousands, never a folder of a share
        }
        if ($do === 'destroy') {
            if (isset($dead[$name]) && !isset($mark[$name])) {
                continue;                       // said twice (a long destroy goes on after a restart)
            }
            $at($name);
            $leave($name, $txg);
            unset($mark[$name], $since[$name]);
            $dead[$name] = true;
        } elseif ($do === 'rename') {
            if ($to === '') {
                continue;
            }
            $at($name);
            $leave($name, $txg);
            foreach (array_keys($mark) as $k) {
                $k = (string) $k;
                if ($k === $name || str_starts_with($k, "$name/")) {        // what lies inside moves along, its place in it stays
                    $new = $to . substr($k, strlen($name));
                    $mark[$new] = $mark[$k];
                    $since[$new] = $k === $name ? $txg : $since[$k];
                    unset($mark[$k], $since[$k]);
                }
            }
            unset($dead[$to]);
        } else {
            $mark[$name] = "$m[4]@$txg";
            $since[$name] = $txg;
            unset($dead[$name]);
        }
    }
    foreach (array_keys($mark) as $name) {
        if (($p = $place((string) $name)) !== null) {
            $was[$p][] = [$since[$name] ?? 0, null];
        }
    }
    return ['names' => $mark, 'was' => $was];
}

/** The lines of a pool's history, read as they come and not longer than RS_HISTORY_WAIT; false at the end: not all of it */
function rsHistoryLines(string $pool): Generator
{
    $p = @proc_open([$GLOBALS['rs']['zpool_bin'] ?? 'zpool', 'history', '-i', $pool], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, '/');
    if (!is_resource($p)) {
        return false;
    }
    stream_set_blocking($pipes[1], false);
    $end = hrtime(true) + (int) (RS_HISTORY_WAIT * 1e9);
    $rest = '';
    $all = false;
    while (hrtime(true) < $end) {
        $r = [$pipes[1]];
        $w = $e = null;
        $got = @stream_select($r, $w, $e, 1);
        if ($got === false) {
            break;
        }
        $chunk = $got > 0 ? (string) fread($pipes[1], 1 << 20) : '';
        if ($chunk === '') {
            if (feof($pipes[1])) {
                $all = true;
                break;
            }
            continue;
        }
        $lines = explode("\n", $rest . $chunk);
        $rest = array_pop($lines);
        foreach ($lines as $l) {
            if (strlen($l) < 2000 && str_contains($l, '] ')) {
                yield $l;
            }
        }
    }
    fclose($pipes[1]);
    if (!$all) {
        @proc_terminate($p);
    }
    $code = proc_close($p);
    return $all && in_array($code, [0, -1], true);
}

/** A pool's history, read once per look (null: it can't be read, or not in time - then it proves nothing) */
function rsHistory(string $pool): ?array
{
    $kept = &$GLOBALS['rs']['history'][$pool];
    $now = hrtime(true) / 1e9;
    if (!is_array($kept) || $now - $kept['at'] > 60) {
        $lines = isset($GLOBALS['rs']['history_lines']) ? ($GLOBALS['rs']['history_lines'])($pool) : rsHistoryLines($pool);       // tests: their own
        $read = rsHistoryRead($lines);
        $kept = ['at' => $now, 'says' => $lines instanceof Generator && $lines->getReturn() === false ? null : $read];
    }
    return $kept['says'];
}

/** Did a dataset stand at the folder $name of the dataset $ds when its snapshot $snap was taken? Null: nobody can say */
function rsWasDataset(string $ds, string $snap, string $name): ?bool
{
    $txg = isset($GLOBALS['rs']['snap_txg']) ? ($GLOBALS['rs']['snap_txg'])("$ds@$snap") : rspDsGet("$ds@$snap", 'createtxg');
    if (!is_numeric($txg) || (int) $txg <= 0) {
        return null;
    }
    $h = rsHistory(explode('/', $ds)[0]);
    if ($h === null) {
        return null;
    }
    foreach ($h['was'][($h['names'][$ds] ?? "?$ds") . "/$name"] ?? [] as [$from, $to]) {
        if ($from < (int) $txg && ($to === null || (int) $txg <= $to)) {
            return true;
        }
    }
    return false;
}

/** The folders that were datasets of their own at the last backup run, by its own list: «<share>/<folder>» => that list's time */
function rsListedDatasets(array &$ctx): array
{
    if (isset($ctx['listed_ds'])) {
        return $ctx['listed_ds'];
    }
    $out = [];
    $file = is_string($ctx['old_shares'] ?? null) ? dirname($ctx['old_shares']) . '/zfs-list.txt' : '';
    if ($file !== '' && is_file($file) && !is_link($file)) {
        $time = (int) @filemtime($file);
        foreach (explode("\n", (string) @file_get_contents($file, false, null, 0, 1 << 22)) as $l) {
            if (preg_match('#^\S.*\s/mnt/[A-Za-z][\w.-]*/([^/]+/[^/]+)$#D', rtrim($l), $m)) {
                $out[$m[1]] = $time;
            }
        }
    }
    return $ctx['listed_ds'] = $out;
}

/**
 * Why a folder found empty in a state isn't what was there (`vm`, `dataset`), null: no fact says so. $path: /mnt/user/<share>/…;
 * $snap: the ZFS snapshot it was found in ({ds, name, inside: its path in it}), null for a copy from elsewhere; $time: the state's.
 */
function rsGapWhy(array &$ctx, string $path, ?array $snap, int $time): ?string
{
    $vm = isset($ctx['vm_dirs'][$path]) ? 'vm' : null;
    $rel = (string) preg_replace('#^/mnt/user/#', '', $path);
    if ($time > 0 && $time <= (rsListedDatasets($ctx)[$rel] ?? 0)) {
        return 'dataset';
    }
    if ($snap === null || !preg_match('#^/([^/]+)$#D', $snap['inside'], $m)) {
        return $vm;                     // a dataset lies in its parent's top folder: deeper down there is none (ZFS's own mountpoints)
    }
    // a snapshot never changes and what was, was: the history's answer is remembered for good
    $holds = &rsHoldsMemo();
    $key = "{$snap['ds']}@{$snap['name']}|$path|gap";
    if (!is_bool($holds['holds'][$key] ?? null)) {
        $was = rsWasDataset($snap['ds'], $snap['name'], $m[1]);
        if ($was === null) {
            return $vm;
        }
        $holds['holds'][$key] = $was;
        $holds['dirty'] = true;
    }
    return $holds['holds'][$key] ? 'dataset' : $vm;
}

/**
 * The time a moment's part is measured by against the last run's list of datasets — 0, never: a partner sends a share without the
 * datasets inside it, Kopia and a USB disk take them along (what is empty there was empty), and a unit's own top is no place in another
 */
function rsGapTime(array $part): int
{
    $own = rtrim((string) ($part['path'] ?? ''), '/') === rtrim((string) ($part['top'] ?? ''), '/');
    return !$own && preg_match('/^partner:|@/', (string) ($part['snap'] ?? '')) ? (int) ($part['time'] ?? 0) : 0;
}

/** The folders holding VM disks, by the packages: an empty one is never the state of a VM ($vms: his state's, or a scan's own) */
function rsVmDirs(array $vms): array
{
    $out = [];
    foreach ($vms as $v) {
        foreach ((array) ($v['folders'] ?? []) as $f) {
            $out[(string) ($f['path'] ?? '')] = true;
        }
    }
    unset($out['']);
    return $out;
}

/**
 * For a whole share: is the entry $n, found empty in a part of a moment, only the place of what isn't in it? Never one that is a
 * dataset now (that one is looked for in its own snapshots: rsItemPlaces()). As rsMomentEntries() and rsMomentHolds() ask it.
 *
 * @return callable(string, string, array): bool  the name, where it is read, the moment's part
 */
function rsGapEntry(array &$ctx, string $share, array $places): callable
{
    return function (string $n, string $real, array $part) use (&$ctx, $share, $places): bool {
        if (!rsEmptyPlace($real)) {
            return false;
        }
        foreach ($places as $p) {
            if (isset($ctx['zfs']["{$p['live']}/$n"])) {
                return false;
            }
        }
        $id = explode('@', (string) ($part['snap'] ?? ''), 2);
        $top = (string) ($part['top'] ?? '');
        $snap = count($id) === 2 && $top !== '' && under((string) $part['path'], $top)
            ? ['ds' => $id[0], 'name' => $id[1], 'inside' => substr((string) $part['path'], strlen($top)) . "/$n"] : null;
        return rsGapWhy($ctx, "/mnt/user/$share/$n", $snap, rsGapTime(['path' => "{$part['path']}/$n"] + $part)) !== null;
    };
}
