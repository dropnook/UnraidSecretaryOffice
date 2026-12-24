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

/** For how long a target stays open after a page's request (the next click finds it mounted and checked) — seconds */
const RST_KEEP = 45;
const RST_SWEEP_EVERY = 10;    // seconds between two looks for a disk mounted for reading that nobody reads (rstSweep())
const RST_JOB_WAIT = 10;       // seconds a restore job waits for a target's lock the agent holds alone for a moment (it lets the disk go: rstOpen())
const RST_SWEEP_KOPIA = 60;    // ... and between two looks into the Kopia container for a reader of such a disk of Kopia's (docker top)
const RST_PLUG_EVERY = 3;      // seconds between two looks at his disks' device links and mounts (rstPlugTick())

/** His own note of the targets: {v: 1, connections: {<id>: {…}}, found: [...], places: [...], looked} — root only */
function rstFile(): string
{
    return rsData() . '/targets.json';
}

/** @return array{connections: array<string, array>, found: list<array>, places: list<array>, looked: int} */
function rstRead(): array
{
    $file = rstFile();
    $j = is_link($file) ? null : readJson($file);
    $out = ['connections' => [], 'found' => [], 'places' => [], 'looked' => 0];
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
                'server_name' => $text($f['server_name'] ?? null), 'created' => $text($f['created'] ?? null), 'target_name' => $text($f['target_name'] ?? null),
                'whose' => in_array($f['whose'] ?? null, ['mine', 'other_server', 'none', 'unknown'], true) ? $f['whose'] : 'none',
                'keep' => is_array($f['keep'] ?? null) && array_is_list($f['keep']) && count($f['keep']) === 4 && !array_filter($f['keep'], fn ($n) => !is_int($n) || $n < 0 || $n > 999) ? $f['keep'] : null];
        }
    }
    // the backup places fetched from a target (review piece 3, S3): noted here, never derived from the journal list
    foreach ((array) ($j['places'] ?? []) as $pl) {
        if (is_array($pl) && is_string($pl['top'] ?? null) && rsCleanPath($pl['top']) && preg_match('#/[0-9a-f]{8}-place-[0-9A-Za-z_-]{1,40}$#D', $pl['top'])
            && is_string($pl['target'] ?? null) && preg_match('/^(ro-)?[0-9a-f]{8}$/D', $pl['target'])
            && is_string($pl['from'] ?? null) && preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}@[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/D', $pl['from'])) {
            $out['places'][] = ['top' => $pl['top'], 'target' => $pl['target'], 'name' => $text($pl['name'] ?? null), 'from' => $pl['from'], 'server' => $text($pl['server'] ?? null),
                                'time' => (int) ($pl['time'] ?? 0), 'fetched' => (int) ($pl['fetched'] ?? 0)];
        }
    }
    $out['looked'] = (int) ($j['looked'] ?? 0);
    return $out;
}

function rstWrite(array $s): void
{
    writeAtomic(rstFile(), jsonEncode(['v' => 1, 'connections' => $s['connections'] ?: new stdClass(), 'found' => array_values($s['found']),
        'places' => array_values($s['places'] ?? []), 'looked' => (int) $s['looked']]), 0600, 0, 0);
}

/** His note changed as one step — read, changed, written under a lock of its own (the agent and a restore job both write it) */
function rstChange(callable $fn): void
{
    $dir = rsData();
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }
    $h = is_link("$dir/targets.lock") ? false : @fopen("$dir/targets.lock", 'ce');        // close-on-exec: never a child's
    if ($h !== false) {
        flock($h, LOCK_EX);
    }
    try {
        $s = rstRead();
        $fn($s);
        rstWrite($s);
    } finally {
        if ($h !== false) {
            flock($h, LOCK_UN);
            fclose($h);
        }
    }
}

/** The Kopia container for the targets — also where «Back up offsite» is off or no settings exist (a new server) */
function rstKopia(): array
{
    if (isset($GLOBALS['rs']['target_kopia'])) {
        return $GLOBALS['rs']['target_kopia'];              // tests: a stand-in
    }
    $settings = backupReadSettings(BACKUP_DATA_DIR . '/settings.ini');
    $engine = ['kopia' => true] + rsEngine($settings);
    $k = rsKopia($engine, $settings);
    if (!$k['container'] || !$k['running']) {
        houseContainersKnown(true);                         // before «no Kopia» is said: the list may be 20 s old, the container installed since
        $k = rsKopia($engine, $settings);
    }
    return $k;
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
 * of yet (`unknown`, their labels from the device links in `plugged`). `reading` on a row: he has it open or a restore reads it - not to be unplugged now. `kopia`: what the container offers for them (null when nothing here needs it).
 */
function rstState(array $kopia, array $engine, array $settings): array
{
    $mine = rstRead();
    $ctx = $GLOBALS['rs']['target_ctx'] ?? [];
    $rows = [];
    $uuids = [];
    foreach (backupReadTargets($GLOBALS['rs']['targets_file'] ?? null) as $id => $t) {
        if (($t['mode'] ?? '') !== 'kopia') {
            continue;
        }
        $id = (string) $id;
        $usb = ($t['kind'] ?? '') === 'usb';
        $uuid = $usb ? (string) ($t['fs_uuid'] ?? '') : '';
        $uuids[$uuid] = true;
        $rows[] = ['key' => $id, 'id' => $id, 'name' => (string) $t['name'], 'kind' => (string) ($t['kind'] ?? ''), 'own' => true, 'ok' => (bool) $t['ok'],
                   'present' => $usb ? targetPartition($uuid, $ctx) !== null : null, 'server' => null, 'connected' => null, 'last' => rstLastCopy($id), 'newest' => null,
                   // review M3/K2: a USB disk «being read» while the office has it mounted read-only - what Mr. Backupsy says too
                   'reading' => $usb ? targetReadMounted($id, $ctx) : rstReading($id), 'other' => $usb ? targetOtherMark($id, $ctx) : null];        // review W1: its marker names another server
    }
    foreach ($mine['connections'] as $id => $c) {
        $uuids[$c['fs_uuid']] = true;
        $rows[] = ['key' => "ro-$id", 'id' => (string) $id, 'name' => $c['name'] !== '' ? $c['name'] : $c['label'], 'kind' => 'usb', 'own' => false, 'ok' => true,
                   'present' => targetPartition($c['fs_uuid'], $ctx) !== null, 'server' => $c['server_name'], 'connected' => $c['connected'], 'last' => null,
                   'newest' => $c['newest'] ?: null, 'label' => $c['label'], 'fs_uuid' => $c['fs_uuid'], 'reading' => targetReadMounted((string) $id, $ctx)];
    }
    foreach (rsfRows() as $row) {            // disks of plain files (restore-files.php): no Kopia, their states known with nothing mounted
        $uuids[$row['fs_uuid']] = true;
        $rows[] = $row;
    }
    $plugged = targetPluggedLabels($ctx);                // device links only - never lsblk, never a look at a disk (review piece 3, S8)
    $found = array_values(array_filter($mine['found'], fn ($f) => !isset($uuids[$f['fs_uuid']]) && isset($plugged[$f['fs_uuid']])));
    $new = array_values(array_diff_key($plugged, $uuids, array_column($found, 'fs_uuid', 'fs_uuid')));
    sort($new);
    $unknown = count($new);
    $k = null;
    // what the Kopia container offers: asked only where something here needs it (never for disks of plain files alone)
    if (array_filter($rows, fn ($x) => ($x['mode'] ?? 'kopia') !== 'files') || array_filter($found, fn ($f) => $f['mode'] !== 'files') || $unknown) {
        $kk = $kopia['enabled'] ? $kopia : rsKopia(['kopia' => true] + $engine, $settings);
        $k = ['container' => $kk['container'], 'running' => $kk['running'], 'docker' => $kk['docker'] ?? null, 'restore' => !empty($kk['restore']),
              'mapping' => isset($kk['targets']) ? ['slave' => $kk['targets']['slave'], 'ok' => $kk['targets']['ok']] : null,
              'want' => ['host' => TARGET_ROOT, 'target' => TARGET_INSIDE]];
    }
    return ['rows' => $rows, 'found' => $found, 'unknown' => $unknown, 'plugged' => $new, 'looked' => $mine['looked'] ?: null, 'kopia' => $k];
}

/** Whether a target is being read right now: held open here (a page's request, kept for a moment), or by the restore going on */
function rstReading(string $key): bool
{
    $id = substr($key, -8);
    $held = $GLOBALS['rs']['target_open'][$id] ?? null;
    return (is_array($held) && $held['key'] === $key) || (rsRunningJob() !== null && rstJobUses($key));
}

/** 2.0.4: this server's own disk of plain files, a target no more - the retention that comes back with it, [days, weeks, months, copies of each VM] */
function rstKeepWas(?array $m, array $d, array $ctx): ?array
{
    $was = $m !== null && $m['mode'] === 'files' && $d['whose'] === 'mine' ? backupTargetKeepWas((string) $m['id'], $d['fs_uuid'], (string) $m['folder'], $ctx) : null;
    return $was === null ? null : array_map('intval', [...explode(' ', $was['keep']), $was['keep_vms']]);
}

/**
 * «Look for backup disks» (a click): the USB disks that carry the office's mark, each with whose it is — kept in his
 * note for the page. A disk is mounted read-only without a log replay for the look; nothing on it changes.
 */
function rstLook(): array
{
    $ctx = $GLOBALS['rs']['target_ctx'] ?? [];
    $found = [];
    $own = [];
    foreach (backupReadTargets($GLOBALS['rs']['targets_file'] ?? null) as $id => $t) {
        if ($t['ok'] && ($t['kind'] ?? '') === 'usb' && is_string($t['fs_uuid'] ?? null) && $t['fs_uuid'] !== '') {
            $own[strtolower($t['fs_uuid'])] = [(string) $id, $t];
        }
    }
    foreach (targetLookDisks($ctx) as $d) {
        $m = $d['marker'];
        // review M1: this server's own target among them - what its marker says noted for both desks at once (a foreign mark shown in its
        // row with «Take over as this server's…», never only after «States…» → «Read again» or the next backup run)
        if (isset($own[strtolower($d['fs_uuid'])])) {
            [$id, $t] = $own[strtolower($d['fs_uuid'])];
            $mode = (string) ($t['mode'] ?? '');
            $same = $m !== null && $m['id'] === $id && $m['mode'] === $mode && ($mode !== 'files' || $m['folder'] === (string) ($t['folder'] ?? ''));
            // round 4 (review Z1): a disk that did not answer (or could not be mounted for the look) says nothing of its marker - the note stays as it was
            $whose = $m === null ? (($d['seen'] ?? true) ? 'no_marker' : '') : (!$same ? 'wrong_disk' : ($d['whose'] === 'other_server' ? 'other_server' : ($d['whose'] === 'mine' ? 'mine' : '')));
            $whose === '' || targetMarkerWordWrite($id, $whose, $whose === 'other_server' ? $m['server_name'] : '', $ctx);
        }
        $found[] = ['fs_uuid' => $d['fs_uuid'], 'label' => $d['label'], 'model' => $d['model'], 'size' => $d['size'], 'id' => $m['id'] ?? null, 'mode' => $m['mode'] ?? null,
                    'server_name' => $m['server_name'] ?? '', 'created' => $m['created'] ?? '', 'target_name' => $m['target_name'] ?? '', 'whose' => $d['whose'],
                    'keep' => rstKeepWas($m, $d, $ctx)];
    }
    rstChange(function (array &$s) use ($found): void {
        $s['found'] = $found;
        $s['looked'] = time();
    });
    // round 4 (tester N2): a disk of plain files of his own (this server's target, one connected for restore) that the look saw with its very
    // marker - its states read anew as by «States…» → «Read again», so that his row's «newest state» is the disk's, not that of his last
    // reading (another server may have written since). Busy (a backup run), asleep, not answering: his last reading stays, as it says
    $seen = [];
    foreach ($found as $f) {
        $seen[strtolower($f['fs_uuid'])] = $f['mode'] === 'files' ? $f['id'] : null;
    }
    foreach (rsfKeys() as $key => $k) {
        if (($seen[strtolower((string) $k['usb'])] ?? null) === $k['tid']) {
            try {
                rsfLook((string) $key);
            } catch (Problem $p) {
                logLine("Mr. Restori: target {$k['tid']} - its states not read anew after the look ({$p->key})");
            } finally {
                rsfReleaseAll();
            }
        }
    }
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
        $t = ['name' => $c['name'] !== '' ? $c['name'] : $c['label'], 'kind' => 'usb', 'fs_uuid' => $c['fs_uuid'], 'repo' => $c['repo']];
    } else {
        $t = backupReadTargets($GLOBALS['rs']['targets_file'] ?? null)[$id] ?? null;
        if ($t === null || !$t['ok'] || ($t['mode'] ?? '') !== 'kopia' || ($t['config'] ?? '') !== targetKopiaConfig($id)) {
            throw new Problem('target_unknown');
        }
    }
    $a = targetKopiaArgs($id, $ro);                 // the config argument and the cache: one value, never one without the other
    $k = rstKopia();
    if (!$k['container'] || !$k['running']) {
        throw new Problem($k['container'] ? 'restore_kopia_stopped' : 'restore_kopia_none', ['name' => (string) $k['container']]);
    }
    return ['target' => $key, 'tid' => $id, 'ro' => $ro, 'name' => (string) $t['name'], 'kind' => (string) $t['kind'], 'repo' => (string) $t['repo'],
            'usb' => $t['kind'] === 'usb' ? (string) $t['fs_uuid'] : null, 'cfg_file' => (string) $a['file'], 'cfg' => $a['cfg'], 'env' => $a['env'],
            'root' => null, 'enabled' => true] + $k;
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
    $ctx = $GLOBALS['rs']['target_ctx'] ?? [];
    $held = $GLOBALS['rs']['target_open'][$id] ?? null;
    if (is_array($held)) {
        // open already (this request's, or kept from the last one): the same connection, and its disk still the one mounted
        if ($held['key'] === $k['target'] && ($k['usb'] === null || targetMountSource(targetMountPoint($id, $ctx), $ctx) === targetPartition((string) $k['usb'], $ctx))) {
            $GLOBALS['rs']['target_open'][$id]['n']++;
            $GLOBALS['rs']['target_open'][$id]['idle'] = null;
            return;
        }
        if ($held['n'] > 0) {
            throw new Problem('restore_target_busy', ['name' => (string) $k['name']]);
        }
        rstDrop($id);                                      // kept, but the disk went or another connection asks: anew
    }
    $docker = $GLOBALS['rs']['docker'] ?? 'docker';
    $lock = rstBusyShare($id, $ctx) ?? throw new Problem('restore_target_busy', ['name' => (string) $k['name']]);
    try {
        if (($k['mode'] ?? '') === 'files') {
            // a disk of plain files: no container, no repository - its own checks (restore-files.php), the same lock
            rsfOpenChecks($k, $lock, $ctx);
            $GLOBALS['rs']['target_open'][$id] = ['n' => 1, 'lock' => $lock, 'key' => (string) $k['target'], 'idle' => null];
            return;
        }
        if ($k['usb'] !== null) {
            $map = $k['targets'] ?? null;
            if (!is_array($map) || !$map['slave']) {
                throw new Problem('restore_target_mapping', ['host' => TARGET_ROOT, 'target' => TARGET_INSIDE, 'name' => (string) $k['container']]);
            }
            // read-only, always: a read/write mount nobody holds is put up anew, one in use refuses (review piece 3, S6)
            $mount = targetMountForRead($id, (string) $k['usb'], $lock, $ctx, $why)
                ?? throw new Problem($why === 'hangs' ? 'restore_files_silent' : 'restore_target_busy', ['name' => (string) $k['name']]);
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
        throw $e;
    }
    $GLOBALS['rs']['target_open'][$id] = ['n' => 1, 'lock' => $lock, 'key' => (string) $k['target'], 'idle' => null];
}

/**
 * The target's lock shared for a reader (targetBusyShare()) - in a restore job (`target_wait`, rsJob()) asked again for a few seconds:
 * the agent that kept the disk for the page lets it go when the job starts reading (rstIdleTick()), holding the lock alone for the moment
 * of its unmount; a job asking exactly then never ends on «target busy» for it (round 4, review A1). Anywhere else never waited for.
 *
 * @return resource|null
 */
function rstBusyShare(string $id, array $ctx = [])
{
    $wait = (float) ($GLOBALS['rs']['target_wait'] ?? 0);
    $t0 = hrtime(true) / 1e9;
    while (($h = targetBusyShare($id, $ctx)) === null && hrtime(true) / 1e9 - $t0 < $wait) {
        usleep(200000);
    }
    return $h;
}

/**
 * ... and let go. In the agent (its tick closes what idles, rstIdleTick()) the target stays open for RST_KEEP seconds
 * after the last request - the lock held, the disk mounted read-only: the next click neither mounts nor asks again
 * (review piece 3, S7). Anywhere else (a restore job, a test) the last close frees the lock; a disk a reader mounted
 * read-only is unmounted when nobody else reads it. $kopiaLeft: a Kopia process of his could not be ended - the lock
 * goes, the disk stays mounted (never detached under a Kopia at work).
 */
function rstClose(array $k, bool $kopiaLeft = false): void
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
    if (!$kopiaLeft && (int) ($GLOBALS['rs']['target_keep'] ?? 0) > 0) {
        $GLOBALS['rs']['target_open'][$id]['n'] = 0;
        $GLOBALS['rs']['target_open'][$id]['idle'] = hrtime(true) / 1e9;
        return;
    }
    unset($GLOBALS['rs']['target_open'][$id]);
    targetBusyShareFree($held['lock'], $id, $GLOBALS['rs']['target_ctx'] ?? [], !$kopiaLeft);
}

/** A target kept open that nobody uses right now: let go at once (before a disconnect, a take-over; when its time is up) */
function rstDrop(string $id): void
{
    $held = $GLOBALS['rs']['target_open'][$id] ?? null;
    if (is_array($held) && $held['n'] === 0) {
        unset($GLOBALS['rs']['target_open'][$id]);
        targetBusyShareFree($held['lock'], $id, $GLOBALS['rs']['target_ctx'] ?? []);
    }
}

/**
 * The agent's tick: from here on targets are kept open between requests, and what idled for RST_KEEP seconds is let
 * go - at once when a backup run is going (it takes a target alone at that target's step, never waiting: a kept
 * reader would make it skip the target), and at once when a restore job reads it (review M3: the job is then the last
 * reader and unmounts the disk at its end - kept here, the job's end found it held and left it mounted). Every
 * RST_SWEEP_EVERY seconds rstSweep(). Nothing kept, nothing mounted: nothing looked at but /proc/mounts.
 */
function rstIdleTick(?float $now = null): void
{
    if (!defined('AGENT_LIBRARY_ONLY')) {
        $GLOBALS['rs']['target_keep'] = RST_KEEP;          // the agent itself only: a job, a tool or a test never keeps one
    }
    $now ??= hrtime(true) / 1e9;
    $kept = array_filter((array) ($GLOBALS['rs']['target_open'] ?? []), fn ($held) => $held['n'] === 0);
    if ($kept) {
        $run = ($GLOBALS['rs']['target_backup_runs'] ?? null) ?? backupLockHolder() !== null;          // tests: said
        $job = rsRunningJob() !== null;
        foreach ($kept as $id => $held) {
            if ($run || ($held['idle'] !== null && $now - $held['idle'] >= RST_KEEP) || ($job && rstJobUses((string) $held['key']))) {
                rstDrop((string) $id);
            }
        }
    }
    if ($now >= (float) ($GLOBALS['rs']['sweep_next'] ?? 0.0)) {
        $GLOBALS['rs']['sweep_next'] = $now + RST_SWEEP_EVERY;
        rstSweep();
    }
}

/**
 * A USB disk the office mounted read-only for reading that nobody reads any more: unmounted (review M3). A reader that ended without
 * letting go (a job killed, a reader whose last close found another one still there that then went), or two readers that each left it
 * to the other: the disk stayed mounted - «being read» on both desks, and no way to let it go. Only what no reader of this agent holds,
 * no restore job reads and no backup run is going (it takes the lock alone at its step, never waiting); the lock taken shared and let go
 * like every reader (targetBusyShareFree(): unmounted only when it was the last one, never lazily - round 4, review A2: a disk something
 * outside the lock still stands on stays mounted, said as «being read», and is tried again here; said in the log once). Round 4 (review
 * W3): a disk of Kopia's too - this server's Kopia target on a USB disk, a disk connected for restore only - but only while no Kopia process
 * in the container reads it through its config (a job killed leaves its Kopia going: docker exec hands no signal on), looked at no more
 * often than every RST_SWEEP_KOPIA seconds. true per target unmounted here.
 *
 * @return array<string, bool>
 */
function rstSweep(): array
{
    $ctx = $GLOBALS['rs']['target_ctx'] ?? [];
    $out = [];
    $ids = [];
    foreach (rsfKeys() as $key => $k) {
        $ids[(string) $k['tid']] = [(string) $key, null];
    }
    foreach (backupReadTargets($GLOBALS['rs']['targets_file'] ?? null) as $id => $t) {
        if ($t['ok'] && ($t['kind'] ?? '') === 'usb' && ($t['mode'] ?? '') === 'kopia' && !isset($ids[(string) $id])) {
            $ids[(string) $id] = [(string) $id, [targetKopiaConfig((string) $id), targetKopiaConfig((string) $id, true)]];
        }
    }
    foreach (array_keys(rstRead()['connections']) as $id) {
        $ids[(string) $id] ??= ["ro-$id", [targetKopiaConfig((string) $id), targetKopiaConfig((string) $id, true)]];
    }
    $note = &$GLOBALS['rs']['sweep_said'];
    $note ??= [];
    foreach ($ids as $id => [$key, $cfgs]) {
        if (isset($GLOBALS['rs']['target_open'][$id]) || !targetReadMounted($id, $ctx)) {
            unset($note[$id]);
            continue;
        }
        if ((($GLOBALS['rs']['target_backup_runs'] ?? null) ?? backupLockHolder() !== null) || (rsRunningJob() !== null && (rstJobUses($key) || rstJobUses($id) || rstJobUses("ro-$id")))) {
            continue;
        }
        if ($cfgs !== null && !rstSweepKopiaGone($id, $cfgs)) {
            continue;                                      // a Kopia of a reader still at work there (or not known now): never under it
        }
        $h = targetBusyShare($id, $ctx);
        if ($h === null) {
            continue;                                      // the engine holds it alone right now: its step, not ours
        }
        $out[$id] = targetBusyShareFree($h, $id, $ctx);
        if ($out[$id]) {
            unset($note[$id]);
            logLine("Mr. Restori: target $id - its disk was still mounted read-only with nobody reading it - let go (unmounted)");
        } elseif (!isset($note[$id]) && targetReadMounted($id, $ctx)) {
            $note[$id] = true;
            logLine("Mr. Restori: target $id - its disk is mounted read-only with nobody of the office reading it, but something else still has it open - it stays mounted (said as being read), tried again");
        }
    }
    return $out;
}

/**
 * ... for a disk of Kopia's: no Kopia process in the container works through one of its config files (docker top, never a signal);
 * the container not running: none. Looked at no more often than every RST_SWEEP_KOPIA seconds per target (false meanwhile).
 *
 * @param list<string> $cfgs
 */
function rstSweepKopiaGone(string $id, array $cfgs): bool
{
    $now = hrtime(true) / 1e9;
    $next = &$GLOBALS['rs']['sweep_kopia'][$id];
    if ($now < (float) ($next ?? 0.0)) {
        return false;
    }
    $next = $now + RST_SWEEP_KOPIA;
    if (isset($GLOBALS['rs']['sweep_kopia_gone'])) {
        return ($GLOBALS['rs']['sweep_kopia_gone'])($id, $cfgs);      // tests: said
    }
    $k = rstKopia();
    if (!$k['container'] || !$k['running']) {
        return true;
    }
    foreach ($cfgs as $cfg) {
        if (!targetKopiaEnd($GLOBALS['rs']['docker'] ?? 'docker', (string) $k['container'], $cfg, '', 0)) {
            return false;
        }
    }
    return true;
}

/**
 * His backup disks plugged in or not, mounted for reading or not - device links and /proc/mounts only, no disk looked at: what his
 * page's rows say (`present`, `reading`). Changed since the last tick: his state looked at anew (review K8: «not plugged in» here
 * while Mr. Backupsy, who looks each time, said «plugged in»; and «being read» after the disk was let go). Every RST_PLUG_EVERY
 * seconds; the first look only notes. $h (tests): now, scan, hired. The new state or null.
 */
function rstPlugTick(?array $h = null): ?array
{
    $now = $h['now'] ?? hrtime(true) / 1e9;
    $m = &$GLOBALS['rs']['plug'];
    $m ??= ['next' => 0.0, 'stamp' => null];
    if ($now < $m['next']) {
        return null;
    }
    $m['next'] = $now + RST_PLUG_EVERY;
    $ctx = $GLOBALS['rs']['target_ctx'] ?? [];
    $stamp = [];
    foreach (backupReadTargets($GLOBALS['rs']['targets_file'] ?? null) as $id => $t) {
        if (($t['kind'] ?? '') === 'usb') {
            $stamp[(string) $id] = [targetPartition((string) ($t['fs_uuid'] ?? ''), $ctx) !== null, targetReadMounted((string) $id, $ctx)];
        }
    }
    foreach (rstRead()['connections'] as $id => $c) {
        $stamp["ro-$id"] = [targetPartition($c['fs_uuid'], $ctx) !== null, targetReadMounted((string) $id, $ctx)];
    }
    foreach (rsfConnections() as $id => $c) {
        $stamp["ro-$id"] = [targetPartition($c['fs_uuid'], $ctx) !== null, targetReadMounted((string) $id, $ctx)];
    }
    ksort($stamp);
    $was = $m['stamp'];
    $m['stamp'] = $stamp;
    if ($was === null || $was === $stamp) {
        return null;
    }
    $hired = $h['hired'] ?? fn (): bool => in_array('restore', staffHired($GLOBALS['agentStaffFile'] ?? null), true);
    if (!$hired() || !is_file($h['state_file'] ?? deskFile('restore'))) {
        return null;
    }
    return ($h['scan'] ?? 'rsScan')();
}

/** Every target kept open that nobody uses right now: let go (before the office itself starts a backup run) */
function rstDropIdle(): void
{
    foreach (array_keys((array) ($GLOBALS['rs']['target_open'] ?? [])) as $id) {
        rstDrop((string) $id);
    }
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
        $rows = rstSourcesParse($out, $skipped);
        $GLOBALS['rs']['target_skipped'][(string) $k['target']] = (int) $skipped;
        return $rows;
    });
    $memo = [hrtime(true) / 1e9, $rows];
    return $rows;
}

/**
 * `snapshot list --all --json` as rows per source — only what has the office's shape (names that start with a letter or
 * digit, an absolute path of two levels or more without . or ..); $skipped: how many sources are not listed for it
 *
 * @param-out int $skipped
 */
function rstSourcesParse(string $json, ?int &$skipped = null): array
{
    $by = [];
    $skipped = 0;
    $odd = [];
    foreach ((array) json_decode($json, true) as $s) {
        $src = is_array($s) && is_array($s['source'] ?? null) ? $s['source'] : null;
        $user = $src['userName'] ?? null;
        $host = $src['host'] ?? null;
        $path = $src['path'] ?? null;
        // a name starts with a letter or digit: an origin is never the start of an option for Kopia
        if (!is_string($user) || !is_string($host) || !is_string($path) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/D', $user) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/D', $host)
            || !preg_match('#^(/[^/\x00-\x1f\x7f]{1,255}){2,12}$#D', $path) || strlen($path) > 900 || array_intersect(explode('/', $path), ['.', '..'])) {
            if (is_array($src)) {
                $odd[(string) json_encode($src)] = true;        // a source in another shape (one path level, a Windows path): counted, said
            }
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
        if (($s['incomplete'] ?? '') === '' && $t > (int) $by[$origin]['last']) {
            $by[$origin]['last'] = $t;
            $size = $s['rootEntry']['summ']['size'] ?? $s['stats']['totalSize'] ?? null;
            $by[$origin]['bytes'] = is_int($size) ? $size : null;
        }
    }
    $skipped = count($odd);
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
    if ($k['ro'] && $newest > 0 && (rstRead()['connections'][$k['tid']]['newest'] ?? $newest) !== $newest) {
        rstChange(function (array &$s) use ($k, $newest): void {
            if (isset($s['connections'][$k['tid']])) {
                $s['connections'][$k['tid']]['newest'] = $newest;
            }
        });
    }
    return ['ok' => true, 'target' => $key, 'sources' => array_slice($rows, 0, 500), 'more' => max(0, count($rows) - 500), 'newest' => $newest ?: null,
            'skipped' => (int) ($GLOBALS['rs']['target_skipped'][$key] ?? 0),
            'place' => (bool) array_filter($rows, fn ($r) => $r['kind'] === 'place'), 'restore' => !empty($k['restore'])];
}

/** What a plan of a target's snapshot says of where it comes from (nothing for «main») */
function rstPlanTarget(array $k): array
{
    return isset($k['target']) ? ['target' => (string) $k['target'], 'target_name' => (string) $k['name'], 'from' => (string) ($k['ident'] ?? ''), 'origin' => (string) ($k['origin'] ?? '')] : [];
}

/** A step that failed while it read from a USB disk that isn't there any more: a note for its entry (2.0.1, F27, F28) */
function rstGoneNote(array $s): ?array
{
    if (!is_string($s['target'] ?? null) || !preg_match('/^(ro-)?([0-9a-f]{8})$/D', $s['target'], $m)) {
        return null;
    }
    $t = $m[1] !== '' ? rstRead()['connections'][$m[2]] ?? rsfConnections()[$m[2]] ?? null : rsfOwn()[$m[2]] ?? backupReadTargets($GLOBALS['rs']['targets_file'] ?? null)[$m[2]] ?? null;
    $uuid = is_string($t['fs_uuid'] ?? null) ? $t['fs_uuid'] : '';
    return $uuid === '' || targetPartition($uuid, $GLOBALS['rs']['target_ctx'] ?? []) !== null ? null : ['note' => 'target_gone', 'params' => ['name' => (string) ($s['target_name'] ?? $s['target'])]];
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
        // connected already: said - never a working connection dropped for a password not yet proven, never under a
        // restore reading through it («Disconnect» first is the user's word)
        if (isset(rstRead()['connections'][$id])) {
            throw new Problem('restore_target_connected', ['name' => $disk['label']]);
        }
        rstDrop($id);
        ['cfg' => $cfg, 'env' => $env] = targetKopiaArgs($id, true);
        $lock = targetBusyShare($id, $ctx) ?? throw new Problem('restore_target_busy', ['name' => $disk['label']]);
        $mount = targetMountForRead($id, $uuid, $lock, $ctx, $why)
            ?? throw new Problem($why === 'hangs' ? 'restore_files_silent' : 'restore_target_busy', ['name' => $disk['label']]);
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
        $conn = ['id' => $id, 'fs_uuid' => $uuid, 'repo' => $st['repo'], 'name' => '', 'server_name' => $marker['server_name'], 'server_id' => $marker['server_id'],
                 'label' => $disk['label'], 'created' => $marker['created'], 'client' => (string) $st['client'], 'connected' => time(), 'newest' => 0];
        rstChange(function (array &$s) use ($id, $conn): void {
            $s['connections'][$id] = $conn;
        });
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
    if (isset(rsfConnections()[$id])) {
        return rsfDisconnect($key);             // a disk of plain files: his note of it alone
    }
    $s = rstRead();
    if (!isset($s['connections'][$id])) {
        throw new Problem('target_unknown');
    }
    rstDrop($id);
    if (isset($GLOBALS['rs']['target_open'][$id]) || (rsRunningJob() !== null && rstJobUses($key))) {
        throw new Problem('restore_target_busy', ['name' => $s['connections'][$id]['label']]);
    }
    $k = rstKopia();
    $docker = $GLOBALS['rs']['docker'] ?? 'docker';
    $gone = false;
    if ($k['container'] && $k['running']) {
        ['cfg' => $cfg, 'env' => $env] = targetKopiaArgs($id, true);        // his own uso-ro config by name - never a request's, never the engine's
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
    unset($GLOBALS['rs']['target_rows'][$key]);
    rstChange(function (array &$s) use ($id): void {
        unset($s['connections'][$id]);
    });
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
        rstDrop($id);
        if (isset($GLOBALS['rs']['target_open'][$id]) || (rsRunningJob() !== null && (rstJobUses("ro-$id") || rstJobUses($id)))) {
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
    rstChange(function (array &$s) use ($uuid): void {
        $s['found'] = array_values(array_filter($s['found'], fn ($f) => $f['fs_uuid'] !== $uuid));
    });
    return ['ok' => true, 'target' => $done['id'], 'name' => $done['name'], 'from' => $done['from'], 'owner_set' => $done['owner_set']];
}

/**
 * Review W1: this server's own USB target in Kopia mode whose marker names another server (a new USB stick here - its id is the
 * flash's GUID -, or another server took the disk over: the user's answer) - «Take over as this server's»: only its marker is
 * written anew with this server's id, its repository id kept; nothing of the repository is touched, targets.ini stays as it is.
 * Only with the tick, never during a backup run or while the target is read, only when the very marker targets.ini knows (its id,
 * Kopia mode, the disk targets.ini names) is still there.
 */
function rstAdoptOwn(array $r): array
{
    $ctx = $GLOBALS['rs']['target_ctx'] ?? [];
    if (!boolField($r, 'confirm')) {
        throw new Problem('restore_target_adopt_confirm');
    }
    $id = textField($r, 'target');
    $have = preg_match(TARGET_ID_RE, $id) ? backupReadTargets($GLOBALS['rs']['targets_file'] ?? null)[$id] ?? null : null;
    if ($have === null || !$have['ok'] || ($have['kind'] ?? '') !== 'usb' || ($have['mode'] ?? '') !== 'kopia') {
        throw new Problem('target_unknown');
    }
    $uuid = (string) ($have['fs_uuid'] ?? '');
    $disk = array_values(array_filter(targetLookDisks($ctx), fn ($d) => strcasecmp($d['fs_uuid'], $uuid) === 0))[0] ?? throw new Problem('target_absent');
    $marker = $disk['marker'] ?? throw new Problem('target_adopt_no_marker');
    if ($marker['id'] !== $id || $marker['mode'] !== 'kopia') {
        throw new Problem('restore_target_mode');
    }
    // round 4 (review Z3): the very marker targets.ini knows - its repository too (a marker naming none, as old ones may: the engine asks the repository itself)
    $repo = (string) ($have['repo'] ?? '');
    if ($repo !== '' && ($marker['repo'] ?? null) !== null && $marker['repo'] !== $repo) {
        logLine("Mr. Restori: target $id - the marker on its disk names repository {$marker['repo']}, recorded $repo - not taken over");
        throw new Problem('restore_target_adopt_repo', ['name' => (string) $have['name']]);
    }
    if ($disk['whose'] !== 'other_server') {
        targetMarkerWordWrite($id, 'mine', '', $ctx);
        throw new Problem('restore_target_own');
    }
    if (backupLockHolder() !== null) {
        throw new Problem('restore_target_backup_busy');
    }
    rstDrop($id);
    if (isset($GLOBALS['rs']['target_open'][$id]) || (rsRunningJob() !== null && rstJobUses($id))) {
        throw new Problem('restore_target_busy', ['name' => (string) $have['name']]);
    }
    $lock = targetBusyTake($id, $ctx) ?? throw new Problem('target_adopt_busy');
    $mounted = false;
    try {
        $mp = targetMountPoint($id, $ctx);
        // a reader's mount nobody holds any more: read/write anew - never detached lazily (round 5, review K2): someone outside the lock
        // still standing on it keeps it, and the take-over waits
        targetAdoptUnheld($id, (string) $have['name'], $ctx);
        $was = targetMountSource($mp, $ctx) !== null;
        $mount = targetMount($id, $uuid, false, $ctx);
        $mounted = !$was;
        $now = targetMarkerRead($mount);
        if ($now === null || $now['id'] !== $id || $now['mode'] !== 'kopia' || $now['server_id'] !== $marker['server_id'] || ($now['repo'] ?? null) !== ($marker['repo'] ?? null)) {
            throw new Problem('target_adopt_no_marker');        // not the disk that was looked at
        }
        targetMarkerWrite($id, $mount, $now['repo'] ?? null, $ctx, null, null, (string) $have['name']);
        targetMarkerWordWrite($id, 'mine', '', $ctx, time());
        logLine("Mr. Restori: target $id (Kopia) - its marker named '" . ($marker['server_name'] !== '' ? $marker['server_name'] : '?')
            . "', taken over as this server's (this server's own target) - the marker written anew, its repository untouched");
    } finally {
        if ($mounted) {
            targetUnmount($id, $ctx);
        }
        targetBusyFree($lock);
    }
    return ['ok' => true, 'target' => $id, 'name' => (string) $have['name'], 'from' => (string) $marker['server_name']];
}

/**
 * A backup place was fetched from a target (the job's Kopia step ended well): noted in his own state - where it lies,
 * from which target and whose it was. Never derived from the journal list, which shows the newest RS_KEEP only
 * (review piece 3, S3).
 */
function rstPlaceNote(array $j, array $s): void
{
    $t = (array) ($j['target'] ?? []);
    $place = ['top' => (string) ($s['host'] ?? ''), 'target' => (string) ($t['target'] ?? ''), 'name' => (string) ($t['target_name'] ?? ''), 'from' => (string) ($t['from'] ?? ''),
              'server' => (string) ($t['server'] ?? ''), 'time' => (int) ($t['time'] ?? 0), 'fetched' => time()];
    rstChange(function (array &$st) use ($place): void {
        $st['places'] = array_slice(array_values(array_filter($st['places'], fn ($p) => $p['top'] !== $place['top'] && is_dir($p['top']))), -20);
        $st['places'][] = $place;
    });
}

/**
 * The backup places fetched from a target (step 2 of the new-server path), from his note - each folder looked at again
 * every time: still there (put back or removed: no place), in the office's shape (apps/, vms/ or server/run.json in
 * its backup folder). A place share the engine put together from several parts (`uso-layout: split`) lies there as
 * <top>/<part>/…: taken when exactly ONE part holds the packages, never guessed among several.
 * rspPlaceSnaps()'s shape, newest moment first; `top` is the fetched folder.
 *
 * @return list<array{target: string, name: string, from: string, server: string, time: int, path: string, top: string}>
 */
function rsTargetPlaces(): array
{
    $out = [];
    $shape = function (string $dir): ?string {
        foreach ([BACKUP_DESK_DIR, 'unraid-backup'] as $sub) {
            $d = "$dir/$sub";
            if (!is_link($d) && (is_dir("$d/apps") || is_dir("$d/vms") || is_file("$d/server/run.json"))) {
                return $d;
            }
        }
        return null;
    };
    foreach (rstRead()['places'] as $p) {
        $top = $p['top'];
        clearstatcache(true, $top);
        if (is_link($top) || !is_dir($top)) {
            continue;
        }
        $base = $shape($top);
        if ($base === null) {
            $parts = [];
            foreach (array_slice(@scandir($top) ?: [], 0, 200) as $n) {
                if ($n !== '.' && $n !== '..' && preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/D', $n) && !is_link("$top/$n") && is_dir("$top/$n") && ($b = $shape("$top/$n")) !== null) {
                    $parts[] = $b;
                }
            }
            $base = count($parts) === 1 ? $parts[0] : null;
        }
        if ($base !== null) {
            $out[] = ['target' => $p['target'], 'name' => $p['name'] !== '' ? $p['name'] : $p['target'], 'from' => $p['from'], 'server' => $p['server'], 'time' => $p['time'], 'path' => $base, 'top' => $top];
        }
    }
    usort($out, fn ($a, $b) => $b['time'] <=> $a['time']);
    return $out;
}

/**
 * Another server's word: a path in a backup place pulled from a partner, or in one fetched from a backup target
 * (whether or not it is his backup place right now) — its compose files, VM definitions, device nodes and set-uid
 * bits are treated as a partner's are (reviews 1.72.0 H3, 1.81.0 M2/N1)
 */
function rsForeignPath(string $path): bool
{
    if (str_starts_with($path, rspMountRoot() . '/') || rsfUnder($path) !== null) {       // … or on a USB disk of plain files: whoever's it is, a stranger's
        return true;
    }
    foreach (rstRead()['places'] as $p) {
        if (str_starts_with($path, $p['top'] . '/')) {
            return true;
        }
    }
    return false;
}
