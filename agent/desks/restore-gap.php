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
 *            (<backup place>/server/zfs-list.txt), for the state of that very run: it writes the list, then takes its snapshots
 * An empty folder without such a fact stays restorable; another state that holds something is chosen before it, and he says
 * that it is empty. For a state of another run the list proves nothing, but it is a hint: said as one (rsGapHint()).
 */

const RS_HISTORY_WAIT = 5.0;        // s: a pool's history is read no longer (then nothing is claimed): the agent waits meanwhile
const RS_HISTORY_AGAIN = 3600;      // s: … and one that couldn't be read in that time isn't tried again before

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
    if (!is_array($kept) || $now - $kept['at'] > ($kept['says'] === null ? RS_HISTORY_AGAIN : 60)) {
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

/**
 * The folders that were datasets of their own at the last backup run, by its own list (server/zfs-list.txt) — and which run that
 * was: server/run.json names it, so do the snapshots it takes right after. Never compared by the clock: the list is always a
 * little older than the snapshots of its own run (the review of 2.0.1, R1). No run named: `run` '' — then it proves nothing.
 *
 * @return array{run: string, time: int, prefix: string, ds: array<string, true>}  ds: «<share>/<folder>», deeper ones too
 */
function rsListedDatasets(array &$ctx): array
{
    if (isset($ctx['listed_ds'])) {
        return $ctx['listed_ds'];
    }
    $out = ['run' => '', 'time' => 0, 'prefix' => '', 'ds' => []];
    $dir = is_string($ctx['old_shares'] ?? null) ? dirname($ctx['old_shares']) : '';
    $file = "$dir/zfs-list.txt";
    if ($dir !== '' && is_file($file) && !is_link($file)) {
        foreach (explode("\n", (string) @file_get_contents($file, false, null, 0, 1 << 22)) as $l) {
            if (preg_match('#^\S.*\s/mnt/[A-Za-z][\w.-]*/([^/]+/.+)$#D', rtrim($l), $m)) {
                $out['ds'][$m[1]] = true;
            }
        }
        $j = is_link("$dir/run.json") ? [] : (readJson("$dir/run.json") ?? []);
        $own = array_values(array_filter((array) ($j['files'] ?? []), fn ($f) => is_array($f) && ($f['path'] ?? null) === 'zfs-list.txt'))[0]['run'] ?? null;
        $run = rsStr($own ?? $j['run'] ?? '');
        $out['run'] = rsRunTime($run) !== null ? $run : '';
        $out['time'] = (int) (rsRunTime($run) ?? 0);
        $out['prefix'] = is_link("$dir/settings.ini") || !is_file("$dir/settings.ini") ? '' : rsStr(backupSetting(backupReadSettings("$dir/settings.ini"), 'general', 'snap_prefix'));
    }
    return $ctx['listed_ds'] = $out;
}

/**
 * Every folder known to have been a dataset of its own, by any run the office knows (2.0.2): the last run's list (rsListedDatasets()) and
 * what each run in the history says stayed here of a partner's units (backupPartnerLeftRuns()). After a loss the last run knows
 * nothing of what was lost - an earlier one does. A hint, never the whole list of a run.
 *
 * @return array{runs: array<string, array<string, true>>, any: array<string, int>}  runs: run => <share>/<folder>; any: => its newest time
 */
function rsKnownDatasets(array &$ctx): array
{
    if (isset($ctx['known_ds'])) {
        return $ctx['known_ds'];
    }
    $l = rsListedDatasets($ctx);
    $out = ['runs' => $l['run'] === '' ? [] : [$l['run'] => $l['ds']], 'any' => array_map(fn ($x) => $l['time'], $l['ds'])];
    foreach (backupPartnerLeftRuns(rsUbData()) as $run => $pairs) {
        foreach (array_merge(...array_map('array_values', array_values($pairs))) as $paths) {
            foreach ($paths as $path) {
                $out['runs'][$run][$path] = true;
                $out['any'][$path] = max($out['any'][$path] ?? 0, (int) rsRunTime((string) $run));
            }
        }
    }
    return $ctx['known_ds'] = $out;
}

/** When the newest run was that knew one of these ($names below <share>[/<folder>]) as a dataset of its own */
function rsKnownWhen(array &$ctx, string $top, array $names): int
{
    $any = rsKnownDatasets($ctx)['any'];
    return max([0, ...array_map(fn ($n) => $any["$top/$n"] ?? 0, array_values($names))]);
}

/**
 * The run a moment's part is the state of, as its snapshot's name says it: '' — none (a snapshot of nobody's run), or a copy the
 * list says nothing about: a partner sends a share without the datasets inside it, Kopia and a USB disk take them along (what is
 * empty there was empty), and a unit's own top is no place in another.
 */
function rsGapRun(array &$ctx, array $part): string
{
    return rtrim((string) ($part['path'] ?? ''), '/') === rtrim((string) ($part['top'] ?? ''), '/') ? '' : rsPartRun($ctx, $part);
}

/** ... of a part's state, wherever in it one looks */
function rsPartRun(array &$ctx, array $part): string
{
    $id = (string) ($part['snap'] ?? '');
    $name = (string) ($part['name'] ?? '');
    if (!preg_match('/(\d{8}-\d{4})$/D', $name, $m)) {
        return '';
    }
    return str_starts_with($id, 'partner:') || (str_contains($id, '@') && backupIsEngineSnap($name, array_merge($ctx['prefixes'] ?? [], [rsListedDatasets($ctx)['prefix']]))) ? $m[1] : '';
}

/**
 * No proof, but a word before an empty folder comes back: it was a dataset of its own at a backup run the office knows (that one's time,
 * else 0), and this state of a share — a ZFS snapshot or a partner's copy — is of another run. Never of one that is a dataset now.
 */
function rsGapHint(array &$ctx, string $path, array $part, array $lives = []): int
{
    $id = (string) ($part['snap'] ?? '');
    $was = rsKnownDatasets($ctx)['any'][(string) preg_replace('#^/mnt/user/#', '', $path)] ?? 0;
    if (!$was || (!str_starts_with($id, 'partner:') && !str_contains($id, '@'))
        || rtrim((string) ($part['path'] ?? ''), '/') === rtrim((string) ($part['top'] ?? ''), '/')) {
        return 0;
    }
    return array_filter($lives, fn ($at) => isset($ctx['zfs'][$at])) ? 0 : $was;
}

/**
 * Why a folder found empty in a state isn't what was there (`vm`, `dataset`), null: no fact says so. $path: /mnt/user/<share>/…;
 * $snap: the ZFS snapshot it was found in ({ds, name, inside: its path in it}), null for a copy from elsewhere; $run: the run
 * whose state it is (rsGapRun()), '' for none.
 */
function rsGapWhy(array &$ctx, string $path, ?array $snap, string $run): ?string
{
    $vm = isset($ctx['vm_dirs'][$path]) ? 'vm' : null;
    $rel = (string) preg_replace('#^/mnt/user/#', '', $path);
    if ($run !== '' && isset(rsKnownDatasets($ctx)['runs'][$run][$rel])) {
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
 * The datasets that stood right below $ds when its snapshot was taken, by the pool's history ([]: none, or nobody can say)
 *
 * @return list<string>
 */
function rsDatasetsAt(string $ds, string $snap): array
{
    $txg = isset($GLOBALS['rs']['snap_txg']) ? ($GLOBALS['rs']['snap_txg'])("$ds@$snap") : rspDsGet("$ds@$snap", 'createtxg');
    $h = is_numeric($txg) && (int) $txg > 0 ? rsHistory(explode('/', $ds)[0]) : null;
    $top = ($h['names'][$ds] ?? "?$ds") . '/';
    $out = [];
    foreach ($h['was'] ?? [] as $place => $times) {
        $name = str_starts_with((string) $place, $top) ? substr((string) $place, strlen($top)) : '';
        foreach ($name === '' || str_contains($name, '/') ? [] : $times as [$from, $to]) {
            if ($from < (int) $txg && ($to === null || (int) $txg <= $to)) {
                $out[$name] = $name;
            }
        }
    }
    return array_values($out);
}

/**
 * Folders below what comes back that are empty in the state because they were datasets of their own (the code review, 3): an app's
 * dataset brought back from its own snapshot without the database's dataset inside it. By the same facts as rsGapWhy(); `maybe`:
 * only a hint, the list is another run's; `here`: a dataset here now that holds something (the plan has its own word for it,
 * note.files_inner). $part: what is copied from ({path, top, snap, name}); $lives: where it lies here (nothing asleep). One look
 * per name the facts give, never through the tree.
 *
 * @return array{sure: list<string>, maybe: list<string>, here: list<string>}  their paths below it
 */
function rsGapInside(array &$ctx, string $path, array $part, array $lives): array
{
    $id = (string) ($part['snap'] ?? '');
    $rel = preg_replace('#^/mnt/user/#', '', $path) . '/';
    $l = rsKnownDatasets($ctx);
    $run = rsPartRun($ctx, $part);
    $found = [];
    if (str_contains($id, '@') || str_starts_with($id, 'partner:')) {
        foreach (array_keys($l['any']) as $ds) {
            if (str_starts_with((string) $ds, $rel)) {
                $found[substr((string) $ds, strlen($rel))] = $run !== '' && isset($l['runs'][$run][$ds]) ? 'sure' : 'maybe';
            }
        }
    }
    if (str_contains($id, '@') && rtrim((string) $part['path'], '/') === rtrim((string) ($part['top'] ?? ''), '/')) {
        [$ds, $snap] = explode('@', $id, 2);
        foreach (rsDatasetsAt($ds, $snap) as $n) {
            $found[$n] = 'sure';
        }
    }
    foreach ($lives as $at) {
        foreach (array_keys($ctx['zfs']) as $mp) {
            if (str_starts_with((string) $mp, "$at/")) {
                $sub = substr((string) $mp, strlen($at) + 1);
                $found[$sub] = rsEmptyPlace((string) $mp) ? ($found[$sub] ?? 'none') : 'here';
            }
        }
    }
    $out = ['sure' => [], 'maybe' => [], 'here' => []];
    $real = $found ? rsSnapReal((string) $part['path']) : null;
    if ($real !== null) {
        // (a USB disk's: in one go, given up when it falls silent)
        $empty = rsfRead($real, fn (): array => array_values(array_filter(array_map('strval', array_keys($found)),
            fn ($sub) => !str_contains("/$sub/", '/../') && !rsLinkBelow($real, "$real/$sub") && rsEmptyPlace("$real/$sub"))));
        foreach ($empty as $sub) {
            if ($found[$sub] !== 'none') {
                $out[$found[$sub]][] = $sub;
            }
        }
    }
    rsSnapReadRelease();
    return $out;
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
 * For a whole share: is the entry $n, found empty in a part of a moment, only the place of what isn't in it? One that is a dataset
 * here now is looked for in its own snapshots (rsItemPlaces()) where the state is a ZFS snapshot of this server; a partner's copy,
 * Kopia's or a USB disk's is asked like any other (the code review, 2). As rsMomentEntries() and rsMomentHolds() ask it.
 *
 * @return callable(string, string, array): ?string  the name, where it is read, the moment's part; why (rsGapWhy()), null: it is not
 */
function rsGapEntry(array &$ctx, string $share, array $places): callable
{
    return function (string $n, string $real, array $part) use (&$ctx, $share, $places): ?string {
        if (!rsEmptyPlace($real)) {
            return null;
        }
        foreach (str_contains((string) ($part['snap'] ?? ''), '@') ? $places : [] as $p) {
            if (isset($ctx['zfs']["{$p['live']}/$n"])) {
                return null;
            }
        }
        $id = explode('@', (string) ($part['snap'] ?? ''), 2);
        $top = (string) ($part['top'] ?? '');
        $snap = count($id) === 2 && $top !== '' && under((string) $part['path'], $top)
            ? ['ds' => $id[0], 'name' => $id[1], 'inside' => substr((string) $part['path'], strlen($top)) . "/$n"] : null;
        return rsGapWhy($ctx, "/mnt/user/$share/$n", $snap, rsGapRun($ctx, ['path' => "{$part['path']}/$n"] + $part));
    };
}

/**
 * Folders that come back empty and were datasets of their own at another run's list: named with that run's day (rsGapHint()).
 * $names: a whole share's entries, or ($whole false) the one folder the moment's parts are.
 */
function rsGapHintNote(array &$plan, array $moment, string $share, array $names, array $places, array &$ctx, bool $whole = true): void
{
    $list = [];
    $when = 0;
    foreach (array_filter($names, fn ($n) => isset(rsKnownDatasets($ctx)['any']["$share/$n"])) as $n) {
        $sub = $whole ? "/$n" : '';
        $at = 0;
        foreach ($moment['parts'] as $part) {
            $real = rsSnapReal($part['path'] . $sub);
            if ($real === null || !file_exists($real)) {
                continue;
            }
            if (!rsEmptyPlace($real)) {
                $at = 0;
                break;
            }
            $at = max($at, rsGapHint($ctx, "/mnt/user/$share/$n", ['path' => $part['path'] . $sub] + $part, array_map(fn ($p) => $p['live'] . $sub, $places)));
        }
        rsSnapReadRelease();
        if ($at) {
            $list[] = $n;
            $when = max($when, $at);
        }
    }
    if ($list) {
        $plan['notes'][] = ['key' => 'note.files_empty_listed', 'warn' => true, 'params' => ['names' => implode(', ', $list), 'when' => $when]];
    }
}

/** What a whole share didn't bring is said in the result too, in the same words as before the start */
function rsGapAfter(array &$plan): void
{
    foreach ($plan['notes'] as $n) {
        if (in_array($n['key'], ['note.files_ds_gaps', 'note.files_ds_gaps_part', 'note.files_empty_listed', 'note.swap_ds_gaps'], true)) {
            $plan['after'][] = ['key' => $n['key'], 'params' => $n['params']];
        } elseif ($n['key'] === 'note.files_empty_kept') {
            $plan['after'][] = ['key' => 'after.files_empty_kept', 'params' => $n['params']];
        }
    }
}

/**
 * «Swap it in…» makes the partner's copy of a share the share itself: the folders in it that are only the place of what isn't in
 * it are named (the review, R2) - as copying does, only that they come along as empty folders. $dir: the copy, readable.
 */
function rsGapSwapNotes(array &$plan, string $dir, string $share, string $snap, array &$ctx): void
{
    $part = ['path' => $dir, 'snap' => 'partner:', 'name' => $snap, 'time' => 0, 'top' => $dir];
    $moment = ['parts' => ['kopia' => $part]];
    $e = rsMomentEntries($moment, [], [], rsGapEntry($ctx, $share, []));
    if ($e['ds']) {
        $plan['notes'][] = ['key' => 'note.swap_ds_gaps', 'warn' => true, 'params' => ['names' => implode(', ', $e['ds'])]];
    }
    rsGapHintNote($plan, $moment, $share, array_map('strval', array_keys($e['names'])), [], $ctx);
}
