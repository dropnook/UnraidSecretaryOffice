<?php
declare(strict_types=1);

/*
 * Mr. Restori and the backup targets (release 2.0.0) - a backup exists for a restore that works, on this server and on
 * a foreign or brand-new Unraid.
 *
 *   From the target itself. What a Kopia target holds is asked of its repository (`snapshot list --all --json` through
 *   the target's own config file and cache), never read from this server's settings: every source as
 *   user@host:/path, grouped by who made it. A source is named by that `origin` in every request (rsKopiaAsk()).
 *   Its head line («last copy») comes from the target's own result file (state/target-<id>/result.json), never from
 *   history.jsonl's «main» entry.
 *
 *   Connect for restore = read-only. A USB disk that carries another server's marker (or this server's, unknown here)
 *   is connected with `repository connect --readonly` (Kopia 0.23.1: writes are refused «storage is read-only») through
 *   a config file of its own, /config/uso-ro-<id>.config, and is mounted read-only for as long as it is read - the
 *   mount is the hard guard. It is remembered in HIS state (data/restore/targets.json), never in targets.ini: no
 *   backup run can see it. The password is typed once (apiSecretStash() -> RAM -> Kopia's stdin) and kept by Kopia in
 *   its own config folder, as for any Kopia connection - nowhere in the office.
 *
 *   The new-server path. 1. connect (above); 2. the backup place fetched from the target: its source (the one tagged
 *   uso-place) restored into the Kopia container's restore folder as <id>-place-<time> (a plan of kind kopia, like any
 *   other); 3. that folder is his backup place from then on (rsTargetPlaces() -> rsPlacePulled(): read as another
 *   server's word, safety dumps in his own folder), so the packages, server/settings.ini («Onto a new server») and
 *   everything else work as from a place pulled from a partner; 4. shares, apps' and VMs' folders: listed and brought
 *   back per source. A repository without the place: the enumeration alone (shares by <root>/<share>, apps and VMs by
 *   .apps/<app>, .vms/<vm>) - said on the page.
 *
 *   Take over («adopt») is another step, only on the user's word: targetAdopt() (agent/lib/targetkopia.php).
 *
 * Every Kopia call here carries the target's config argument and cache, and only reads: snapshot list, show, snapshot
 * restore, repository status; repository connect only with --readonly; repository disconnect only of his own
 * uso-ro-<id> config (tests grep). Before anything is believed the repository is asked for its id (rstOpen()).
 */

/** His own note of the targets: {v: 1, connections: {<id>: {…}}, found: [...], looked} — root only */
function rstFile(): string
{
    return rsData() . '/targets.json';
}

/** @return array{connections: array<string, array>, found: list<array>, looked: int} */
function rstRead(): array
{
    $file = rstFile();
    $j = is_link($file) ? null : readJson($file);
    $out = ['connections' => [], 'found' => [], 'looked' => 0];
    if ($j === null || ($j['v'] ?? null) !== 1) {
        return $out;
    }
    $text = fn ($v) => is_string($v) && strlen($v) <= 200 && !preg_match('/[\x00-\x1f\x7f]/', $v) ? $v : '';
    $hex = fn ($v, string $re) => is_string($v) && preg_match($re, $v) ? $v : '';
    foreach ((array) ($j['connections'] ?? []) as $id => $c) {
        if (!is_array($c) || !preg_match(TARGET_ID_RE, (string) $id) || ($c['id'] ?? null) !== (string) $id
            || $hex($c['fs_uuid'] ?? null, '/^[0-9A-Fa-f-]{4,64}$/D') === '' || $hex($c['repo'] ?? null, '/^[0-9a-f]{16,128}$/D') === '') {
            continue;                                   // only in exactly his shape
        }
        $out['connections'][(string) $id] = ['id' => (string) $id, 'fs_uuid' => $c['fs_uuid'], 'repo' => $c['repo'], 'name' => $text($c['name'] ?? null),
            'server_name' => $text($c['server_name'] ?? null), 'server_id' => $hex($c['server_id'] ?? null, '/^[0-9a-f]{16}$/D'), 'label' => $text($c['label'] ?? null),
            'created' => $text($c['created'] ?? null), 'client' => $text($c['client'] ?? null), 'connected' => (int) ($c['connected'] ?? 0), 'newest' => (int) ($c['newest'] ?? 0)];
    }
    foreach ((array) ($j['found'] ?? []) as $f) {
        if (is_array($f) && $hex($f['fs_uuid'] ?? null, '/^[0-9A-Fa-f-]{4,64}$/D') !== '') {
            $out['found'][] = ['fs_uuid' => $f['fs_uuid'], 'label' => $text($f['label'] ?? null), 'model' => $text($f['model'] ?? null), 'size' => (int) ($f['size'] ?? 0),
                'id' => $hex($f['id'] ?? null, TARGET_ID_RE) ?: null, 'mode' => in_array($f['mode'] ?? null, ['kopia', 'files'], true) ? $f['mode'] : null,
                'server_name' => $text($f['server_name'] ?? null), 'created' => $text($f['created'] ?? null),
                'whose' => in_array($f['whose'] ?? null, ['mine', 'other_server', 'none', 'unknown'], true) ? $f['whose'] : 'none'];
        }
    }
    $out['looked'] = (int) ($j['looked'] ?? 0);
    return $out;
}

function rstWrite(array $s): void
{
    writeAtomic(rstFile(), jsonEncode(['v' => 1, 'connections' => $s['connections'] ?: new stdClass(), 'found' => array_values($s['found']), 'looked' => (int) $s['looked']]), 0600, 0, 0);
}

/** The Kopia container for the targets — also where «Back up offsite» is off or no settings exist (a new server) */
function rstKopia(): array
{
    if (isset($GLOBALS['rs']['target_kopia'])) {
        return $GLOBALS['rs']['target_kopia'];              // tests: a stand-in
    }
    $settings = backupReadSettings(BACKUP_DATA_DIR . '/settings.ini');
    return rsKopia(['kopia' => true] + rsEngine($settings), $settings);
}

/** When a target's last copy went well, and how its last run ended — its own result file, the disk's note beside it */
function rstLastCopy(string $id, array $ctx = []): array
{
    $file = ($ctx['state'] ?? BACKUP_DATA_DIR . '/state') . "/target-$id/result.json";
    $j = is_link($file) ? null : readJson($file);
    $ok = $j !== null && ($j['v'] ?? null) === 1 && ($j['id'] ?? null) === $id;
    $result = $ok && is_string($j['result'] ?? null) && preg_match('/^[a-z_]{1,24}$/D', $j['result']) ? $j['result'] : null;
    $finished = $ok && is_numeric($j['finished'] ?? null) ? (int) $j['finished'] : 0;
    $good = in_array($result, ['ok', 'warnings'], true) ? $finished : 0;
    $disk = targetDiskState($id, $ctx);
    return ['time' => max($good, (int) ($disk['last_copy'] ?? 0)) ?: null, 'result' => $result, 'finished' => $finished ?: null,
            'first_done' => $ok && ($j['first_done'] ?? null) === true];
}

/**
 * The backup targets for his page — state files, the device links and one lsblk only, never a look at a disk, never
 * Kopia: this server's Kopia targets (targets.ini) each with its own last copy, the disks connected for restore only,
 * what his last look found (`found`), and how many disks with the office's label are plugged in that he knows nothing
 * of yet (`unknown`). `kopia`: what the container offers for them (null when nothing here needs it).
 */
function rstState(array $kopia, array $engine, array $settings): array
{
    $mine = rstRead();
    $rows = [];
    $uuids = [];
    foreach (backupReadTargets() as $id => $t) {
        if (($t['mode'] ?? '') !== 'kopia') {
            continue;
        }
        $id = (string) $id;
        $usb = ($t['kind'] ?? '') === 'usb';
        $uuid = $usb ? (string) ($t['fs_uuid'] ?? '') : '';
        $uuids[$uuid] = true;
        $rows[] = ['key' => $id, 'id' => $id, 'name' => (string) $t['name'], 'kind' => (string) ($t['kind'] ?? ''), 'own' => true, 'ok' => (bool) $t['ok'],
                   'present' => $usb ? targetPartition($uuid) !== null : null, 'server' => null, 'connected' => null, 'last' => rstLastCopy($id), 'newest' => null];
    }
    foreach ($mine['connections'] as $id => $c) {
        $uuids[$c['fs_uuid']] = true;
        $rows[] = ['key' => "ro-$id", 'id' => (string) $id, 'name' => $c['name'] !== '' ? $c['name'] : $c['label'], 'kind' => 'usb', 'own' => false, 'ok' => true,
                   'present' => targetPartition($c['fs_uuid']) !== null, 'server' => $c['server_name'], 'connected' => $c['connected'], 'last' => null,
                   'newest' => $c['newest'] ?: null, 'label' => $c['label'], 'fs_uuid' => $c['fs_uuid']];
    }
    $plugged = rstPlugged();
    $found = array_values(array_filter($mine['found'], fn ($f) => !isset($uuids[$f['fs_uuid']]) && isset($plugged[$f['fs_uuid']])));
    $unknown = count(array_diff_key($plugged, $uuids, array_column($found, 'fs_uuid', 'fs_uuid')));
    $k = null;
    if ($rows || $found || $unknown) {
        $kk = $kopia['enabled'] ? $kopia : rsKopia(['kopia' => true] + $engine, $settings);
        $k = ['container' => $kk['container'], 'running' => $kk['running'], 'docker' => $kk['docker'] ?? null, 'restore' => !empty($kk['restore']),
              'mapping' => isset($kk['targets']) ? ['slave' => $kk['targets']['slave'], 'ok' => $kk['targets']['ok']] : null,
              'want' => ['host' => TARGET_ROOT, 'target' => TARGET_INSIDE]];
    }
    return ['rows' => $rows, 'found' => $found, 'unknown' => $unknown, 'looked' => $mine['looked'] ?: null, 'kopia' => $k];
}

/** The USB disks plugged in that carry the office's label, by filesystem UUID — one lsblk, never a look at a disk */
function rstPlugged(): array
{
    $plugged = [];
    foreach (targetUsbDisks() as $d) {
        foreach ($d['parts'] as $p) {
            if ($p['fstype'] === 'xfs' && preg_match(TARGET_LABEL_RE, $p['label'])) {
                $plugged[$p['uuid']] = true;
            }
        }
    }
    return $plugged;
}

/**
 * «Look for backup disks» (a click): the USB disks that carry the office's mark, each with whose it is — kept in his
 * note for the page. A disk is mounted read-only without a log replay for the look; nothing on it changes.
 */
function rstLook(): array
{
    $found = [];
    foreach (targetLookDisks($GLOBALS['rs']['target_ctx'] ?? []) as $d) {
        $m = $d['marker'];
        $found[] = ['fs_uuid' => $d['fs_uuid'], 'label' => $d['label'], 'model' => $d['model'], 'size' => $d['size'], 'id' => $m['id'] ?? null, 'mode' => $m['mode'] ?? null,
                    'server_name' => $m['server_name'] ?? '', 'created' => $m['created'] ?? '', 'whose' => $d['whose']];
    }
    $s = rstRead();
    $s['found'] = $found;
    $s['looked'] = time();
    rstWrite($s);
    logLine('Mr. Restori: looked for backup disks - ' . count($found) . ' with the office\'s label');
    return ['ok' => true, 'found' => count($found)];
}

/**
 * Whom a request's `target` names: this server's Kopia target (its id) or a disk connected for restore only (ro-<id>) —
 * the Kopia container, the target's config argument, its own cache, the repository it must open.
 */
function rstCtx(string $key): array
{
    if (!preg_match('/^(ro-)?([0-9a-f]{8})$/D', $key, $m)) {
        throw new Problem('target_unknown');
    }
    $ro = $m[1] !== '';
    $id = $m[2];
    if ($ro) {
        $c = rstRead()['connections'][$id] ?? throw new Problem('target_unknown');
        $t = ['name' => $c['name'] !== '' ? $c['name'] : $c['label'], 'kind' => 'usb', 'fs_uuid' => $c['fs_uuid'], 'repo' => $c['repo'], 'config' => targetKopiaConfig($id, true)];
    } else {
        $t = backupReadTargets($GLOBALS['rs']['targets_file'] ?? null)[$id] ?? null;
        if ($t === null || !$t['ok'] || ($t['mode'] ?? '') !== 'kopia') {
            throw new Problem('target_unknown');
        }
    }
    $k = rstKopia();
    if (!$k['container'] || !$k['running']) {
        throw new Problem($k['container'] ? 'restore_kopia_stopped' : 'restore_kopia_none', ['name' => (string) $k['container']]);
    }
    return ['target' => $key, 'tid' => $id, 'ro' => $ro, 'name' => (string) $t['name'], 'kind' => (string) $t['kind'], 'repo' => (string) $t['repo'],
            'usb' => $t['kind'] === 'usb' ? (string) $t['fs_uuid'] : null, 'cfg_file' => (string) $t['config'], 'cfg' => ['--config-file=' . $t['config']],
            'env' => targetKopiaEnv($id, $ro), 'root' => null, 'enabled' => true] + $k;
}

/**
 * A target made ready to be read, for as long as it is held open (rstClose()): its lock shared (never beside a backup
 * that writes there), a USB disk plugged in and mounted read-only by the office when it isn't mounted, its marker seen
 * from INSIDE the container (never Kopia looking at the RAM folder underneath), and the uniqueIDHex guard — Kopia
 * asked through this config file which repository it opens: the recorded one, and for a restore-only connection
 * read-only. Counted per process: the first open does the work, the last close lets go.
 */
function rstOpen(array $k): void
{
    $id = (string) $k['tid'];
    $held = &$GLOBALS['rs']['target_open'][$id];
    if (is_array($held)) {
        $held['n']++;
        return;
    }
    $ctx = $GLOBALS['rs']['target_ctx'] ?? [];
    $docker = $GLOBALS['rs']['docker'] ?? 'docker';
    $lock = targetBusyShare($id, $ctx) ?? throw new Problem('restore_target_busy', ['name' => (string) $k['name']]);
    try {
        if ($k['usb'] !== null) {
            $map = $k['targets'] ?? null;
            if (!is_array($map) || !$map['slave']) {
                throw new Problem('restore_target_mapping', ['host' => TARGET_ROOT, 'target' => TARGET_INSIDE, 'name' => (string) $k['container']]);
            }
            $mount = targetMount($id, (string) $k['usb'], true, $ctx);           // not plugged in, mounted elsewhere, not mountable: its own Problem
            $marker = targetMarkerRead($mount);
            if ($marker === null || $marker['id'] !== $id) {
                throw new Problem('restore_target_no_marker');
            }
            if (!targetSeenInside((string) $k['container'], $id, $map['target'], $docker)) {
                throw new Problem('restore_target_not_visible', ['host' => TARGET_ROOT, 'target' => $map['target'], 'name' => (string) $k['container']]);
            }
        }
        $st = targetKopiaStatus($docker, (string) $k['container'], $k['cfg'], $k['env'], rsKopiaUid((string) $k['container'], $k['cfg_file']));
        if ($st === null) {
            throw new Problem('restore_target_not_connected', ['name' => (string) $k['name']]);
        }
        $path = $k['usb'] !== null ? ($k['targets']['target'] ?? '') . "/$id/" . TARGET_REPO_DIR : null;
        if ($st['repo'] !== $k['repo'] || ($k['ro'] && !$st['readonly']) || ($path !== null && $st['path'] !== $path)) {
            logLine("Mr. Restori: target $id - its config file opens repository {$st['repo']}" . ($st['readonly'] ? ' (read-only)' : '') . ", recorded {$k['repo']} - not read");
            throw new Problem('restore_target_wrong_repo', ['name' => (string) $k['name']]);
        }
    } catch (Throwable $e) {
        targetBusyShareFree($lock, $id, $ctx);
        unset($GLOBALS['rs']['target_open'][$id]);
        throw $e;
    }
    $held = ['n' => 1, 'lock' => $lock];
}

/** ... and let go: the last one frees the lock; a disk a reader mounted read-only is unmounted when nobody else reads it */
function rstClose(array $k): void
{
    $id = (string) $k['tid'];
    $held = $GLOBALS['rs']['target_open'][$id] ?? null;
    if (!is_array($held)) {
        return;
    }
    if ($held['n'] > 1) {
        $GLOBALS['rs']['target_open'][$id]['n']--;
        return;
    }
    unset($GLOBALS['rs']['target_open'][$id]);
    targetBusyShareFree($held['lock'], $id, $GLOBALS['rs']['target_ctx'] ?? []);
}

/** Runs $fn with the request's Kopia context ready: «main» as it is, a backup target held open meanwhile */
function rstWith(array $k, callable $fn): mixed
{
    if (!isset($k['target'])) {
        return $fn();
    }
    rstOpen($k);
    try {
        return $fn();
    } finally {
        rstClose($k);
    }
}

/**
 * Everything a target's repository holds, asked of the repository itself: one row per source (user@host:/path) with
 * what it is by its shape — <root>/.apps/<id> an app's own source, <root>/.vms/<id> a VM's, the one tagged uso-place
 * the backup place, _flash the flash, anything else <root>/<name> a share (or a source someone else made) —, how many
 * snapshots, the newest complete one. Kept for two minutes per target ($fresh asks anew).
 *
 * @return list<array{origin: string, from: string, path: string, root: string, source: string, kind: string, snaps: int, last: ?int, bytes: ?int}>
 */
function rstSourceRows(array $k, bool $fresh = false): array
{
    $memo = &$GLOBALS['rs']['target_rows'][(string) $k['target']];
    if (!$fresh && is_array($memo) && hrtime(true) / 1e9 - $memo[0] < 120) {
        return $memo[1];
    }
    $rows = rstWith($k, function () use ($k): array {
        $uid = rsKopiaUid((string) $k['container'], $k['cfg_file']);
        [$exit, $out, $err] = rsKopiaRun($k, $uid, ['--no-progress', 'snapshot', 'list', '--all', '--json'], 300);
        if ($exit !== 0) {
            throw new Problem('restore_kopia_list', ['detail' => mb_substr(trim($err), 0, 300)]);
        }
        return rstSourcesParse($out);
    });
    $memo = [hrtime(true) / 1e9, $rows];
    return $rows;
}

/** `snapshot list --all --json` as rows per source — only what has Kopia's shape (names, an absolute path without . or ..) */
function rstSourcesParse(string $json): array
{
    $by = [];
    foreach ((array) json_decode($json, true) as $s) {
        $src = is_array($s) && is_array($s['source'] ?? null) ? $s['source'] : null;
        $user = $src['userName'] ?? null;
        $host = $src['host'] ?? null;
        $path = $src['path'] ?? null;
        if (!is_string($user) || !is_string($host) || !is_string($path) || !preg_match('/^[A-Za-z0-9._-]{1,64}$/D', $user) || !preg_match('/^[A-Za-z0-9._-]{1,64}$/D', $host)
            || !preg_match('#^(/[^/\x00-\x1f\x7f]{1,255}){2,12}$#D', $path) || strlen($path) > 900 || array_intersect(explode('/', $path), ['.', '..'])) {
            continue;
        }
        $origin = "$user@$host:$path";
        if (preg_match('#^(.*)/(\.apps|\.vms)/([^/]+)$#D', $path, $m) && $m[1] !== '') {
            [$root, $source, $kind] = [$m[1], "$m[2]/$m[3]", $m[2] === '.apps' ? 'app' : 'vm'];
        } else {
            [$root, $source, $kind] = [dirname($path), basename($path), basename($path) === '_flash' ? 'flash' : 'share'];
        }
        $by[$origin] ??= ['origin' => $origin, 'from' => "$user@$host", 'path' => $path, 'root' => $root, 'source' => $source, 'kind' => $kind, 'snaps' => 0, 'last' => null, 'bytes' => null];
        $by[$origin]['snaps']++;
        if (is_array($s['tags'] ?? null) && ($s['tags']['tag:uso-place'] ?? null) === '1' && $kind === 'share') {
            $by[$origin]['kind'] = 'place';
        }
        $t = (int) (strtotime((string) ($s['startTime'] ?? '')) ?: 0);
        if (($s['incompleteReason'] ?? '') === '' && $t > (int) $by[$origin]['last']) {
            $by[$origin]['last'] = $t;
            $size = $s['rootEntry']['summ']['size'] ?? $s['stats']['totalSize'] ?? null;
            $by[$origin]['bytes'] = is_int($size) ? $size : null;
        }
    }
    $rows = array_values($by);
    $order = ['place' => 0, 'share' => 1, 'app' => 2, 'vm' => 3, 'flash' => 4];
    usort($rows, fn ($a, $b) => [$a['from'], $order[$a['kind']], $a['source']] <=> [$b['from'], $order[$b['kind']], $b['source']]);
    return $rows;
}

/** One source of a target by its origin, exactly as the target lists it — nothing else is ever asked of Kopia */
function rstSource(array $k, string $origin): array
{
    foreach ([false, true] as $fresh) {
        foreach (rstSourceRows($k, $fresh) as $row) {
            if ($row['origin'] === $origin) {
                return $row;
            }
        }
    }
    throw new Problem('unknown_target', ['target' => mb_substr($origin, 0, 120)]);
}

/** The page's list of a target (a click; Kopia answers in seconds): its sources grouped by who made them */
function rstSources(string $key): array
{
    $k = rstCtx($key);
    $rows = rstSourceRows($k, true);
    $newest = max([0, ...array_map(fn ($r) => (int) $r['last'], $rows)]);          // an empty repository: no rows
    if ($k['ro'] && $newest > 0) {
        $s = rstRead();
        if (isset($s['connections'][$k['tid']]) && $s['connections'][$k['tid']]['newest'] !== $newest) {
            $s['connections'][$k['tid']]['newest'] = $newest;
            rstWrite($s);
        }
    }
    return ['ok' => true, 'target' => $key, 'sources' => array_slice($rows, 0, 500), 'more' => max(0, count($rows) - 500), 'newest' => $newest ?: null,
            'place' => (bool) array_filter($rows, fn ($r) => $r['kind'] === 'place'), 'restore' => !empty($k['restore'])];
}

/** What a plan of a target's snapshot says of where it comes from (nothing for «main») */
function rstPlanTarget(array $k): array
{
    return isset($k['target']) ? ['target' => (string) $k['target'], 'target_name' => (string) $k['name'], 'from' => (string) ($k['ident'] ?? ''), 'origin' => (string) ($k['origin'] ?? '')] : [];
}

/** ... and what its Kopia step carries: only the target's key — the job asks who that is again (rsDoKopia()) */
function rstStepTarget(array $k): array
{
    return isset($k['target']) ? ['target' => (string) $k['target'], 'target_name' => (string) $k['name']] : [];
}

/**
 * «Connect for restore…»: a USB disk with the office's marker, Kopia mode, connected READ-ONLY with the password of
 * its recovery sheet — see the head of this file. Refused for this server's own target (it is listed already).
 * Nothing on the disk changes; nothing reaches targets.ini.
 */
function rstConnect(array $r, ?string $inbox = null): array
{
    $secret = targetSecretTake($r['secret_ref'] ?? null, $inbox ?? officeInboxDir());
    $password = (string) ($secret['password'] ?? '');
    unset($secret);
    $ctx = $GLOBALS['rs']['target_ctx'] ?? [];
    $docker = $GLOBALS['rs']['docker'] ?? 'docker';
    $lock = null;
    $id = '';
    try {
        if (preg_match('/[\x00-\x1f\x7f]/', $password) || $password === '' || strlen($password) > 1024) {
            throw new Problem('restore_target_password');
        }
        $uuid = textField($r, 'disk');
        $disk = array_values(array_filter(targetLookDisks($ctx), fn ($d) => $d['fs_uuid'] === $uuid))[0] ?? throw new Problem('target_absent');
        $marker = $disk['marker'] ?? throw new Problem('restore_target_no_marker');
        if ($marker['mode'] !== 'kopia') {
            throw new Problem('restore_target_mode');
        }
        $id = $marker['id'];
        $own = backupReadTargets($GLOBALS['rs']['targets_file'] ?? null)[$id] ?? null;
        if ($own !== null && ($own['fs_uuid'] ?? '') === $uuid && $disk['whose'] === 'mine') {
            throw new Problem('restore_target_own');
        }
        $k = rstKopia();
        if (!$k['container'] || !$k['running']) {
            throw new Problem($k['container'] ? 'restore_kopia_stopped' : 'restore_kopia_none', ['name' => (string) $k['container']]);
        }
        $map = $k['targets'] ?? null;
        if (!is_array($map) || !$map['slave'] || !is_string($k['config'] ?? null)) {
            throw new Problem('restore_target_mapping', ['host' => TARGET_ROOT, 'target' => TARGET_INSIDE, 'name' => (string) $k['container']]);
        }
        $cfgFile = targetKopiaConfig($id, true);
        $cfg = ['--config-file=' . $cfgFile];
        $env = targetKopiaEnv($id, true);
        $lock = targetBusyShare($id, $ctx) ?? throw new Problem('restore_target_busy', ['name' => $disk['label']]);
        $mount = targetMount($id, $uuid, true, $ctx);
        clearstatcache(true, "$mount/" . TARGET_REPO_DIR);
        if (!is_dir("$mount/" . TARGET_REPO_DIR) || is_link("$mount/" . TARGET_REPO_DIR)) {
            throw new Problem('restore_target_no_repo');
        }
        if (!targetSeenInside((string) $k['container'], $id, $map['target'], $docker)) {
            throw new Problem('restore_target_not_visible', ['host' => TARGET_ROOT, 'target' => $map['target'], 'name' => (string) $k['container']]);
        }
        // a connection of his own an earlier try left: gone first (its config file by name, its own cache - nobody else's)
        houseDocker(['exec', ...$env, (string) $k['container'], 'kopia', ...$cfg, 'repository', 'disconnect'], 60, $docker);
        $path = $map['target'] . "/$id/" . TARGET_REPO_DIR;
        [$exit, $said] = targetKopiaConnect($docker, (string) $k['container'], $env,
            ['connect', 'filesystem', "--path=$path", '--readonly', '--persist-credentials', $cfg[0], "--cache-directory=/cache/uso-ro-$id"], $password);
        logLine("Mr. Restori: target $id (the disk {$disk['label']}) - Kopia connected read-only for restore, exit $exit");
        if ($exit !== 0) {
            throw new Problem('restore_target_connect', ['output' => mb_substr($said, -600)]);
        }
        $st = targetKopiaStatus($docker, (string) $k['container'], $cfg, $env);
        if ($st === null || !$st['readonly'] || $st['path'] !== $path || ($marker['repo'] !== null && $st['repo'] !== $marker['repo'])) {
            houseDocker(['exec', ...$env, (string) $k['container'], 'kopia', ...$cfg, 'repository', 'disconnect'], 60, $docker);
            logLine("Mr. Restori: target $id - Kopia opened " . ($st !== null ? "repository {$st['repo']}" : 'no repository it could name') . ', not read-only or not the one the disk names - disconnected');
            throw new Problem('restore_target_wrong_repo', ['name' => $disk['label']]);
        }
        $s = rstRead();
        $s['connections'][$id] = ['id' => $id, 'fs_uuid' => $uuid, 'repo' => $st['repo'], 'name' => '', 'server_name' => $marker['server_name'], 'server_id' => $marker['server_id'],
                                  'label' => $disk['label'], 'created' => $marker['created'], 'client' => (string) $st['client'], 'connected' => time(), 'newest' => 0];
        rstWrite($s);
        unset($GLOBALS['rs']['target_rows']["ro-$id"]);
        return ['ok' => true, 'target' => "ro-$id"];
    } finally {
        $password = '';
        if ($lock !== null) {
            targetBusyShareFree($lock, $id, $ctx);
        }
    }
}

/** «Disconnect»: his read-only connection gone — Kopia's config file of it, its kept password, its cache; the disk untouched */
function rstDisconnect(string $key): array
{
    if (!preg_match('/^ro-([0-9a-f]{8})$/D', $key, $m)) {
        throw new Problem('target_unknown');
    }
    $id = $m[1];
    $s = rstRead();
    if (!isset($s['connections'][$id])) {
        throw new Problem('target_unknown');
    }
    if (isset($GLOBALS['rs']['target_open'][$id]) || (rsRunningJob() !== null && rstJobUses($key))) {
        throw new Problem('restore_target_busy', ['name' => $s['connections'][$id]['label']]);
    }
    $k = rstKopia();
    $docker = $GLOBALS['rs']['docker'] ?? 'docker';
    $gone = false;
    if ($k['container'] && $k['running']) {
        $cfg = ['--config-file=' . targetKopiaConfig($id, true)];           // his own uso-ro config by name - never a request's, never the engine's
        $env = targetKopiaEnv($id, true);
        [$exit] = houseDocker(['exec', ...$env, (string) $k['container'], 'kopia', ...$cfg, 'repository', 'disconnect'], 60, $docker);
        $gone = $exit === 0;
    }
    // the container away, or Kopia said no: its files by their exact names in Kopia's config folder (never a link)
    if (!$gone && is_string($k['config'] ?? null)) {
        foreach (['', '.kopia-password', '.mlock'] as $ext) {
            $f = rtrim($k['config'], '/') . "/uso-ro-$id.config$ext";
            clearstatcache(true, $f);
            if (is_file($f) && !is_link($f)) {
                @unlink($f);
            }
        }
    }
    unset($s['connections'][$id], $GLOBALS['rs']['target_rows'][$key]);
    rstWrite($s);
    logLine("Mr. Restori: target $id - the read-only connection for restore removed");
    return ['ok' => true];
}

/** Whether the restore going on reads this target (its journal's steps) */
function rstJobUses(string $key): bool
{
    $run = rsRunningJob();
    $j = $run !== null ? rsJournal((string) ($run['id'] ?? '')) : null;
    foreach ((array) ($j['steps'] ?? []) as $st) {
        if (($st['target'] ?? null) === $key) {
            return true;
        }
    }
    return false;
}

/**
 * «Take this disk over…»: the user's explicit word (`confirm`), the disk's password — then targetAdopt() (see there):
 * this server writes to it from now on, the old one no more. His read-only connection of it goes with it.
 */
function rstAdopt(array $r, ?string $inbox = null): array
{
    $secret = targetSecretTake($r['secret_ref'] ?? null, $inbox ?? officeInboxDir());
    $password = (string) ($secret['password'] ?? '');
    unset($secret);
    $ctx = $GLOBALS['rs']['target_ctx'] ?? [];
    try {
        if (!boolField($r, 'confirm')) {
            throw new Problem('restore_target_adopt_confirm');
        }
        if (preg_match('/[\x00-\x1f\x7f]/', $password) || $password === '' || strlen($password) > 1024) {
            throw new Problem('restore_target_password');
        }
        $uuid = textField($r, 'disk');
        $disk = array_values(array_filter(targetLookDisks($ctx), fn ($d) => $d['fs_uuid'] === $uuid))[0] ?? throw new Problem('target_absent');
        $marker = $disk['marker'] ?? throw new Problem('target_adopt_no_marker');
        $id = $marker['id'];
        $own = backupReadTargets($GLOBALS['rs']['targets_file'] ?? null)[$id] ?? null;
        if ($own !== null && $own['ok'] && ($own['fs_uuid'] ?? '') === $uuid && $disk['whose'] === 'mine') {
            throw new Problem('restore_target_own');
        }
        if (backupLockHolder() !== null) {
            throw new Problem('restore_target_backup_busy');
        }
        if (isset($GLOBALS['rs']['target_open'][$id]) || (rsRunningJob() !== null && rstJobUses("ro-$id"))) {
            throw new Problem('restore_target_busy', ['name' => $disk['label']]);
        }
        $k = rstKopia();
        if (!$k['container'] || !$k['running']) {
            throw new Problem($k['container'] ? 'restore_kopia_stopped' : 'restore_kopia_none', ['name' => (string) $k['container']]);
        }
        $name = trim(optText($r, 'name')) ?: 'USB ' . $disk['label'];
        $done = targetAdopt($disk, $password, $name, $k, $ctx + ['docker' => $GLOBALS['rs']['docker'] ?? 'docker'] + (isset($GLOBALS['rs']['targets_file']) ? ['targets_file' => $GLOBALS['rs']['targets_file']] : []));
    } finally {
        $password = '';
    }
    if (isset(rstRead()['connections'][$done['id']])) {
        rstDisconnect('ro-' . $done['id']);
    }
    $s = rstRead();
    $s['found'] = array_values(array_filter($s['found'], fn ($f) => $f['fs_uuid'] !== $uuid));
    rstWrite($s);
    return ['ok' => true, 'target' => $done['id'], 'name' => $done['name'], 'from' => $done['from'], 'owner_set' => $done['owner_set']];
}

/**
 * The backup places fetched from a target (step 2 of the new-server path): his finished Kopia restores of a target's
 * place source, each still lying in the restore folder as <id>-place-<time>, in the office's shape (apps/, vms/ or
 * server/run.json in its backup folder). rspPlaceSnaps()'s shape, newest moment first; `top` is the fetched folder.
 *
 * @return list<array{id: string, target: string, name: string, time: int, path: string, top: string}>
 */
function rsTargetPlaces(): array
{
    $out = [];
    foreach (rsJournals() as $r) {
        $t = $r['target'];
        if ($r['kind'] !== 'kopia' || !in_array($r['result'], ['ok', 'warnings'], true) || ($t['place'] ?? null) !== true || !is_string($t['target'] ?? null)
            || in_array($r['putback']['result'] ?? '', ['ok', 'warnings'], true)) {
            continue;
        }
        $host = (string) (rsJournal($r['id'])['steps'][0]['host'] ?? '');
        if ($host === '' || !rsCleanPath($host) || !preg_match('#/[0-9a-f]{8}-place-[0-9A-Za-z_-]{1,40}$#D', $host) || is_link($host) || !is_dir($host)) {
            continue;
        }
        foreach ([BACKUP_DESK_DIR, 'unraid-backup'] as $sub) {
            $dir = "$host/$sub";
            if (!is_link($dir) && (is_dir("$dir/apps") || is_dir("$dir/vms") || is_file("$dir/server/run.json"))) {
                $out[] = ['id' => 'target:' . $r['id'], 'target' => $t['target'], 'name' => (string) ($t['target_name'] ?? $t['target']), 'time' => (int) ($t['time'] ?? 0),
                          'path' => $dir, 'top' => $host];
                break;
            }
        }
    }
    usort($out, fn ($a, $b) => $b['time'] <=> $a['time']);
    return $out;
}

/**
 * Another server's word: a path in a backup place pulled from a partner, or in one fetched from a backup target — its
 * compose files, VM definitions, device nodes and set-uid bits are treated as a partner's are (reviews 1.72.0 H3,
 * 1.81.0 M2/N1)
 */
function rsForeignPath(string $path): bool
{
    if (str_starts_with($path, rspMountRoot() . '/')) {
        return true;
    }
    foreach (rsTargetPlaces() as $p) {
        if (str_starts_with($path, $p['top'] . '/')) {
            return true;
        }
    }
    return false;
}
