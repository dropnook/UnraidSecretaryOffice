<?php
declare(strict_types=1);

/*
 * An unencrypted USB disk (a target of mode `files`) on Mr. Backupsy's pages (2.0.0, piece F6): what the engine's last step
 * said of its units, and what the user says to it - how many states it keeps, «that's right» to a suspicious loss, the states
 * of a unit nobody backs up any more deleted. Everything shown comes from the engine's state files (state/target-<id>/:
 * result.json, states.json, forget.json), so it is there with the disk in a drawer. Nothing here touches the disk: the
 * retention goes into targets.ini, the confirmation into confirm.json (the one file there the office writes and the engine
 * only reads), the deletion is the engine's own (backup.sh --target-forget, through atd).
 */

/** A unit's folder on the disk as the engine names it: Shares/<share>, Apps/<folder>, VMs/<folder> or Flash */
function backupTargetUnitOk(mixed $v): bool
{
    return is_string($v) && preg_match('#^(Shares|Apps|VMs)/[^/\x00-\x1f\x7f]{1,255}$|^Flash$#D', $v) && !preg_match('#/\.\.?$#D', $v);
}

/** One of the engine's files about a target (JSON, v 1, of exactly this target), null when it isn't there or is another's */
function backupTargetNote(string $id, string $name, array $ctx = []): ?array
{
    $file = ($ctx['state'] ?? BACKUP_DATA_DIR . '/state') . "/target-$id/$name";
    clearstatcache(true, $file);
    $j = is_file($file) && !is_link($file) && (int) @filesize($file) < (8 << 20) ? readJson($file) : null;
    return is_array($j) && ($j['v'] ?? null) === 1 ? $j : null;
}

/** states.json: the engine's list of what lies on this very disk and folder (another disk's list under the same id says nothing) */
function backupTargetStates(string $id, array $t, array $ctx = []): ?array
{
    $j = backupTargetNote($id, 'states.json', $ctx);
    return $j !== null && ($j['id'] ?? null) === $id && is_string($j['fs_uuid'] ?? null) && strcasecmp($j['fs_uuid'], (string) ($t['fs_uuid'] ?? '')) === 0
        && ($j['folder'] ?? null) === ($t['folder'] ?? '') ? $j : null;
}

/** What the user confirmed on this target: unit => the state's number up to which every loss is right (confirm.json) */
function backupTargetConfirmed(string $id, array $ctx = []): array
{
    $units = backupTargetNote($id, 'confirm.json', $ctx)['units'] ?? null;
    return array_filter(is_array($units) ? $units : [], fn ($seq, $u) => backupTargetUnitOk($u) && is_int($seq) && $seq > 0, ARRAY_FILTER_USE_BOTH);
}

/** A target's retention as three numbers: days, weeks, months (targets.ini `keep`; none: the engine's own) */
function backupTargetKeepNow(array $t): array
{
    $keep = (string) ($t['keep'] ?? '');
    return array_map('intval', explode(' ', preg_match(TARGET_KEEP_RE, $keep) ? $keep : TARGET_KEEP));
}

/**
 * What the engine's last step said of an unencrypted disk's units, for his page - its state files alone (exact shapes, every
 * text checked): `oldest_unit`/`oldest_copy` - the unit whose newest state is the least recent (0: one that has none yet);
 * `held` - units the last run that reached them left without a new state for a reason the user can answer with «That's
 * intended…»: {unit, code: empty | gone | disk_missing, value, keys: the engine's keys for that answer (`empty:<folder>`,
 * `base:<disk or pool>`)}; `keep` - [days, weeks, months]; `size`, `free`, `time` - the disk as the last step left it;
 * `units` - each unit on it (at most 500): {dir, current: still backed up, states: how many complete ones, newest: its
 * newest state's time, missed, live: marks of that one, last: {code, value} - why the last run made no new state, or null,
 * suspect: {seq, half, files, bytes} - a loss nobody has confirmed (half: more than half of the files or the bytes), or null};
 * `forget` - the states of a unit being deleted, or the last time: {unit, state, why, finished}.
 */
function backupTargetFiles(string $id, array $t, ?array $res, array $ctx = []): array
{
    $count = fn ($v): int => is_int($v) && $v > 0 ? $v : 0;
    $out = ['oldest_copy' => is_int($res['oldest_copy'] ?? null) && $res['oldest_copy'] >= 0 ? $res['oldest_copy'] : null,
            'oldest_unit' => backupTargetUnitOk($res['oldest_unit'] ?? null) ? $res['oldest_unit'] : null, 'whole' => ($res['whole'] ?? null) === true, 'held' => [],
            'keep' => backupTargetKeepNow($t), 'size' => null, 'free' => null, 'time' => null, 'units' => [], 'forget' => backupTargetForgetNow($id, $ctx)];
    $j = backupTargetStates($id, $t, $ctx);
    if ($j === null) {
        return $out;
    }
    foreach (['size', 'free', 'time'] as $k) {
        $out[$k] = is_int($j[$k] ?? null) && $j[$k] >= 0 ? $j[$k] : null;
    }
    $confirmed = backupTargetConfirmed($id, $ctx);
    foreach (is_array($j['units'] ?? null) ? $j['units'] : [] as $u) {
        if (!is_array($u) || !backupTargetUnitOk($u['dir'] ?? null) || count($out['units']) >= 500) {
            continue;
        }
        $current = ($u['current'] ?? null) === true;
        $last = $current && is_array($u['last'] ?? null) && in_array($u['last']['result'] ?? null, ['held', 'failed'], true) && preg_match('/^[a-z_]{1,40}$/D', (string) ($u['last']['code'] ?? ''))
            ? $u['last'] : null;
        $v = is_string($last['value'] ?? null) && strlen($last['value']) <= 500 && !preg_match('/[\x00-\x1f\x7f]/', $last['value']) ? $last['value'] : '';
        if (($last['result'] ?? null) === 'held' && $v !== '' && count($out['held']) < 50) {
            $keys = match ($last['code']) {
                // a folder: a clean relative path (the engine names the share, or share/folder)
                'empty', 'gone' => $v[0] !== '/' && !array_filter(explode('/', $v), fn ($p) => $p === '' || $p === '.' || $p === '..') ? ["empty:$v"] : [],
                'disk_missing' => array_values(array_filter(array_map(fn ($d) => 'base:' . trim($d), explode(',', $v)), fn ($k) => (bool) preg_match('/^base:[A-Za-z0-9._-]{1,64}$/D', $k))),
                default => [],
            };
            if ($keys) {
                $out['held'][] = ['unit' => $u['dir'], 'code' => (string) $last['code'], 'value' => $v, 'keys' => $keys];
            }
        }
        $states = array_values(array_filter(is_array($u['states'] ?? null) ? $u['states'] : [], fn ($s) => is_array($s) && is_int($s['seq'] ?? null)));
        $new = $states[0] ?? null;
        $open = array_values(array_filter($states, fn ($s) => ($s['open'] ?? null) === true && $s['seq'] > ($confirmed[$u['dir']] ?? 0)));
        $why = (array) ($open[0]['suspect']['why'] ?? []);
        $pair = fn (string $k): ?array => is_int($open[0]['suspect'][$k][0] ?? null) && is_int($open[0]['suspect'][$k][1] ?? null) ? [$open[0]['suspect'][$k][0], $open[0]['suspect'][$k][1]] : null;
        $out['units'][] = ['dir' => $u['dir'], 'current' => $current, 'states' => count($states), 'newest' => $new === null ? null : ($count($new['source_time'] ?? null) ?: null),
                           'missed' => $count($new['missed'] ?? null), 'live' => !empty($new['live']), 'last' => $last === null ? null : ['code' => (string) $last['code'], 'value' => $v],
                           'suspect' => $open ? ['seq' => $open[0]['seq'], 'half' => (bool) array_intersect(['files', 'bytes'], $why), 'files' => $pair('files'), 'bytes' => $pair('bytes')] : null];
    }
    return $out;
}

/** An unencrypted target of targets.ini a request names, whole - with its keys */
function backupTargetFilesOf(array $r, array $ctx): array
{
    $id = textField($r, 'id');
    if (!preg_match(TARGET_ID_RE, $id)) {
        throw new Problem('bad_request');
    }
    $t = backupReadTargets($ctx['targets_file'] ?? null)[$id] ?? throw new Problem('target_unknown');
    if (!$t['ok'] || ($t['kind'] ?? '') !== 'usb' || ($t['mode'] ?? '') !== 'files') {
        throw new Problem('target_unknown');
    }
    return [$id, $t];
}

/**
 * backup.target_keep {id, days, weeks, months} - how many states of each unit this disk keeps (targets.ini `keep`): the
 * newest of each of the last so many days, weeks and months that have one. Fewer: the next backup deletes the rest - the
 * office never shortens it by itself. Not while a formatting enters its target in the same file.
 */
function backupTargetKeep(array $r): array
{
    $ctx = backupFormatCtx();
    [$id, $t] = backupTargetFilesOf($r, $ctx);
    $keep = implode(' ', [optInt($r, 'days', null, 1) ?? '', optInt($r, 'weeks', null) ?? '', optInt($r, 'months', null) ?? '']);
    if (!preg_match(TARGET_KEEP_RE, $keep)) {
        throw new Problem('target_keep');
    }
    if (backupFormatRunning() !== null) {
        throw new Problem('target_format_running');
    }
    if (!backupTargetSet($id, ['keep' => $keep], $ctx['targets_file'] ?? null)) {
        throw new Problem('target_save');
    }
    logLine("Mr. Backup: target $id keeps $keep (days weeks months), before: " . implode(' ', backupTargetKeepNow($t)));
    return ['ok' => true, 'targets' => backupTargetsAnew($ctx)];
}

/**
 * backup.target_confirm {id, unit, seq} - «that's right»: the loss the page showed (the unit's newest open one, by its
 * number) is intended. Written to confirm.json, which the engine reads: from the next backup on the older states go with
 * the retention again. A newer loss than the one shown stays open and is asked about anew.
 */
function backupTargetConfirm(array $r): array
{
    $ctx = backupFormatCtx();
    [$id, $t] = backupTargetFilesOf($r, $ctx);
    $unit = textField($r, 'unit');
    $seq = optInt($r, 'seq', null, 1) ?? throw new Problem('bad_request');
    $row = array_values(array_filter(backupTargetFiles($id, $t, null, $ctx)['units'], fn ($u) => $u['dir'] === $unit))[0] ?? null;
    if (($row['suspect']['seq'] ?? null) !== $seq) {
        throw new Problem('target_stale');
    }
    $units = [$unit => $seq] + backupTargetConfirmed($id, $ctx);
    writeAtomic(($ctx['state'] ?? BACKUP_DATA_DIR . '/state') . "/target-$id/confirm.json", jsonEncode(['v' => 1, 'units' => $units]), 0600, 0, 0);
    logLine("Mr. Backup: target $id - the user confirmed the loss in $unit (state number $seq): its older states go with the retention again");
    return ['ok' => true, 'targets' => backupTargetsAnew($ctx)];
}

/** forget.json: the states of a unit being deleted, or how that ended - «running» with nobody holding the engine's lock ended without a word */
function backupTargetForgetNow(string $id, array $ctx = []): ?array
{
    $j = backupTargetNote($id, 'forget.json', $ctx);
    if ($j === null || ($j['id'] ?? null) !== $id || !in_array($j['state'] ?? null, ['running', 'done', 'failed'], true) || !backupTargetUnitOk($j['unit'] ?? null)) {
        return null;
    }
    $dead = $j['state'] === 'running' && !flockHeld(($ctx['state'] ?? BACKUP_DATA_DIR . '/state') . '/lock');
    return ['unit' => $j['unit'], 'state' => $dead ? 'failed' : $j['state'], 'why' => $dead ? 'stopped' : (is_string($j['why'] ?? null) && preg_match('/^[a-z_]{1,40}$/D', $j['why']) ? $j['why'] : null),
            'states' => is_int($j['states'] ?? null) ? $j['states'] : 0, 'started' => is_int($j['started'] ?? null) ? $j['started'] : 0, 'finished' => is_int($j['finished'] ?? null) ? $j['finished'] : null];
}

/**
 * backup.target_forget {id, unit, states} - every state of a unit nobody backs up any more deleted from the disk, on the
 * user's word for exactly that unit with that many states. The engine does it (backup.sh --target-forget, through atd, behind
 * its lock) and refuses a unit that is still backed up; state/target-<id>/forget.json says how it stands.
 */
function backupTargetForget(array $r): array
{
    $ctx = backupFormatCtx();
    [$id, $t] = backupTargetFilesOf($r, $ctx);
    $unit = textField($r, 'unit');
    $n = optInt($r, 'states', null, 1);
    $row = array_values(array_filter(backupTargetFiles($id, $t, null, $ctx)['units'], fn ($u) => $u['dir'] === $unit))[0] ?? null;
    if ($row === null || $row['current'] || $row['states'] !== $n) {
        throw new Problem('target_stale');
    }
    if (targetPartition((string) ($t['fs_uuid'] ?? ''), $ctx) === null) {
        throw new Problem('target_absent');
    }
    $dir = ($GLOBALS['backupReady'] ?? 'backupCheckReady')();
    $asked = time();
    ($GLOBALS['backupLaunchTest'] ?? 'backupLaunch')(["$dir/backup.sh", "--target-forget=$id", "--unit=$unit"]);
    logLine("Mr. Backup: the user had the $n state(s) of $unit on target $id deleted");
    return ['ok' => true, 'asked' => $asked];
}

/** backup.target_forget_job {id, unit, asked} - how far that is: `job` null while the engine has not begun yet (or could not: its lock was taken) */
function backupTargetForgetJob(array $r): array
{
    $ctx = backupFormatCtx();
    [$id] = backupTargetFilesOf($r, $ctx);
    $unit = textField($r, 'unit');
    $asked = optInt($r, 'asked', 0);
    $now = backupTargetForgetNow($id, $ctx);
    $mine = $now !== null && $now['unit'] === $unit && $now['started'] >= $asked ? $now : null;
    return ['ok' => true, 'job' => $mine] + ($mine !== null && $mine['state'] !== 'running' ? ['targets' => backupTargetsAnew($ctx)] : []);
}
