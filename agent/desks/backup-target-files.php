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

/** A target's retention as three numbers: days, weeks, months (targets.ini `keep`; none: the engine's own) */
function backupTargetKeepNow(array $t): array
{
    $keep = (string) ($t['keep'] ?? '');
    return array_map('intval', explode(' ', preg_match(TARGET_KEEP_RE, $keep) ? $keep : TARGET_KEEP));
}

/** ... and how many full copies of each VM (targets.ini `keep_vms`; none: the engine's own) */
function backupTargetKeepVms(array $t): int
{
    $keep = (string) ($t['keep_vms'] ?? '');
    return preg_match(TARGET_KEEP_VMS_RE, $keep) ? (int) $keep : TARGET_KEEP_VMS;
}

/** A large file of a share that changed in so many states in a row is named on the page */
const BACKUP_BIG_FROM = 3;

/**
 * What the VMs take on an unencrypted disk (engine 2.99.6: every state a full copy), for the question how many fit: `n` - VMs
 * backed up that have a state there, `sum` and `largest` - what one copy of all of them and of the largest one takes (the
 * newest states' `room`; a state of an earlier engine, or one whose room is not known: its files' sizes, then `measured` is false - a
 * thin disk counts whole there), `lies` - what their full copies on the disk take now, `without` - VMs backed up without a state there.
 *
 * @param list<array> $units states.json's
 */
function backupTargetVms(array $units): array
{
    $out = ['n' => 0, 'sum' => 0, 'largest' => 0, 'lies' => 0, 'measured' => true, 'without' => 0];
    $num = fn ($v): ?int => is_int($v) && $v >= 0 ? $v : null;
    foreach ($units as $u) {
        if (!is_array($u) || ($u['current'] ?? null) !== true || !backupTargetUnitOk($u['dir'] ?? null) || !str_starts_with($u['dir'], 'VMs/')) {
            continue;
        }
        $states = array_values(array_filter(is_array($u['states'] ?? null) ? $u['states'] : [], 'is_array'));
        if (!$states) {
            $out['without']++;
            continue;
        }
        $room = $num($states[0]['room'] ?? null);
        $one = $room ?? $num($states[0]['bytes'] ?? null) ?? 0;
        $out['n']++;
        $out['sum'] += $one;
        $out['largest'] = max($out['largest'], $one);
        $out['measured'] = $out['measured'] && $room !== null;
        foreach ($states as $s) {
            $out['lies'] += ($s['full'] ?? null) === true ? ($num($s['room'] ?? null) ?? 0) : 0;
        }
    }
    return $out;
}

/**
 * What the engine's last step said of an unencrypted disk's units, for his page - its state files alone (exact shapes, every
 * text checked): `oldest_unit`/`oldest_copy` - the unit whose newest state is the least recent (0: one that has none yet);
 * `held` - units the last run that reached them left without a new state for a reason the user can answer with «That's
 * intended…»: {unit, code: empty | gone | disk_missing, value, keys: the engine's keys for that answer (`empty:<folder>`,
 * `base:<disk or pool>`)}; `keep` - [days, weeks, months], `keep_vms` - full copies of each VM, `keep_ask` - taken over and nobody
 * confirmed them so far: no run deletes a state (2.0.4); `vms` - what those take (backupTargetVms());
 * `big` - large files of shares that changed in the last states in a row (from BACKUP_BIG_FROM on, the largest first, at most 20): {share, path, size, n}; `size`, `free`, `time` - the disk as the last step left it;
 * `units` - each unit on it (at most 500): {dir, current: still backed up, former: the app's or VM's name its states carry when
 * that isn't the one backed up into this folder now (a VM renamed; the engine's word), or null, former_on: an app or a VM of
 * that name is backed up by now (settings.ini; the engine sorts the folders out in its next run): not to be deleted, states: how many complete
 * ones, newest: its newest state's time, missed, live: marks of that one, last: {code, value} - why the last run made no new
 * state, or null, suspect: {from, seq, half, back, files, bytes} - the losses nobody has confirmed, as one question: from and seq
 * the oldest one's and the newest one's number, files and bytes [the last state before the oldest one, the newest state]; half:
 * less than half is left, back: nothing is missing any more; again (round 5, the restore tester's N7): not back, but the newest state
 * has at least as much as the one before the NEWEST loss - what is missing went before that; or null};
 * `forget` - the states of a unit being deleted, or the last time: {unit, state, why, finished}.
 */
function backupTargetFiles(string $id, array $t, ?array $res, array $ctx = []): array
{
    $count = fn ($v): int => is_int($v) && $v > 0 ? $v : 0;
    $out = ['oldest_copy' => is_int($res['oldest_copy'] ?? null) && $res['oldest_copy'] >= 0 ? $res['oldest_copy'] : null,
            'oldest_unit' => backupTargetUnitOk($res['oldest_unit'] ?? null) ? $res['oldest_unit'] : null, 'whole' => ($res['whole'] ?? null) === true, 'held' => [],
            'keep' => backupTargetKeepNow($t), 'keep_vms' => backupTargetKeepVms($t), 'keep_ask' => backupTargetKeepAsked($id, (string) ($t['fs_uuid'] ?? ''), $ctx), 'vms' => null, 'big' => [], 'size' => null, 'free' => null, 'time' => null, 'units' => [], 'forget' => backupTargetForgetNow($id, $ctx)];
    $j = backupTargetStates($id, $t, $ctx);
    if ($j === null) {
        return $out;
    }
    foreach (['size', 'free', 'time'] as $k) {
        $out[$k] = is_int($j[$k] ?? null) && $j[$k] >= 0 ? $j[$k] : null;
    }
    $out['vms'] = backupTargetVms(is_array($j['units'] ?? null) ? $j['units'] : []);
    $confirmed = backupTargetConfirmed($id, $ctx);
    $settings = backupReadSettings(dirname($ctx['state'] ?? BACKUP_DATA_DIR . '/state') . '/settings.ini');
    foreach (is_array($j['units'] ?? null) ? $j['units'] : [] as $u) {
        if (!is_array($u) || !backupTargetUnitOk($u['dir'] ?? null) || count($out['units']) >= 500) {
            continue;
        }
        $current = ($u['current'] ?? null) === true;
        foreach ($current && str_starts_with($u['dir'], 'Shares/') && is_array($u['big'] ?? null) ? $u['big'] : [] as $b) {
            if (is_array($b) && is_string($b['path'] ?? null) && $b['path'] !== '' && strlen($b['path']) < 4096 && !preg_match('/[\x00-\x1f\x7f]/', $b['path']) && $count($b['size'] ?? null) && $count($b['n'] ?? null) >= BACKUP_BIG_FROM) {
                $out['big'][] = ['share' => substr($u['dir'], 7), 'path' => $b['path'], 'size' => $b['size'], 'n' => $b['n']];
            }
        }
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
        $former = $current && is_string($u['former'] ?? null) && $states && $u['former'] !== '' && strlen($u['former']) <= 255 && !preg_match('/[\x00-\x1f\x7f]/', $u['former']) ? $u['former'] : null;
        $out['units'][] = ['dir' => $u['dir'], 'current' => $current, 'former' => $former,
                           'former_on' => $former !== null && backupSetting($settings, (str_starts_with($u['dir'], 'VMs/') ? 'vm|' : 'app|') . $former, 'kopia') === 'yes', 'states' => count($states), 'newest' => $new === null ? null : ($count($new['source_time'] ?? null) ?: null),
                           'missed' => $count($new['missed'] ?? null), 'live' => !empty($new['live']), 'last' => $last === null ? null : ['code' => (string) $last['code'], 'value' => $v],
                           'suspect' => $open ? backupTargetLoss($states, $open) : null];
    }
    usort($out['big'], fn ($a, $b) => $b['size'] <=> $a['size']);
    $out['big'] = array_slice($out['big'], 0, 20);
    return $out;
}

/**
 * A USB target that had no room at its last step (either mode; result.json `why: full`), for every place that would promise its
 * copy (K24, 2026-12-31: a disk full for days, and the run card said every night «the first copy on it is part of this run»).
 * A later run that never got to its room (not plugged in, busy, stopped before it) changes nothing: the step before counts.
 * `kind` - full: nothing new goes there; tight: unencrypted, some units no longer fit, the others go on (states.json `no_room`);
 * `since` - when its first step of this row of full ones ended, `sure` - the step before that is known and had room, or there
 * was none: else «since at least»; `at` - its last full step; `free` - bytes free then, `whole_gb` - known in whole GB only
 * (Kopia's message carries no more); null: not measured; `nothing` - that step copied nothing; `broke` - the Kopia source
 * the room ran out at (what came after it was not tried), null: none, or not known; `units` - unencrypted: the ones that did not
 * fit, `none` - the ones without a single copy on it. From the engine's state files alone, never a look at the disk. null: not full
 * as far as known - also once the disk was measured later (states deleted there) with clearly more room than at that step.
 *
 * @return array{kind: string, since: ?int, sure: bool, at: int, free: ?int, whole_gb: bool, nothing: bool, broke: ?string, units: list<string>, none: list<string>}|null
 */
function backupTargetFull(string $id, ?array $res, ?array $files, array $ctx = []): ?array
{
    if ($res === null) {
        return null;
    }
    // what a step says of the room: full, true (it had some), null (nothing: its disk away, or it ended before it copied anything)
    $word = fn (?string $why, mixed $result, bool $copied): string|bool|null => $why === 'full' ? 'full'
        : ($why === null && ($copied || in_array($result, ['ok', 'warnings', 'failed'], true)) ? true : null);
    $units = array_values(array_filter($files['units'] ?? [], fn ($u) => $u['current'] && $u['former'] === null));
    $dirs = fn (callable $f): array => array_slice(array_column(array_filter($units, $f), 'dir'), 0, 50);
    $not = $dirs(fn ($u) => in_array($u['last']['code'] ?? null, ['no_room', 'full'], true));
    $out = ['kind' => 'full', 'since' => null, 'sure' => false, 'at' => 0, 'free' => $files['free'] ?? null, 'whole_gb' => false,
            'nothing' => false, 'broke' => null, 'units' => $not, 'none' => $dirs(fn ($u) => $u['states'] === 0)];
    $now = $word(is_string($res['why'] ?? null) ? $res['why'] : null, $res['result'] ?? null, (int) ($res['done'] ?? 0) > 0);
    if ($now === 'full') {
        $out['since'] = $out['at'] = max(0, (int) ($res['finished'] ?? 0));       // the run going on is not in the history yet
        $out['nothing'] = ($res['done'] ?? null) === 0;
    }
    $lines = $now === true ? [] : (@file(($ctx['state'] ?? BACKUP_DATA_DIR . '/state') . '/history.jsonl', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []);
    $then = null;                                                    // bytes free at that last step, by its message
    $before = false;                                                 // a step before this row of full ones is known: it had room
    foreach (array_reverse($lines) as $line) {
        $j = str_contains($line, $id) ? json_decode($line, true) : null;
        $t = array_values(array_filter(is_array($j['targets'] ?? null) ? $j['targets'] : [], fn ($x) => is_array($x) && ($x['id'] ?? null) === $id))[0] ?? null;
        $done = is_array($t['done'] ?? null) ? array_values(array_filter($t['done'], 'is_array')) : [];
        $copied = (bool) array_filter($done, fn ($d) => ($d['ok'] ?? null) === true);
        $w = $t === null ? null : $word(is_string($t['why'] ?? null) ? $t['why'] : null, $t['result'] ?? null, $copied);
        if ($w === null) {
            continue;
        }
        if ($w === true) {
            $before = true;
            break;
        }
        $at = is_int($t['finished'] ?? null) ? $t['finished'] : (is_int($j['finished'] ?? null) ? $j['finished'] : 0);
        if ($at <= 0) {
            continue;
        }
        if ($out['at'] === 0) {
            $out['at'] = $at;
            $out['nothing'] = !$copied;
        }
        $out['since'] = $at;
        if ($at !== $out['at']) {
            continue;
        }
        // the step ends at the source the room ran out at: the last one, if it failed - an earlier one failed for a reason of its own
        $d = $files === null && $done ? $done[count($done) - 1] : [];
        if (($d['ok'] ?? null) === false && is_string($d['name'] ?? null) && $d['name'] !== '') {
            $out['broke'] = $d['name'];
        }
        foreach (backupWarningItems($j['warning_items'] ?? null) as $x) {
            if ($x['code'] === 'target_full' && ($x['params']['id'] ?? null) === $id && preg_match('/^\d{1,6}$/D', $x['params']['free'] ?? '')) {
                $then = (int) $x['params']['free'] * 1073741824;
            }
        }
    }
    if ($out['since'] === null) {
        return $not ? ['kind' => 'tight'] + $out : null;
    }
    $out['sure'] = $before || count($lines) < BACKUP_HISTORY_KEPT;   // the file still holds the first run: none before had it otherwise
    if (is_int($files['free'] ?? null) && $then !== null && ($files['time'] ?? 0) > $out['at'] + 60
            && $files['free'] > $then + 1073741824 + intdiv((int) ($files['size'] ?? 0), 100)) {
        return null;
    }
    if ($out['free'] === null && $then !== null) {
        $out['free'] = $then;
        $out['whole_gb'] = true;
    }
    return $out;
}

/**
 * The open losses of a unit as the one question «that's right» answers (it confirms all of them): the last state before the
 * oldest one against the newest state - never the newest loss's own numbers alone, which say nothing of an older one.
 *
 * @param list<array> $states newest first
 * @param list<array> $open those of them with an open loss, newest first
 */
function backupTargetLoss(array $states, array $open): array
{
    $first = $open[count($open) - 1];
    $new = $states[0];
    $was = array_values(array_filter($states, fn ($s) => $s['seq'] < $first['seq']))[0] ?? null;
    $pair = function (string $k) use ($was, $first, $new): ?array {
        $a = $was[$k] ?? $first['suspect'][$k][0] ?? null;       // the state before it gone from the disk: what its record says of it
        return is_int($a) && is_int($new[$k] ?? null) ? [$a, $new[$k]] : null;
    };
    $files = $pair('files');
    $bytes = $pair('bytes');
    $less = fn (?array $p, int $by): bool => $p !== null && $p[1] * $by < $p[0];
    $back = $open[0]['seq'] !== $new['seq'] && $files !== null && $bytes !== null && !$less($files, 1) && !$less($bytes, 1);
    // the state before the newest loss (or what that loss's record says of it), against the newest state
    $last = array_values(array_filter($states, fn ($s) => $s['seq'] < $open[0]['seq']))[0] ?? null;
    $near = function (string $k) use ($last, $open, $new): ?array {
        $a = $last[$k] ?? $open[0]['suspect'][$k][0] ?? null;
        return is_int($a) && is_int($new[$k] ?? null) ? [$a, $new[$k]] : null;
    };
    $f2 = $near('files');
    $b2 = $near('bytes');
    return ['from' => $first['seq'], 'seq' => $open[0]['seq'], 'half' => $less($files, 2) || $less($bytes, 2), 'back' => $back,
            'again' => !$back && $files !== null && $bytes !== null && count($open) > 1 && $open[0]['seq'] !== $new['seq'] && $f2 !== null && $b2 !== null && !$less($f2, 1) && !$less($b2, 1),
            'files' => $files, 'bytes' => $bytes];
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
 * backup.target_keep {id, days, weeks, months, vms?} - how many states of each unit this disk keeps (targets.ini `keep`): the
 * newest of each of the last so many days, weeks and months that have one; of a VM the newest `vms` full copies (`keep_vms`; an older
 * page names none: it stays as it is). Fewer: the next backup deletes the rest - the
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
    $vms = optInt($r, 'vms', null);
    if ($vms !== null && !preg_match(TARGET_KEEP_VMS_RE, (string) $vms)) {
        throw new Problem('target_keep');
    }
    if (backupFormatRunning() !== null) {
        throw new Problem('target_format_running');
    }
    if (!backupTargetSet($id, ['keep' => $keep] + ($vms === null ? [] : ['keep_vms' => (string) $vms]), $ctx['targets_file'] ?? null)) {
        throw new Problem('target_save');
    }
    backupTargetKeepAsked($id, (string) ($t['fs_uuid'] ?? ''), $ctx, false);         // said now: from the next backup on it counts
    logLine("Mr. Backup: target $id keeps $keep (days weeks months), before: " . implode(' ', backupTargetKeepNow($t))
        . ($vms === null ? '' : "; $vms full copies of each VM, before: " . backupTargetKeepVms($t)));
    return ['ok' => true, 'targets' => backupTargetsAnew($ctx)];
}

/**
 * backup.target_confirm {id, unit, from, seq} - «that's right»: the losses the page showed (all of the unit's open ones, by the
 * oldest one's and the newest one's number) are intended. Written to confirm.json, which the engine reads: from the next
 * backup on the older states go with the retention again. Another oldest or newest one than shown: nothing is written. Nor
 * while the unit's states are being deleted: the number would outlive them, and a loss among its new states would count as confirmed.
 */
function backupTargetConfirm(array $r): array
{
    $ctx = backupFormatCtx();
    [$id, $t] = backupTargetFilesOf($r, $ctx);
    $unit = textField($r, 'unit');
    $seq = optInt($r, 'seq', null, 1) ?? throw new Problem('bad_request');
    $from = optInt($r, 'from', null, 1) ?? throw new Problem('bad_request');
    $row = array_values(array_filter(backupTargetFiles($id, $t, null, $ctx)['units'], fn ($u) => $u['dir'] === $unit))[0] ?? null;
    if (($row['suspect']['seq'] ?? null) !== $seq || $row['suspect']['from'] !== $from) {
        throw new Problem('target_stale');
    }
    $forget = backupTargetForgetNow($id, $ctx);
    if ($forget !== null && $forget['unit'] === $unit && $forget['state'] === 'running') {
        throw new Problem('target_forget_running');
    }
    backupTargetConfirmWrite($id, [$unit => $seq] + backupTargetConfirmed($id, $ctx), $ctx);
    logLine("Mr. Backup: target $id - the user confirmed the loss in $unit (state number $from" . ($from === $seq ? '' : " to $seq") . '): its older states go with the retention again');
    return ['ok' => true, 'targets' => backupTargetsAnew($ctx)];
}

/** confirm.json written anew: unit => number (none: an empty object, as the engine reads it) */
function backupTargetConfirmWrite(string $id, array $units, array $ctx): void
{
    writeAtomic(($ctx['state'] ?? BACKUP_DATA_DIR . '/state') . "/target-$id/confirm.json", jsonEncode(['v' => 1, 'units' => (object) $units]), 0600, 0, 0);
}

/** How long after the click the engine may take to begin a deletion (it starts through atd) */
const BACKUP_FORGET_BEGIN = 90;

/**
 * forget.json: the states of a unit being deleted, or how that ended - «running» with nobody holding the engine's lock ended without a word.
 * From the click until the engine writes it: the agent's own (`asked`), begun = false; never begun: as if it had not been asked
 */
function backupTargetForgetNow(string $id, array $ctx = []): ?array
{
    $j = backupTargetNote($id, 'forget.json', $ctx);
    if ($j === null || ($j['id'] ?? null) !== $id || !in_array($j['state'] ?? null, ['running', 'done', 'failed'], true) || !backupTargetUnitOk($j['unit'] ?? null)) {
        return null;
    }
    $asked = ($j['asked'] ?? null) === true;
    if ($asked && abs(time() - (int) ($j['started'] ?? 0)) > BACKUP_FORGET_BEGIN) {
        return null;
    }
    $dead = !$asked && $j['state'] === 'running' && !flockHeld(($ctx['state'] ?? BACKUP_DATA_DIR . '/state') . '/lock');
    return ['unit' => $j['unit'], 'begun' => !$asked, 'state' => $dead ? 'failed' : $j['state'], 'why' => $dead ? 'stopped' : (is_string($j['why'] ?? null) && preg_match('/^[a-z_]{1,40}$/D', $j['why']) ? $j['why'] : null),
            'states' => is_int($j['states'] ?? null) ? $j['states'] : 0, 'started' => is_int($j['started'] ?? null) ? $j['started'] : 0, 'finished' => is_int($j['finished'] ?? null) ? $j['finished'] : null];
}

/**
 * backup.target_forget {id, unit, states} - every state of a unit nobody backs up any more deleted from the disk, on the
 * user's word for exactly that unit with that many states - or those of a renamed app or VM in the folder of the one backed up
 * now (`former`), unless that name is backed up, too. The engine does it (backup.sh --target-forget, through atd, behind its lock) and refuses a unit that is
 * still backed up and another number of states; state/target-<id>/forget.json says how it stands. A «that's right» of the unit
 * goes first: its numbers begin at 1 again with the next first state, and a loss there would count as confirmed.
 */
function backupTargetForget(array $r): array
{
    $ctx = backupFormatCtx();
    [$id, $t] = backupTargetFilesOf($r, $ctx);
    $unit = textField($r, 'unit');
    $n = optInt($r, 'states', null, 1);
    $row = array_values(array_filter(backupTargetFiles($id, $t, null, $ctx)['units'], fn ($u) => $u['dir'] === $unit))[0] ?? null;
    if ($row === null || ($row['current'] && ($row['former'] === null || $row['former_on'])) || $row['states'] !== $n) {
        throw new Problem('target_stale');
    }
    if (targetPartition((string) ($t['fs_uuid'] ?? ''), $ctx) === null) {
        throw new Problem('target_absent');
    }
    $dir = ($GLOBALS['backupReady'] ?? 'backupCheckReady')();
    $asked = time();
    $confirmed = backupTargetConfirmed($id, $ctx);
    if (isset($confirmed[$unit])) {
        backupTargetConfirmWrite($id, array_diff_key($confirmed, [$unit => 0]), $ctx);
    }
    // running from here on, not only once the engine writes it: a «that's right» in between would outlive the states
    $note = ($ctx['state'] ?? BACKUP_DATA_DIR . '/state') . "/target-$id/forget.json";
    writeAtomic($note, jsonEncode(['v' => 1, 'id' => $id, 'unit' => $unit, 'state' => 'running', 'asked' => true, 'why' => null, 'states' => 0, 'started' => $asked, 'finished' => null]), 0600, 0, 0);
    try {
        ($GLOBALS['backupLaunchTest'] ?? 'backupLaunch')(["$dir/backup.sh", "--target-forget=$id", "--unit=$unit", "--states=$n"]);
    } catch (Throwable $e) {
        @unlink($note);
        throw $e;
    }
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
    $mine = $now !== null && $now['begun'] && $now['unit'] === $unit && $now['started'] >= $asked ? $now : null;
    return ['ok' => true, 'job' => $mine] + ($mine !== null && $mine['state'] !== 'running' ? ['targets' => backupTargetsAnew($ctx)] : []);
}
