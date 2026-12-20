<?php
declare(strict_types=1);

/*
 * Ms. Snapshot — keeps track of every snapshot on the server.
 *
 *   ZFS     the awake pools (a pool sleeps when any of its disks does — it is never asked, it keeps what
 *           she last saw of it, marked asleep; the page's «wake» lists it too); Docker's image layers are
 *           recognised and left alone
 *   btrfs   array disks and pools (snapshots in <disk>/.btrfs-snap like the
 *           unraid-backup script); sleeping disks are only read on request
 *   VMs     Unraid's own snapshot list (snapshotdb) plus libvirt — read only, but for the entries a deleted VM
 *           left there with nothing of them on disk: taken out of the list into Ms. Dustdevil's storeroom (issue #3)
 *
 * She can create, delete (unmounting first if asked), rename, hold/release
 * and estimate how much space a deletion frees, and take snapshots on a
 * schedule with a simple retention (lib/snapshotplans.php). Every request is checked
 * against a fresh scan; commands run without a shell.
 *
 * A partner office's copies (<pool>/UnraidSecretaryOffice-partners/<pair>/<unit>, received by the partner door —
 * agent/lib/partnerlook.php) carry `partner` {id, name, gone}: shown as «partner's copy», never a target of hers
 * (create, schedules: partner_dataset), never renamed, held or released (partner_copy); deleted only one at a time with
 * the page's tick, never the last one of a dataset, never during a transfer (snapshot-lanes.php) — unless the pair is
 * gone from the pairs (then they are leftovers, Ms. Dustdevil's room).
 *
 * Whose a snapshot is and what she does to it — hers, Mr. Backupsy's, another tool's, unknown — is ONE table:
 * snapshot-lanes.php (with her record of what she made and the job that deletes several of hers at once).
 * The panel of one snapshot — when it goes, what isn't in it, the user's note — is snapshot-panel.php.
 * «Am I covered?» — which shares her schedules take, and the shares that are a plain folder on ZFS — is snapshot-cover.php.
 */

require_once __DIR__ . '/../lib/partnerlook.php';

const SNAPSHOT_HOLD_TAG   = 'unraid-secretary-office';
const SNAPSHOT_HOLD_TAGS  = ['unraid-secretary-office', 'snapshots-webseite'];   // ours, incl. the old name
const SNAPSHOT_BTRFS_DIR  = '.btrfs-snap';
const SNAPSHOT_DESTROY_TRIES = 3;   // `zfs destroy ds@a,b,c` asked again without the busy ones, at most this often
const SNAPSHOT_NAME       = '/^[A-Za-z0-9][A-Za-z0-9_.:+-]{0,79}$/D';   // D: a trailing newline doesn't pass
const VM_SNAPSHOT_DB      = '/etc/libvirt/qemu/snapshotdb';
const VM_XML_DIR          = '/etc/libvirt/qemu';

$GLOBALS['snapshot'] = null;          // last scan
$GLOBALS['dockerParent'] = null;      // dataset under which Docker keeps its layers

desk('snapshot', [
    'fit'     => function (): array {
        $fs = houseSnapshotFilesystems();
        $n = count($fs['zfs']) + count($fs['btrfs']);
        return $n ? fit(true, 'yes', ['places' => implode(', ', array_merge($fs['zfs'], $fs['btrfs']))]) : fit(false, 'no_cow');
    },
    'start' => function (): void {
        if (!snapshotRecordReady()) {          // her record of what she removes, for the night watchman (root only)
            logLine('Ms. Snapshotini: could not set up her record ' . snapshotRecordFile());
        }
        snapshotKept();
        snapshotScan(true);
        try {
            if (snapPlans()) {
                snapPlanRunner();      // the User Scripts entry as this version writes it
            }
        } catch (Throwable $e) {
            logLine('Snapshot schedules: ' . $e->getMessage());
        }
    },
    'actions' => [
        'refresh'  => fn (array $r) => ['ok' => true, 'state' => snapshotScan(false)],
        'scan'     => fn (array $r) => snapshotScanRequest(boolField($r, 'wake')),
        // a snapshot's id has the shape her scans give it (snapshotCheckId()) — anything else is no id at all: bad_request
        'estimate' => fn (array $r) => ['ok' => true] + snapshotEstimate(snapshotIdList($r, 'ids')),
        'create'   => fn (array $r) => snapshotCreate($r, true),      // made on her page: noted as hers (snapshotMadeNote())
        // on a sleeping pool only with `wake` (the page asks for it explicitly) — never woken on her own
        // `partner_ok`: the page's confirmation for a partner's copy (its tick) or for the one a partner builds on (its note)
        'delete'   => fn (array $r) => snapshotDelete(snapshotIdList($r, 'ids'), boolField($r, 'unmount'), boolField($r, 'wake'), seen: snapshotSeen($r),
            partnerOk: optBool($r, 'partner_ok')),
        // what follows for a partner's next transfer when this one goes (snapshot-lanes.php): asked by the dialog, nothing changed
        'base'     => fn (array $r) => snapshotBaseLook(snapshotIdField($r, 'id'), snapshotSeen($r)),
        // the same, the automounts of those snapshots ZFS can't drop unmounted first (in a container or process: through its namespace)
        'free_mounts' => fn (array $r) => snapshotDelete(snapshotIdList($r, 'ids'), false, boolField($r, 'wake'), true, seen: snapshotSeen($r)),
        // several of her own at once: a job through atd, its status in her state (snapshot-lanes.php)
        'bulk_delete' => fn (array $r) => snapshotBulkStart(snapshotIdList($r, 'ids'), boolField($r, 'wake'), snapshotSeen($r)),
        'bulk_status' => fn (array $r) => ['ok' => true, 'bulk' => snapshotBulkPublic()],
        'bulk_clear'  => fn (array $r) => snapshotBulkClear(),
        'bulk_stop'   => fn (array $r) => snapshotBulkStop(),
        'rename'   => fn (array $r) => snapshotRename(snapshotIdField($r, 'id'), textField($r, 'name'), boolField($r, 'wake'), snapshotSeen($r)),
        'hold'     => fn (array $r) => snapshotHold(snapshotIdField($r, 'id'), true, boolField($r, 'wake'), snapshotSeen($r)),
        'release'  => fn (array $r) => snapshotHold(snapshotIdField($r, 'id'), false, boolField($r, 'wake'), snapshotSeen($r)),
        // the user's words on one (snapshot-panel.php): only an empty text that was sent takes them away, never a missing one
        'note'     => fn (array $r) => is_string($r['text'] ?? null) ? snapshotNote(snapshotIdField($r, 'id'), optText($r, 'text'), snapshotSeen($r))
            : throw new Problem('missing_field', ['field' => 'text']),
        'unmount'  => fn (array $r) => snapshotUnmountRequest(snapshotIdField($r, 'id'), boolField($r, 'wake'), snapshotSeen($r)),
        // the entries a deleted VM left in Unraid's snapshot list (only those with nothing left on disk) — and back (issue #3)
        'vm_unlist' => fn (array $r) => snapshotVmUnlist(snapshotVmField($r, 'vm')),
        'vm_relist' => fn (array $r) => snapshotVmRelist(textField($r, 'id')),
        'plan_save'   => fn (array $r) => snapPlanSave($r['plan'] ?? null),
        'plan_toggle' => fn (array $r) => snapPlanToggle(textField($r, 'id'), boolField($r, 'enabled')),
        'plan_delete' => fn (array $r) => snapPlanDelete(textField($r, 'id')),
        'plan_run'    => fn (array $r) => snapPlanRunNow(textField($r, 'id')),
    ],
    'jobs'    => ['snapshot-bulk' => fn (array $args) => snapshotBulkJob()],
    // … and the plain folders no plan holds, from her state file alone (snapshot-cover.php)
    'checks'  => fn () => array_merge(snapPlanChecks(), snapshotCoverFindings(readJson(deskFile('snapshot')))),
    'metrics' => fn (): array => snapshotMetrics(),
    // let go (agent/lib/letgo.php): her plans, their state, their line and her folder in the data folder (her record of what
    // she removed: LETGO_DATA — the night watchman reads it, without it he knows of nothing) go — not while a round of them
    // takes snapshots, and not while her job deletes several (it ends before its next piece once she is let go; the piece
    // at hand still writes its lines into her record — cleared under it, the Night Watchman would read a record begun
    // anew and call what that piece deleted «gone»). Every snapshot stays (hers and anyone's)
    'letgo'   => [
        'busy'  => function (): ?string {
            if (snapshotBulkLocked()) {
                return 'bulk_running';
            }
            $h = @fopen(RUN_DIR . '/snapshot-plans.lock', 'c');
            $free = $h && flock($h, LOCK_EX | LOCK_NB);
            if ($h) {
                $free && flock($h, LOCK_UN);
                fclose($h);
            }
            return $h && !$free ? 'plans_running' : null;
        },
        'files' => fn (): array => [snapPlanFile(), snapPlanStateFile()],
    ],
]);

/**
 * Ms. Snapshotini's numbers for Prometheus (lib/metrics.php, once a minute):
 * from her state file (as of her last look — written by her scans and by the
 * schedules' job) and her plans' files. Docker's image layers don't count.
 */
function snapshotMetrics(?string $file = null): array
{
    $seen = metricsCached($file ?? deskFile('snapshot'), fn (string $f) => snapshotMetricsPools(readJson($f)));
    $out = [];
    if ($seen !== null) {
        $count = $newest = $used = [];
        foreach ($seen['pools'] as $p) {
            $labels = ['fs' => $p['fs'], 'pool' => $p['pool']];
            $count[] = [$labels, $p['n']];
            if ($p['t'] > 0) {
                $newest[] = [$labels, $p['t']];
            }
            if ($p['used'] !== null) {
                $used[] = [$labels, $p['used']];
            }
        }
        $out[] = metricsGauge('uso_snapshot_snapshots', 'Snapshots per ZFS pool, btrfs disk and of the VMs (without Docker\'s image layers)', $count);
        $out[] = metricsGauge('uso_snapshot_newest_timestamp_seconds', 'When the newest snapshot of a pool or disk was taken', $newest);
        $out[] = metricsGauge('uso_snapshot_used_bytes', 'Space held by the snapshots of a ZFS pool', $used);
        $out[] = metricsGauge('uso_snapshot_scanned_timestamp_seconds', 'When Ms. Snapshotini last looked (the numbers above are from then)', $seen['time']);
    }
    $states = snapPlanStates();
    $active = array_filter(snapPlans(), fn ($p) => !empty($p['enabled']) && is_string($p['id'] ?? null));
    if ($active) {
        $ok = $when = [];
        $failing = 0;
        foreach ($active as $p) {
            $st = is_array($states[$p['id']] ?? null) ? $states[$p['id']] : [];
            if (!isset($st['result'])) {
                continue;                       // not run yet
            }
            // gone = every target of the plan is gone: the run creates nothing, so it is no good run either
            $bad = in_array($st['result'], ['failed', 'partly', 'gone'], true);
            $failing += (int) $bad;
            $ok[] = [['plan' => $p['id']], !$bad];
            $when[] = [['plan' => $p['id']], (int) ($st['last_run'] ?? 0)];
        }
        $out[] = metricsGauge('uso_snapshot_plans_failing', 'Active snapshot plans whose last run failed, only partly worked or found every target gone', $failing);
        $out[] = metricsGauge('uso_snapshot_plan_ok', 'Whether an active snapshot plan\'s last run worked (1) or had problems (0: failed, partly, every target gone)', $ok);
        $out[] = metricsGauge('uso_snapshot_plan_last_run_timestamp_seconds', 'When an active snapshot plan last ran', $when);
    }
    return $out;
}

/**
 * Per ZFS pool, btrfs disk and for the VMs: how many snapshots, the newest
 * one's time, the space they hold (ZFS) — null without a state
 *
 * @return array{time:int, pools:list<array{fs:string, pool:string, n:int, t:int, used:?int}>}|null
 */
function snapshotMetricsPools(?array $s): ?array
{
    if (!$s) {
        return null;
    }
    $pools = [];
    foreach ((array) ($s['zfs']['pools'] ?? []) as $p) {
        if (is_array($p) && is_string($p['name'] ?? null)) {
            $pools["zfs\t{$p['name']}"] = ['fs' => 'zfs', 'pool' => $p['name'], 'n' => 0, 't' => 0, 'used' => (int) ($p['snapused'] ?? 0)];
        }
    }
    foreach ((array) ($s['btrfs']['devices'] ?? []) as $d) {
        // a disk she hasn't read yet (asleep since the agent started) is "not known", not "none"
        if (is_array($d) && is_string($d['name'] ?? null) && !empty($d['scanned']) && empty($d['error'])) {
            $pools["btrfs\t{$d['name']}"] = ['fs' => 'btrfs', 'pool' => $d['name'], 'n' => 0, 't' => 0, 'used' => null];
        }
    }
    if (!empty($s['vm']['available'])) {
        $pools["vm\tVMs"] = ['fs' => 'vm', 'pool' => 'VMs', 'n' => 0, 't' => 0, 'used' => null];
    }
    foreach (['zfs', 'btrfs', 'vm'] as $fs) {
        foreach ((array) ($s[$fs]['snapshots'] ?? []) as $x) {
            if (!is_array($x) || !empty($x['docker']) || !is_string($x['pool'] ?? null)) {
                continue;
            }
            $key = "$fs\t{$x['pool']}";
            $pools[$key] ??= ['fs' => $fs, 'pool' => $x['pool'], 'n' => 0, 't' => 0, 'used' => null];
            $pools[$key]['n']++;
            $pools[$key]['t'] = max($pools[$key]['t'], (int) ($x['t'] ?? 0));
        }
    }
    return ['time' => (int) ($s['time'] ?? 0), 'pools' => array_values($pools)];
}

// ===================================================================== scanning

/**
 * What she knew before this look, the later of two: in memory, or in her state file — her schedules and a bulk deletion
 * run in processes of their own (php agent.php job …) that know nothing yet, and write the file behind the agent's back.
 * Without it their scan would forget what she last saw of the places that sleep now. Every scan starts here.
 */
function snapshotKept(): ?array
{
    $mem = $GLOBALS['snapshot'] ?? null;
    $file = readJson(deskFile('snapshot'));
    $t = (int) ($file['time'] ?? 0);
    if (is_array($file) && (!is_array($mem) || ($t > (int) ($mem['time'] ?? 0) && $t <= time()))) {
        $GLOBALS['snapshot'] = $file;
        $GLOBALS['dockerParent'] = $file['zfs']['docker_parent'] ?? $GLOBALS['dockerParent'] ?? null;
    }
    return $GLOBALS['snapshot'] ?? null;
}

/**
 * Reads ZFS (the awake pools — a sleeping pool keeps its last list) and VMs every time. btrfs only when
 * asked: the disks have to be read for that, and sleeping array disks would wake up. $wake: the sleeping
 * pools and disks too — only ever because the user asked for it.
 *
 * @param list<string> $btrfsOnly  read just these mounts (after a change there)
 */
function snapshotScan(bool $readBtrfs, bool $wake = false, array $btrfsOnly = []): array
{
    $t0 = microtime(true);
    $old = snapshotKept();

    $zfs = snapshotPartnerMark(snapshotReadZfs($old, $wake));
    $vm = snapshotReadVms($zfs);
    $btrfs = snapshotBtrfsPart($old['btrfs'] ?? null, $readBtrfs, $wake, $btrfsOnly);

    // what is mounted where (cheap: /proc only)
    $backup = backupScriptState();
    $table = $GLOBALS['snapshotHost']['table'] ?? mountTable();       // tests: the mounts as the test says them
    $roots = backupScriptRoots($backup);
    $btrfs['snapshots'] = array_merge($btrfs['snapshots'], snapshotBtrfsFromMounts($btrfs['snapshots'], $table));
    $zfs['snapshots'] = snapshotAttachMounts($zfs['snapshots'], $table, $roots);
    $btrfs['snapshots'] = snapshotAttachMounts($btrfs['snapshots'], $table, $roots);
    unset($backup['settings']);

    $state = [
        'time'        => time(),
        'duration_ms' => (int) round((microtime(true) - $t0) * 1000),
        'host'        => hostname(),
        'agent'       => AGENT_VERSION,
        'zfs'         => $zfs,
        'btrfs'       => $btrfs,
        'vm'          => $vm,
        'backup'      => $backup,
    ];
    $state['plans'] = snapPlansPublic($state);
    $state = snapshotLaneMark($state);          // whose each one is (`src`): the page offers by it, the actions ask it again
    // the panel of one snapshot (snapshot-panel.php): when it goes, what isn't in it, the user's note on it
    $state = snapshotWithoutMark(snapshotGoesMark($state, time()));
    snapshotNotesSweep($state, (int) $t0);
    $state = snapshotNotesMark($state);
    $state['bulk'] = snapshotBulkPublic();      // a deletion of several of hers, at work or ended (null: none)
    // «Am I covered?» (snapshot-cover.php): where the shares' folders lie — awake places only, a sleeping one keeps its
    // answer — and which of her plans take them; null: not looked at yet
    $state['cover'] = snapshotCoverScan($state, is_array($old['cover'] ?? null) ? $old['cover'] : null, $readBtrfs && !$btrfsOnly, $wake);
    $state = snapshotFilesMark($state, snapshotCoverMounts(), snapshotCoverSkip(),
        (string) backupSetting(backupReadSettings(BACKUP_DATA_DIR . '/settings.ini'), 'general', 'btrfs_snap_dir', SNAPSHOT_BTRFS_DIR));
    $GLOBALS['snapshot'] = $state;
    writeAtomic(deskFile('snapshot'), jsonEncode($state));
    return $state;
}

function snapshotScanRequest(bool $wake): array
{
    $before = snapshotVisibleIds($GLOBALS['snapshot']);
    $sleptBefore = $wake ? sleepingDisks() : [];      // disks.ini only: what slept before «wake» read it
    $state = snapshotScan(true, $wake);
    $slept = [];
    if ($wake) {
        [$state, $slept] = snapshotWakeOutcome($state, $sleptBefore, sleepingDisks());
        if ($slept) {
            $GLOBALS['snapshot'] = $state;
            writeAtomic(deskFile('snapshot'), jsonEncode($state));
        }
    }
    $after = snapshotVisibleIds($state);
    $new = array_values(array_diff($after, $before));
    $gone = array_values(array_diff($before, $after));
    $asleep = snapshotPoolsAsleep($state);
    $read = array_map(fn ($x) => $x['name'] . ($x['asleep'] ? ' (still asleep)' : ' (woke up)'), $slept);
    logLine(sprintf('Snapshot scan%s: %d snapshots, %d new, %d gone, %d ms%s%s',
        $wake ? ' (reading sleeping disks too)' : '', count($after), count($new), count($gone), $state['duration_ms'],
        $read ? ' — read while asleep: ' . implode(', ', $read) : '',
        $asleep ? ' — asleep, kept as last seen: ' . implode(', ', $asleep) : ''));
    return ['ok' => true, 'state' => $state, 'new' => $new, 'gone' => $gone, 'slept' => $slept];
}

/**
 * After a tour with «wake»: each ZFS pool and btrfs disk that slept before the read, and whether it still sleeps
 * now — disks.ini again (the same helpers, no disk asked). ZFS often answers a sleeping pool from what it keeps in
 * memory, and its disks sleep on; a btrfs read spins its disk up. One still asleep stays marked so in the state
 * (`looked` / `scanned` = now: read fresh, its disks asleep) — as the next tour without «wake» would show it anyway,
 * so the page doesn't call it awake for a moment. A btrfs disk whose read failed isn't counted (its error says it).
 *
 * @param array<string, bool> $before  sleepingDisks() before the read
 * @param array<string, bool> $after   sleepingDisks() after it
 * @return array{0: array, 1: list<array{name: string, fs: string, disks: int, asleep: bool}>}
 */
function snapshotWakeOutcome(array $state, array $before, array $after): array
{
    $out = [];
    $still = [];
    foreach ((array) ($state['zfs']['pools'] ?? []) as $i => $p) {
        $name = is_array($p) ? (string) ($p['name'] ?? '') : '';
        if ($name === '' || !baseAsleep($name, $before)) {
            continue;
        }
        $disks = 0;
        foreach ($before as $disk => $sleeping) {
            $disk = (string) $disk;
            if ($sleeping && (preg_match('/^disk\d+$/', $name) ? $disk === $name : preg_match('/^' . preg_quote($name, '/') . '\d*$/', $disk))) {
                $disks++;
            }
        }
        $asleep = baseAsleep($name, $after);
        $out[] = ['name' => $name, 'fs' => 'zfs', 'disks' => max(1, $disks), 'asleep' => $asleep];
        if ($asleep) {
            $still[$name] = true;
            $state['zfs']['pools'][$i]['asleep'] = true;
        }
    }
    if ($still) {
        foreach (['volumes', 'snapshots'] as $list) {
            foreach ((array) ($state['zfs'][$list] ?? []) as $i => $x) {
                if (is_array($x) && isset($still[(string) ($x['pool'] ?? '')])) {
                    $state['zfs'][$list][$i]['asleep'] = true;
                }
            }
        }
        $state['zfs']['asleep'] = array_values(array_unique(array_merge((array) ($state['zfs']['asleep'] ?? []), array_keys($still))));
    }
    foreach ((array) ($state['btrfs']['devices'] ?? []) as $i => $d) {
        $name = is_array($d) ? (string) ($d['name'] ?? '') : '';
        if ($name === '' || !($before[$name] ?? false) || !empty($d['error'])) {
            continue;
        }
        $asleep = $after[$name] ?? false;
        $out[] = ['name' => $name, 'fs' => 'btrfs', 'disks' => 1, 'asleep' => $asleep];
        $state['btrfs']['devices'][$i]['asleep'] = $asleep;
    }
    return [$state, $out];
}

/** The ZFS pools a state shows as they were last seen — asleep, not asked (names) */
function snapshotPoolsAsleep(?array $state): array
{
    $out = [];
    foreach ((array) ($state['zfs']['pools'] ?? []) as $p) {
        if (is_array($p) && !empty($p['asleep']) && is_string($p['name'] ?? null)) {
            $out[] = $p['name'];
        }
    }
    return $out;
}

/** Snapshot ids without Docker's layers */
function snapshotVisibleIds(?array $state): array
{
    $ids = [];
    foreach (snapshotAll($state) as $s) {
        if (empty($s['docker'])) {
            $ids[] = $s['id'];
        }
    }
    return $ids;
}

function snapshotAll(?array $state): array
{
    if (!$state) {
        return [];
    }
    return array_merge($state['zfs']['snapshots'] ?? [], $state['btrfs']['snapshots'] ?? [], $state['vm']['snapshots'] ?? []);
}

function snapshotIndex(array $state): array
{
    $index = [];
    foreach (snapshotAll($state) as $s) {
        $index[$s['id']] = $s;
    }
    return $index;
}

// --------------------------------------------------------------------- ZFS

/**
 * The array's data disks by name (disks.ini `type="Data"`: disk1, disk2 …) => true. A ZFS-formatted array disk is a
 * one-disk pool of that name, a btrfs one a filesystem under /mnt/<name>; her page puts both into its «Array» card,
 * every other pool gets a card of its own. Told by Unraid's bookkeeping, never by the name alone (a pool may be called
 * «disk9»). $ini: disks.ini by section (tests); read when null.
 *
 * @return array<string, true>
 */
function snapshotArrayDisks(?array $ini = null): array
{
    $out = [];
    foreach ($ini ?? readCfg(disksIniFile(), true) as $section => $d) {
        if (is_array($d) && ($d['type'] ?? '') === 'Data') {
            $out[(string) ($d['name'] ?? $section)] = true;
        }
    }
    return $out;
}

/**
 * ZFS: the pools (`zpool list` — the kernel's own bookkeeping, no disk asked), then the datasets and
 * snapshots of the AWAKE pools only (`zfs list … -r <pool>`; disks.ini says which sleep, a pool sleeps when
 * any of its disks does, `poolsBySleep()`). A sleeping pool is never asked: whether zfs would read its disks
 * depends on what the ARC still holds, and the office never risks waking one. It keeps what she last saw of
 * it ($old: her last scan — at her start the state file): its datasets and snapshots as they were, each
 * marked `asleep`, the pool `asleep` with `looked` = when that was (null: not looked at since the agent
 * started — its lists are then empty, which is «not known», not «none»). $wake lists the sleeping pools too —
 * only ever because the user asked for it. $host: stand-ins, tests only — `zfs`, `zpool` (paths), `docker`
 * (null: Docker isn't asked).
 */
function snapshotReadZfs(?array $old = null, bool $wake = false, ?array $host = null): array
{
    $host ??= $GLOBALS['snapshotHost'] ?? [];
    $zfs = $host['zfs'] ?? bin('zfs');
    $zpool = $host['zpool'] ?? bin('zpool');
    $empty = ['available' => false, 'pools' => [], 'asleep' => [], 'volumes' => [], 'snapshots' => [], 'docker_parent' => null, 'docker_datasets' => 0];
    if (!$zfs || !$zpool) {
        return $empty;
    }

    [$exit, $out, $err] = run([$zpool, 'list', '-Hp', '-o', 'name,size,alloc,free,cap,health,frag'], 90);
    if ($exit !== 0) {
        throw new Problem('command_failed', ['detail' => 'zpool list: ' . trim($err)]);
    }
    $poolRows = [];
    foreach (rows($out) as $f) {
        if (count($f) >= 7 && preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{0,63}$/D', $f[0])) {
            $poolRows[$f[0]] = $f;
        }
    }
    $split = poolsBySleep(array_keys($poolRows));
    $arrayDisks = snapshotArrayDisks();
    $look = $wake ? array_keys($poolRows) : $split['awake'];
    $kept = $wake ? [] : $split['asleep'];
    $keptSet = array_flip($kept);

    $r = ['ds' => [0, '', ''], 'snaps' => [0, '', '']];
    if ($look) {
        $r = runAll([
            'ds'    => [$zfs, 'list', '-Hp', '-t', 'filesystem,volume', '-o', 'name,type,used,avail,refer,usedbysnapshots,mountpoint,creation,written', '-r', ...$look],
            'snaps' => [$zfs, 'list', '-Hp', '-t', 'snapshot', '-o', 'name,guid,creation,used,refer,written,userrefs,clones', '-r', ...$look],
        ], 90);
        foreach ($r as $part => [$exit, , $err]) {
            if ($exit !== 0) {
                throw new Problem('command_failed', ['detail' => "zfs list ($part): " . trim($err)]);
            }
        }
    }

    $parent = snapshotDockerParent($host);

    $volumes = [];
    $dockerDatasets = [];
    $poolSnapUsed = [];
    foreach (rows($r['ds'][1]) as $f) {
        if (count($f) < 7) {
            continue;
        }
        [$name, $type, $used, $avail, $refer, $snapused, $mountpoint] = $f;
        $pool = explode('/', $name)[0];
        $poolSnapUsed[$pool] = ($poolSnapUsed[$pool] ?? 0) + num($snapused);
        if (snapshotIsDockerLayer($name, $mountpoint, $parent)) {
            $dockerDatasets[$name] = true;
            continue;
        }
        $volumes[$name] = [
            'id'       => "zfs:$name",
            'fs'       => 'zfs',
            'pool'     => $pool,
            'name'     => $name,
            'type'     => $type,
            'used'     => num($used),
            'avail'    => num($avail),
            'refer'    => num($refer),
            'snapused' => num($snapused),
            'mount'    => str_starts_with($mountpoint, '/') ? $mountpoint : null,
            'children' => 0,
            'born'     => isset($f[7]) && ctype_digit($f[7]) ? (int) $f[7] : null,      // what a snapshot above it can leave out (snapshot-panel.php)
            'written'  => isset($f[8]) && ctype_digit($f[8]) ? (int) $f[8] : null,   // new in it since its newest snapshot, whoever made that one
        ];
    }
    foreach ($volumes as $name => $_) {
        $up = dirname($name);
        if ($up !== '.' && isset($volumes[$up])) {
            $volumes[$up]['children']++;
        }
    }

    $snaps = [];
    $held = [];
    foreach (rows($r['snaps'][1]) as $f) {
        if (count($f) < 8) {
            continue;
        }
        [$full, $guid, $creation, $used, $refer, $written, $userrefs, $clones] = $f;
        [$ds, $short] = explode('@', $full, 2) + [1 => ''];
        $mount = $volumes[$ds]['mount'] ?? null;
        $snaps[$full] = [
            'id'      => "zfs:$full",
            'fs'      => 'zfs',
            'pool'    => explode('/', $ds)[0],
            'vol'     => "zfs:$ds",
            'ds'      => $ds,
            'name'    => $short,
            't'       => num($creation),
            'used'    => num($used),
            'refer'   => num($refer),
            'written' => $written === '-' ? null : num($written),
            'holds'   => [],
            'clones'  => ($clones === '' || $clones === '-') ? [] : explode(',', $clones),
            'guid'    => $guid,
            'path'    => $mount ? "$mount/.zfs/snapshot/$short" : null,
            'docker'  => isset($dockerDatasets[$ds]),
        ];
        if (num($userrefs) > 0) {
            $held[] = $full;
        }
    }
    foreach (array_chunk($held, 200) as $batch) {
        [, $out] = run(array_merge([$zfs, 'holds', '-H'], $batch), 60);
        foreach (rows($out) as $f) {
            if (count($f) >= 2 && isset($snaps[$f[0]])) {
                $snaps[$f[0]]['holds'][] = $f[1];
            }
        }
    }

    // the sleeping pools: what she last saw of them, as it was (never asked now)
    $oldPools = [];
    foreach ((array) ($old['zfs']['pools'] ?? []) as $p) {
        if (is_array($p) && is_string($p['name'] ?? null)) {
            $oldPools[$p['name']] = $p;
        }
    }
    if ($kept) {
        foreach ((array) ($old['zfs']['volumes'] ?? []) as $v) {
            if (is_array($v) && is_string($v['name'] ?? null) && isset($keptSet[$v['pool'] ?? '']) && !isset($volumes[$v['name']])) {
                $v['asleep'] = true;
                $volumes[$v['name']] = $v;
            }
        }
        foreach ((array) ($old['zfs']['snapshots'] ?? []) as $s) {
            if (is_array($s) && is_string($s['id'] ?? null) && str_starts_with($s['id'], 'zfs:') && isset($keptSet[$s['pool'] ?? ''])
                && !isset($snaps[substr($s['id'], 4)])) {
                $s['asleep'] = true;
                $s['holds'] = array_values(array_filter((array) ($s['holds'] ?? []), 'is_string'));
                $snaps[substr($s['id'], 4)] = $s;
            }
        }
    }

    $count = $dockerCount = [];
    foreach ($snaps as $s) {
        if ($s['docker']) {
            $dockerCount[$s['pool']] = ($dockerCount[$s['pool']] ?? 0) + 1;
        } else {
            $count[$s['pool']] = ($count[$s['pool']] ?? 0) + 1;
        }
    }
    $now = time();
    $pools = [];
    foreach ($poolRows as $name => $f) {
        [, $size, $alloc, $free, $cap, $health, $frag] = $f;
        $root = $volumes[$name] ?? null;
        $sleeping = isset($keptSet[$name]);
        $was = $oldPools[$name] ?? null;
        // when a sleeping pool was last looked at: carried along (a state from before 1.33 has no `looked` — her scan's time then)
        $looked = $now;
        if ($sleeping) {
            $looked = $was === null ? null : (array_key_exists('looked', $was) ? $was['looked'] : ($old['time'] ?? null));
            $looked = is_int($looked) && $looked > 0 ? $looked : null;
        }
        $pools[] = [
            'name'     => $name,
            'size'     => num($size),
            'alloc'    => num($alloc),
            'free'     => num($free),
            'cap'      => num($cap),
            'health'   => $health,
            'frag'     => $frag === '-' ? null : num($frag),
            'used'     => $root['used'] ?? null,     // usable space, parity excluded
            'avail'    => $root['avail'] ?? null,
            'snapused' => $sleeping ? (int) ($was['snapused'] ?? 0) : ($poolSnapUsed[$name] ?? 0),
            'count'    => $count[$name] ?? 0,
            'docker'   => $dockerCount[$name] ?? 0,
            'asleep'   => $sleeping,
            'looked'   => $looked,
            'array'    => isset($arrayDisks[$name]),   // a ZFS-formatted array disk (disk2 …): a row in her «Array» card
        ];
    }

    return [
        'available'       => true,
        'pools'           => $pools,
        'asleep'          => $kept,
        'volumes'         => array_values($volumes),
        'snapshots'       => array_values($snaps),
        'docker_parent'   => $parent,
        'docker_datasets' => count($dockerDatasets),
    ];
}

/**
 * Docker's zfs storage driver keeps every image layer as its own dataset. ($host: tests — `docker` null: not asked.)
 * Through houseDocker(): her look runs in the agent's round — a silent Docker keeps the last answer (B15).
 */
function snapshotDockerParent(?array $host = null): ?string
{
    $docker = array_key_exists('docker', $host ?? []) ? $host['docker'] : bin('docker');
    if ($docker && file_exists('/var/run/docker.sock')) {
        [$exit, $out] = houseDocker(['info', '--format', '{{json .DriverStatus}}'], HOUSE_DOCKER_WAIT, $docker);
        if ($exit === 0) {
            foreach ((array) json_decode(trim($out), true) as $pair) {
                if (is_array($pair) && ($pair[0] ?? '') === 'Parent Dataset' && is_string($pair[1] ?? null)) {
                    $GLOBALS['dockerParent'] = $pair[1];
                }
            }
        }
    }
    return $GLOBALS['dockerParent'];
}

function snapshotIsDockerLayer(string $name, string $mountpoint, ?string $parent): bool
{
    if ($mountpoint !== 'legacy') {
        return false;
    }
    if ($parent !== null && dirname($name) === $parent) {
        return true;
    }
    return (bool) preg_match('/^([0-9a-f]{64}|[a-z0-9]{25})(-init)?$/', basename($name));
}

// --------------------------------------------------------------------- btrfs

function snapshotBtrfsPart(?array $old, bool $read, bool $wake, array $only): array
{
    if (!bin('btrfs')) {
        return ['available' => false, 'devices' => [], 'snapshots' => []];
    }
    $devices = btrfsDevices();
    $asleep = sleepingDisks();
    $arrayDisks = snapshotArrayDisks();

    $oldDevices = [];
    foreach ($old['devices'] ?? [] as $d) {
        $oldDevices[$d['mount']] = $d;
    }
    $oldSnaps = [];
    foreach ($old['snapshots'] ?? [] as $s) {
        if (empty($s['detected'])) {     // only what was really read, not guessed from mounts
            $oldSnaps[$s['ds']][] = $s;
        }
    }

    $toRead = [];
    foreach ($devices as $mount => $name) {
        if ($only) {
            if (in_array($mount, $only, true)) {
                $toRead[] = $mount;
            }
        } elseif ($read && (!($asleep[$name] ?? false) || $wake)) {
            $toRead[] = $mount;
        }
    }
    $fresh = $toRead ? snapshotReadBtrfs($toRead) : [];

    $out = ['available' => true, 'devices' => [], 'snapshots' => []];
    foreach ($devices as $mount => $name) {
        $d = [
            'mount'   => $mount,
            'name'    => $name,
            'size'    => (int) @disk_total_space($mount),
            'free'    => (int) @disk_free_space($mount),
            'asleep'  => $asleep[$name] ?? false,
            'scanned' => $oldDevices[$mount]['scanned'] ?? null,
            'error'   => $oldDevices[$mount]['error'] ?? null,
            'subs'    => $oldDevices[$mount]['subs'] ?? null,     // subvolumes inside its folders (snapshotBtrfsSubs()); null: not known
            'subs_at' => $oldDevices[$mount]['subs_at'] ?? null,  // the same by path => the generation they came with (snapshotBtrfsSubsAt())
            'array'   => isset($arrayDisks[$name]),     // an array disk, else a pool of its own (cache …) or an unassigned disk
        ];
        $snaps = $oldSnaps[$mount] ?? [];
        if (isset($fresh[$mount])) {
            $d['error'] = $fresh[$mount]['error'];
            if ($d['error'] === null) {
                $d['scanned'] = time();
                $d['asleep'] = false;
                $d['subs'] = $fresh[$mount]['subs'];
                $d['subs_at'] = $fresh[$mount]['subs_at'];
                $snaps = $fresh[$mount]['snapshots'];
            }
        }
        $out['devices'][] = $d;
        array_push($out['snapshots'], ...$snaps);
    }
    return $out;
}

/**
 * The subvolumes inside a btrfs disk's top folders: a snapshot of the disk holds only an empty folder in their place
 * (Unraid's VM manager makes a new VM's folder one). $all, $readonly: `btrfs subvolume list [-r]`. The uppermost of each
 * only, '' = the top folder is one itself. Not the read-only ones (snapshots), nor Docker's layers and what the office
 * put away — the same as Mr. Backupsy leaves out (btrfs_subvols(), backup/lib/common.sh).
 *
 * @return array<string, array{n: int, names: list<string>}>
 */
function snapshotBtrfsSubs(string $all, string $readonly): array
{
    $out = [];
    foreach (array_keys(snapshotBtrfsSubsAt($all, $readonly)) as $path) {
        [$top, $in] = explode('/', (string) $path, 2) + [1 => ''];
        $out[$top]['n'] = ($out[$top]['n'] ?? 0) + 1;
        $out[$top]['names'] = array_slice([...$out[$top]['names'] ?? [], $in], 0, 20);
    }
    return $out;
}

/**
 * The same subvolumes by path => the generation each came with (`subvolume list -c`; null: the list doesn't say): a
 * snapshot of a later one leaves it out, one made before it existed leaves out nothing (snapshotWithoutMark()).
 *
 * @return array<string, ?int>
 */
function snapshotBtrfsSubsAt(string $all, string $readonly): array
{
    $line = '/^ID (\d+) gen \d+ (?:cgen (\d+) )?top level \d+ path (.+)$/m';
    $ro = preg_match_all($line, $readonly, $m) ? array_flip($m[1]) : [];
    $paths = [];
    foreach (preg_match_all($line, $all, $m, PREG_SET_ORDER) ? $m : [] as [, $id, $gen, $path]) {
        if (!isset($ro[$id]) && $path[0] !== '.'
            && !preg_match('#/(btrfs/subvolumes|io\.containerd\.snapshotter\.v1\.btrfs|\.UnraidSecretaryOffice-trash)/|\.(aside|putback)-\d{8}-\d{6}/#', "/$path/")) {
            $paths[$path] = $gen === '' ? null : (int) $gen;
        }
    }
    ksort($paths, SORT_STRING);
    $got = [];
    foreach ($paths as $path => $gen) {
        for ($up = (string) $path; ($cut = strrpos($up, '/')) !== false;) {
            $up = substr($up, 0, $cut);
            if (array_key_exists($up, $got)) {
                continue 2;                 // inside one already named
            }
        }
        $got[$path] = $gen;
    }
    return $got;
}

/** @param list<string> $mounts  @return array<string, array{snapshots: list<array>, subs: ?array, subs_at: ?array, error: ?array}> */
function snapshotReadBtrfs(array $mounts): array
{
    $btrfs = bin('btrfs');
    $commands = [];
    foreach ($mounts as $i => $mount) {
        $commands[$i] = [$btrfs, 'subvolume', 'list', '-s', $mount];
    }
    $lists = runAll($commands, 120);     // in parallel: sleeping disks wake up together

    $commands = [];
    foreach ($mounts as $i => $mount) {
        $commands["ro$i"] = [$btrfs, 'subvolume', 'list', '-s', '-r', $mount];
        $commands["q$i"] = [$btrfs, 'qgroup', 'show', '--raw', $mount];
        $commands["all$i"] = [$btrfs, 'subvolume', 'list', '-c', $mount];       // -c: the generation each came with
        $commands["allro$i"] = [$btrfs, 'subvolume', 'list', '-r', $mount];
    }
    $more = runAll($commands, 60);

    $result = [];
    foreach ($mounts as $i => $mount) {
        [$exit, $out, $err] = $lists[$i];
        if ($exit !== 0) {
            $result[$mount] = ['snapshots' => [], 'subs' => null, 'subs_at' => null, 'error' => ['key' => 'command_failed', 'params' => ['detail' => trim($err) ?: "btrfs exit $exit"]]];
            continue;
        }
        $readonly = [];
        foreach (explode("\n", $more["ro$i"][1]) as $line) {
            if (preg_match('/^ID (\d+) /', $line, $m)) {
                $readonly[$m[1]] = true;
            }
        }
        $sizes = [];
        if ($more["q$i"][0] === 0) {
            foreach (explode("\n", $more["q$i"][1]) as $line) {
                if (preg_match('#^0/(\d+)\s+(\d+)\s+(\d+)#', trim($line), $m)) {
                    $sizes[$m[1]] = [(int) $m[2], (int) $m[3]];
                }
            }
        }
        $list = [];
        foreach (explode("\n", $out) as $line) {
            if (!preg_match('/^ID (\d+) .*?otime (\S+ \S+) path (.+)$/', $line, $m)) {
                continue;
            }
            [, $sid, $otime, $rel] = $m;
            $cgen = preg_match('/^ID \d+ gen \d+ cgen (\d+) /', $line, $g) ? (int) $g[1] : null;
            $path = rtrim($mount, '/') . '/' . ltrim($rel, '/');
            $list[] = [
                'id'       => "btrfs:$path",
                'fs'       => 'btrfs',
                'pool'     => basename($mount),
                'vol'      => "btrfs:$mount",
                'ds'       => $mount,
                'name'     => basename($rel),
                'rel'      => $rel,
                't'        => (int) strtotime($otime),
                'used'     => $sizes[$sid][1] ?? null,
                'refer'    => $sizes[$sid][0] ?? null,
                'written'  => null,
                'holds'    => [],
                'clones'   => [],
                'readonly' => isset($readonly[$sid]),
                'path'     => $path,
                'docker'   => false,
                'cgen'     => $cgen,
            ];
        }
        $known = $more["all$i"][0] === 0 && $more["allro$i"][0] === 0;
        $result[$mount] = ['snapshots' => $list, 'error' => null,
            'subs'    => $known ? snapshotBtrfsSubs($more["all$i"][1], $more["allro$i"][1]) : null,
            'subs_at' => $known ? array_slice(snapshotBtrfsSubsAt($more["all$i"][1], $more["allro$i"][1]), 0, 200, true) : null];
    }
    return $result;
}

/**
 * btrfs snapshots that are mounted but in no list — because their disk has
 * been asleep ever since. The mount table knows them anyway, no wake-up needed.
 */
function snapshotBtrfsFromMounts(array $known, array $table): array
{
    $have = array_flip(array_column($known, 'id'));
    $disks = btrfsDisks($table);
    $found = [];
    foreach ($table as $m) {
        $id = snapshotOfMount($m, $disks);
        if ($id === null || !str_starts_with($id, 'btrfs:') || isset($have[$id]) || isset($found[$id])) {
            continue;
        }
        $mount = $disks[$m['dev']];
        $path = substr($id, 6);
        $name = basename($path);
        $t = preg_match('/(\d{4})(\d\d)(\d\d)-(\d\d)(\d\d)$/', $name, $z)
            ? (int) mktime((int) $z[4], (int) $z[5], 0, (int) $z[2], (int) $z[3], (int) $z[1]) : 0;
        $found[$id] = [
            'id'       => $id,
            'fs'       => 'btrfs',
            'pool'     => basename($mount),
            'vol'      => "btrfs:$mount",
            'ds'       => $mount,
            'name'     => $name,
            'rel'      => ltrim(substr($path, strlen($mount)), '/'),
            't'        => $t,
            'used'     => null,
            'refer'    => null,
            'written'  => null,
            'holds'    => [],
            'clones'   => [],
            'readonly' => null,
            'path'     => $path,
            'docker'   => false,
            'detected' => 'mount',
        ];
    }
    return array_values($found);
}

// --------------------------------------------------------------------- VMs

/*
 * VM snapshots — Unraid's VM manager is where they are handled, with one exception (issue #3).
 *
 * Unraid 7 keeps them in its own list (snapshotdb/<VM>/snapshots.db: name => {name, parent, state, desc,
 * creationtime, method, disks, backing, primarypath}), not in libvirt; both sources are read, Unraid's list wins.
 * What each of its methods leaves on disk (Unraid 7.3.3, dynamix.vm.manager/include/libvirt_helpers.php:
 * vm_snapshot(), vm_revert(), vm_snapremove()):
 *   QEMU   external overlays — the files `disks[].source.@attributes.file` (hda/hdb are CD drives, skipped)
 *   ZFS    `zfs snapshot <dataset>@<name>`, the dataset `zfs list -H -o name -r <primarypath>` (the one holding
 *          the VM's folder — and, as Unraid's command reads, any below it)
 *   both   <primarypath>/<name>.running (the XML of a running VM) and <primarypath>/memory<name>.mem (its memory)
 *   BTRFS  creates nothing in 7.3.3 (and is never chosen: get_disk_fstype() says ZFS or QEMU) — an entry with that or
 *          any other method is one she can't judge
 * Deleting a VM leaves its folder in that list, and Unraid's VM page shows snapshots only of VMs that exist — such
 * entries can't be removed there. An entry set whose VM is gone (libvirt running, no domain, no XML) and of which
 * nothing is left on disk is an orphan: «Remove the entries from Unraid's list» moves the folder into Ms. Dustdevil's
 * storeroom in libvirt.img (same filesystem: a rename), «Put back» returns it — never over a VM of that name created
 * again meanwhile. Anything unsure (a sleeping disk, a method she doesn't know, no dataset found) is no orphan.
 */

/** Unraid's VM snapshot lists, the VMs' XML files, the storeroom in libvirt.img, virsh and libvirt's socket (tests: $GLOBALS['snapshotVm']) */
function snapshotVmDb(): string
{
    return $GLOBALS['snapshotVm']['db'] ?? VM_SNAPSHOT_DB;
}

function snapshotVmXmlDir(): string
{
    return $GLOBALS['snapshotVm']['xml'] ?? VM_XML_DIR;
}

function snapshotVmTrash(): string
{
    return $GLOBALS['snapshotVm']['trash'] ?? CL_LIBVIRT . '/' . CL_TRASH;
}

/** The VMs libvirt knows (names), null when libvirt isn't running (then nothing about VMs can be told) */
function snapshotVmDomains(): ?array
{
    $host = $GLOBALS['snapshotVm'] ?? [];
    $virsh = array_key_exists('virsh', $host) ? $host['virsh'] : bin('virsh');
    if (!$virsh || !file_exists($host['sock'] ?? '/var/run/libvirt/libvirt-sock')) {
        return null;
    }
    [$exit, $out] = run([$virsh, 'list', '--all', '--name'], 20);
    return $exit === 0 ? array_values(array_filter(array_map('trim', explode("\n", $out)), 'strlen')) : null;
}

/** Is there a VM of that name — libvirt knows it, or its XML file is there? ($domains null: libvirt not asked/running) */
function snapshotVmExists(string $vm, ?array $domains): bool
{
    return ($domains !== null && in_array($vm, $domains, true)) || file_exists(snapshotVmXmlDir() . '/' . basename($vm) . '.xml');
}

function snapshotReadVms(?array $zfs = null, ?array $sleeping = null): array
{
    $domains = snapshotVmDomains();
    $libvirt = $domains !== null;
    $domains ??= [];
    $virsh = $libvirt ? (array_key_exists('virsh', $GLOBALS['snapshotVm'] ?? []) ? $GLOBALS['snapshotVm']['virsh'] : bin('virsh')) : null;
    $base = ['fs' => 'vm', 'pool' => 'VMs', 'used' => null, 'refer' => null, 'written' => null,
             'holds' => [], 'clones' => [], 'path' => null, 'docker' => false];

    $snaps = [];
    $folders = [];
    foreach (glob(snapshotVmDb() . '/*/snapshots.db') ?: [] as $db) {
        $vm = basename(dirname($db));
        $entries = json_decode((string) @file_get_contents($db), true);
        if (!is_array($entries)) {
            continue;
        }
        $gone = $libvirt && !snapshotVmExists($vm, $domains);          // the VM is gone
        $judged = $gone ? snapshotVmJudge($entries, $zfs, $sleeping) : null;
        $inUse = vmDiskFiles($vm);
        $ids = [];
        foreach ($entries as $key => $e) {
            if (!is_array($e)) {
                continue;
            }
            $name = (string) ($e['name'] ?? $key);
            $files = [];
            foreach ((array) ($e['disks'] ?? []) as $disk) {
                $file = is_array($disk) ? ($disk['source']['@attributes']['file'] ?? null) : null;
                if (is_string($file) && $file !== '') {
                    $files[] = $file;
                }
            }
            $overlay = null;
            if (!$gone) {
                foreach ($files as $file) {
                    $st = @stat($file);
                    if ($st) {
                        $overlay = ($overlay ?? 0) + $st['blocks'] * 512;   // really allocated, not nominal
                    }
                }
            }
            $id = "vm:$vm/$name";
            $snaps[$id] = [
                'id'          => $id,
                'vol'         => "vm:$vm",
                'ds'          => $vm,
                'name'        => $name,
                't'           => (int) ($e['creationtime'] ?? 0),
                'state'       => is_string($e['state'] ?? null) ? $e['state'] : null,
                'description' => is_string($e['desc'] ?? null) && trim($e['desc']) !== '' ? trim($e['desc']) : null,
                'method'      => is_string($e['method'] ?? null) ? $e['method'] : null,
                'parent'      => is_string($e['parent'] ?? null) && $e['parent'] !== '' && $e['parent'] !== 'Base' ? $e['parent'] : null,
                'files'       => $files,
                'overlay'     => $overlay,
                'active'      => (bool) array_intersect($files, $inUse),     // the VM writes into it right now
                'orphaned'    => $gone,
            ] + $base;
            if ($gone) {
                // what of it is still on disk (then removing that comes first), or why she can't tell
                $look = $judged['looks'][$name] ?? ['left' => [], 'unsure' => null];
                $snaps[$id]['left'] = $look['left'];
                $snaps[$id]['unsure'] = $look['unsure'];
                $ids[] = $id;
            }
        }
        if ($gone && $ids) {
            $left = $judged['left'];
            $unsure = $judged['unsure'];
            if (is_link(dirname($db))) {
                $unsure[] = ['why' => 'link', 'what' => dirname($db)];       // never moved through a link
            }
            $orphan = !$left && !$unsure;
            foreach ($ids as $id) {
                $snaps[$id]['unlistable'] = $orphan;
            }
            $folders[] = ['vm' => $vm, 'path' => dirname($db), 'entries' => count($ids), 'names' => array_map(fn ($i) => $snaps[$i]['name'], $ids),
                          'orphan' => $orphan, 'left' => array_values(array_unique($left, SORT_REGULAR)), 'unsure' => array_values(array_unique($unsure, SORT_REGULAR))];
        }
    }

    if ($libvirt && $domains && $virsh) {
        $commands = [];
        foreach ($domains as $i => $vm) {
            $commands[$i] = [$virsh, 'snapshot-list', '--domain', $vm];
        }
        $lists = runAll($commands, 30);
        foreach ($domains as $i => $vm) {
            if (($lists[$i][0] ?? 1) !== 0) {
                continue;
            }
            foreach (explode("\n", $lists[$i][1]) as $line) {
                if (!preg_match('/^\s*(\S.*?)\s+(\d{4}-\d\d-\d\d \d\d:\d\d:\d\d(?: [+-]\d{4})?)\s+(\S+)\s*$/', $line, $m)) {
                    continue;
                }
                $snaps["vm:$vm/$m[1]"] ??= [
                    'id'    => "vm:$vm/$m[1]",
                    'vol'   => "vm:$vm",
                    'ds'    => $vm,
                    'name'  => $m[1],
                    't'     => (int) strtotime($m[2]),
                    'state' => $m[3],
                ] + $base;
            }
        }
    }

    return ['available' => $libvirt || $snaps, 'domains' => $domains, 'snapshots' => array_values($snaps),
            'folders' => $folders, 'away' => $libvirt ? snapshotVmAway($domains) : []];
}

/**
 * A deleted VM's whole list (snapshots.db decoded): every entry looked at (snapshotVmLeft()) — 'looks' by name, all
 * that is 'left' and every 'unsure' reason (each once). An orphan when both are empty. Shared with Ms. Dustdevil, who
 * offers to put away such a list only then (clLibvirtOrphans()).
 */
function snapshotVmJudge(array $entries, ?array $zfs, ?array $sleeping = null): array
{
    $out = ['looks' => [], 'names' => [], 'left' => [], 'unsure' => []];
    foreach ($entries as $key => $e) {
        if (!is_array($e)) {
            continue;
        }
        $name = (string) ($e['name'] ?? $key);
        $look = snapshotVmLeft($e + ['name' => $name], $zfs, $sleeping);
        $out['looks'][$name] = $look;
        $out['names'][] = $name;
        array_push($out['left'], ...$look['left']);
        if ($look['unsure']) {
            $out['unsure'][] = $look['unsure'];
        }
    }
    $out['left'] = array_values(array_unique($out['left'], SORT_REGULAR));
    $out['unsure'] = array_values(array_unique($out['unsure'], SORT_REGULAR));
    return $out;
}

/** Does judging this list need ZFS (an entry of the ZFS method)? Ms. Dustdevil lists ZFS only then */
function snapshotVmNeedsZfs(array $entries): bool
{
    foreach ($entries as $e) {
        if (is_array($e) && ($e['method'] ?? null) === 'ZFS') {
            return true;
        }
    }
    return false;
}

/**
 * What of a VM snapshot entry is still on disk, by its method (see above): ['left' => [['zfs' => '<ds>@<name>'] |
 * ['file' => <path>] …], 'unsure' => null | ['why' => method|asleep|no_dataset|no_zfs|no_path|no_files, 'what' => …]].
 * Unsure is never an orphan. Never wakes a disk: what lies on a sleeping one is unsure.
 */
function snapshotVmLeft(array $e, ?array $zfs, ?array $sleeping = null): array
{
    $name = (string) ($e['name'] ?? '');
    $method = is_string($e['method'] ?? null) ? $e['method'] : '';
    if (!in_array($method, ['QEMU', 'ZFS'], true)) {
        return ['left' => [], 'unsure' => ['why' => 'method', 'what' => $method]];
    }
    if ($name === '' || str_contains($name, '/')) {
        return ['left' => [], 'unsure' => ['why' => 'no_path', 'what' => $name]];
    }
    $left = [];
    $unsure = null;
    $look = function (string $path) use (&$left, &$unsure, $sleeping): void {
        $there = snapshotVmPathThere($path, $sleeping);
        if ($there === true) {
            $left[] = ['file' => $path];
        } elseif ($there === null) {
            $unsure ??= ['why' => 'asleep', 'what' => $path];
        }
    };
    $primary = is_string($e['primarypath'] ?? null) && str_starts_with($e['primarypath'], '/') && !preg_match('/[\x00-\x1f]/', $e['primarypath'])
        ? rtrim($e['primarypath'], '/') : null;
    if ($method === 'QEMU') {
        $files = [];
        foreach ((array) ($e['disks'] ?? []) as $disk) {
            $dev = is_array($disk) ? ($disk['@attributes']['name'] ?? '') : '';
            $file = is_array($disk) ? ($disk['source']['@attributes']['file'] ?? null) : null;
            if (!in_array($dev, ['hda', 'hdb'], true) && is_string($file) && str_starts_with($file, '/')) {
                $files[] = $file;
            }
        }
        if (!$files) {
            $unsure = ['why' => 'no_files', 'what' => ''];
        }
        foreach ($files as $file) {
            $look($file);
        }
    } elseif ($primary === null) {
        $unsure = ['why' => 'no_path', 'what' => ''];
    } else {
        $z = snapshotVmZfsLeft($primary, $name, $zfs);
        $left = $z['left'];
        $unsure = $z['unsure'];
    }
    if ($primary !== null) {
        $look("$primary/$name.running");
        $look("$primary/memory$name.mem");
    }
    return ['left' => $left, 'unsure' => $unsure];
}

/**
 * A ZFS-method entry: the snapshot <dataset>@<name> on the dataset holding <primarypath> or any below it (Unraid's
 * `zfs list -r <primarypath>`), from her own ZFS scan — a sleeping pool or no dataset found: unsure.
 */
function snapshotVmZfsLeft(string $primary, string $name, ?array $zfs): array
{
    if (!$zfs || empty($zfs['available'])) {
        return ['left' => [], 'unsure' => ['why' => 'no_zfs', 'what' => $primary]];
    }
    $paths = [$primary];
    if (preg_match('#^/mnt/user0?/(.+)$#', $primary, $m)) {          // not transposed: on whichever pool holds the share
        $paths = array_map(fn ($p) => "/mnt/{$p['name']}/{$m[1]}", array_filter((array) ($zfs['pools'] ?? []), 'is_array'));
    }
    $asleep = array_flip(array_map('strval', (array) ($zfs['asleep'] ?? [])));
    $left = [];
    $found = false;
    foreach ($paths as $path) {
        $holder = null;
        foreach ((array) ($zfs['volumes'] ?? []) as $v) {
            $mount = is_array($v) && is_string($v['mount'] ?? null) ? rtrim($v['mount'], '/') : null;
            if ($mount && ($path === $mount || str_starts_with($path, "$mount/")) && strlen($mount) > strlen((string) ($holder['mount'] ?? ''))) {
                $holder = $v;
            }
        }
        if ($holder === null) {
            if (preg_match('#^/mnt/([^/]+)#', $path, $p) && isset($asleep[$p[1]])) {
                return ['left' => [], 'unsure' => ['why' => 'asleep', 'what' => $p[1]]];
            }
            continue;
        }
        $found = true;
        if (!empty($holder['asleep']) || isset($asleep[(string) ($holder['pool'] ?? '')])) {
            return ['left' => [], 'unsure' => ['why' => 'asleep', 'what' => (string) $holder['pool']]];
        }
        $ds = (string) $holder['name'];
        foreach ((array) ($zfs['snapshots'] ?? []) as $s) {
            if (is_array($s) && ($s['name'] ?? null) === $name && is_string($s['ds'] ?? null)
                && ($s['ds'] === $ds || str_starts_with($s['ds'], "$ds/"))) {
                $left[] = ['zfs' => "{$s['ds']}@$name"];
            }
        }
    }
    return $found ? ['left' => $left, 'unsure' => null] : ['left' => [], 'unsure' => ['why' => 'no_dataset', 'what' => $primary]];
}

/**
 * Is a file there — true/false, null when looking would wake a disk. /mnt/<disk or pool>/…: not when it sleeps;
 * /mnt/user/<share>/…: looked for on every pool and array disk (a share spreads over them), unsure when one sleeps.
 */
function snapshotVmPathThere(string $path, ?array $sleeping = null): ?bool
{
    if (!preg_match('#^/mnt/([^/]+)/(.+)$#', $path, $m)) {
        return file_exists($path);
    }
    $sleeping ??= sleepingDisks();
    if ($m[1] === 'user' || $m[1] === 'user0') {
        $unsure = false;
        foreach (glob('/mnt/*', GLOB_ONLYDIR) ?: [] as $base) {
            $b = basename($base);
            if (in_array($b, ['user', 'user0', 'disks', 'remotes', 'addons', 'rootshare'], true)) {
                continue;
            }
            if (baseAsleep($b, $sleeping)) {
                $unsure = true;
            } elseif (file_exists("$base/{$m[2]}")) {
                return true;
            }
        }
        return $unsure ? null : false;
    }
    return baseAsleep($m[1], $sleeping) ? null : file_exists($path);
}

/**
 * The VM snapshot lists in the storeroom in libvirt.img (put away by her or Ms. Dustdevil — kind `snapshotdb`), each
 * only in exactly the shape the office writes (clTrashAsOk(), «from» the list's own place): id "<run>|snapshotdb/<VM>",
 * the VM, when, how many entries, `vm_back` (a VM of that name exists again — then it stays), `taken` (Unraid made a
 * new list of that name meanwhile).
 */
function snapshotVmAway(array $domains): array
{
    $out = [];
    foreach (array_unique(clTrashBoth(snapshotVmTrash())) as $root) {          // the storeroom, and the folder of its old name (issue #7)
        if (is_dir($root) && !is_link($root)) {
            array_push($out, ...snapshotVmAwayIn($root, $domains));
        }
    }
    usort($out, fn ($a, $b) => $b['time'] <=> $a['time']);
    return $out;
}

/** snapshotVmAway() in one storeroom folder */
function snapshotVmAwayIn(string $root, array $domains): array
{
    $out = [];
    foreach (@scandir($root) ?: [] as $stamp) {
        $run = "$root/$stamp";
        if (!preg_match('/^\d{8}-\d{6}(-\d+)?$/D', $stamp) || !is_dir($run) || is_link($run)) {
            continue;
        }
        $manifest = readJson("$run/manifest.json") ?? [];
        foreach ((array) ($manifest['items'] ?? []) as $it) {
            if (!is_array($it) || ($it['kind'] ?? '') !== 'snapshotdb' || !is_string($it['as'] ?? null) || !clTrashAsOk($it['as'], 'snapshotdb', $stamp)) {
                continue;
            }
            $vm = basename($it['as']);
            $from = snapshotVmDb() . "/$vm";
            $dir = "$run/{$it['as']}";
            if (($it['from'] ?? null) !== $from || !is_dir($dir) || is_link($dir) || !clRunPathOk($run, $it['as'])) {
                continue;
            }
            $entries = json_decode((string) @file_get_contents("$dir/snapshots.db"), true);
            $out[] = ['id' => "$run|{$it['as']}", 'vm' => $vm, 'time' => is_int($manifest['time'] ?? null) ? $manifest['time'] : clStampTime($stamp, $run),
                      'entries' => is_array($entries) ? count($entries) : 0,
                      'vm_back' => snapshotVmExists($vm, $domains), 'taken' => file_exists($from) || is_link($from)];
        }
    }
    usort($out, fn ($a, $b) => $b['time'] <=> $a['time']);
    return $out;
}

/** No changes while a backup runs (it may be reading libvirt.img) or Mr. Restori restores — like Ms. Dustdevil */
function snapshotVmGuard(): void
{
    if (backupLockHolder() !== null) {
        throw new Problem('vm_unlist_busy');
    }
}

/** A VM's name as her scans give it (SNAPSHOT_ID_NAME: no `/`, no control characters, never `.`/`..`) — else bad_request */
function snapshotVmField(array $r, string $field): string
{
    $vm = textField($r, $field);
    if (strlen($vm) > 255 || !preg_match('#^' . SNAPSHOT_ID_NAME . '$#Du', $vm)) {
        throw new Problem('bad_request');
    }
    return $vm;
}

/**
 * «Remove the entries from Unraid's list»: the VM's folder snapshotdb/<VM> — all its entries at once — into the
 * storeroom in libvirt.img (a run of Ms. Dustdevil's: manifest, «Put back» there or here). Only an orphan, checked
 * against a fresh scan: the VM gone, nothing of any entry left on disk, nothing unsure.
 */
function snapshotVmUnlist(string $vm): array
{
    snapshotVmGuard();
    $state = snapshotScan(false);
    $folder = null;
    foreach ((array) ($state['vm']['folders'] ?? []) as $f) {
        if ($f['vm'] === $vm) {
            $folder = $f;
        }
    }
    $path = snapshotVmDb() . "/$vm";
    if ($folder === null) {
        $domains = snapshotVmDomains();
        if ($domains === null) {
            throw new Problem('vm_unlist_vm_off');
        }
        throw new Problem(snapshotVmExists($vm, $domains) ? 'vm_unlist_vm_there' : 'vm_unlist_gone', ['vm' => $vm]);
    }
    if (!$folder['orphan']) {
        throw new Problem('vm_unlist_not_orphan', ['vm' => $vm]);
    }
    if (is_link($path) || !is_dir($path)) {
        throw new Problem('vm_unlist_gone', ['vm' => $vm]);
    }
    $as = "snapshotdb/$vm";
    $run = null;
    try {
        $run = clRunCreate(snapshotVmTrash());
        clMove($path, $run['path'] . "/$as");
    } catch (Problem $p) {
        if ($run) {
            clRunTidy($run['path'], $run['root']);
        }
        throw new Problem('vm_unlist_failed', ['vm' => $vm, 'detail' => (string) (($p->params['detail'] ?? '') ?: ($p->params['path'] ?? $p->key))]);
    }
    $bytes = 0;
    foreach (glob($run['path'] . "/$as/*") ?: [] as $f) {
        $bytes += (int) @filesize($f);
    }
    $run['items'][] = ['kind' => 'snapshotdb', 'name' => $vm, 'label' => '', 'from' => $path, 'as' => $as, 'bytes' => $bytes,
                       'by' => 'snapshot', 'entries' => $folder['names']];
    clManifestWrite($run);
    logLine("Ms. Snapshotini: took the entries of the deleted VM $vm out of Unraid's snapshot list (" . implode(', ', $folder['names'])
        . ') — in the storeroom ' . $run['path']);
    return ['ok' => true, 'id' => $run['path'] . "|$as", 'vm' => $vm, 'state' => snapshotScan(false)];
}

/** «Put back»: a list from the storeroom into snapshotdb again — never while a VM of that name exists or Unraid has a list of that name */
function snapshotVmRelist(string $id): array
{
    snapshotVmGuard();
    $domains = snapshotVmDomains();
    if ($domains === null) {
        throw new Problem('vm_unlist_vm_off');
    }
    $away = null;
    foreach (snapshotVmAway($domains) as $a) {
        if ($a['id'] === $id) {
            $away = $a;
        }
    }
    if ($away === null) {
        throw new Problem('vm_relist_gone');
    }
    $vm = $away['vm'];
    if ($away['vm_back']) {
        throw new Problem('vm_relist_vm_back', ['vm' => $vm]);
    }
    if ($away['taken']) {
        throw new Problem('vm_relist_taken', ['vm' => $vm]);
    }
    if (!is_dir(snapshotVmDb()) || is_link(snapshotVmDb())) {
        throw new Problem('vm_relist_failed', ['vm' => $vm, 'detail' => snapshotVmDb()]);
    }
    [$runPath, $as] = explode('|', $id, 2);
    $home = snapshotVmDb() . "/$vm";
    if (!@rename("$runPath/$as", $home)) {
        throw new Problem('vm_relist_failed', ['vm' => $vm, 'detail' => preg_replace('/^rename\([^)]*\):\s*/', '', error_get_last()['message'] ?? '')]);
    }
    // out of the run's manifest; a run with nothing left goes (as Ms. Dustdevil's «Put back» does)
    $manifest = readJson("$runPath/manifest.json") ?? [];
    $rest = array_values(array_filter((array) ($manifest['items'] ?? []), fn ($m) => !is_array($m) || ($m['as'] ?? null) !== $as));
    if ($rest) {
        clManifestWrite(['path' => $runPath, 'time' => (int) ($manifest['time'] ?? time()), 'items' => $rest]);
    } else {
        clRunTidy($runPath, dirname($runPath));
    }
    logLine("Ms. Snapshotini: put the snapshot list of $vm back into Unraid's list ($home)");
    return ['ok' => true, 'vm' => $vm, 'state' => snapshotScan(false)];
}

/** Files a VM currently uses as disks (from its XML) */
function vmDiskFiles(string $vm): array
{
    $xml = (string) @file_get_contents(snapshotVmXmlDir() . '/' . basename($vm) . '.xml');
    preg_match_all("#<source file=['\"]([^'\"]+)['\"]#", $xml, $m);
    return $m[1];
}

// ===================================================================== mounts

/**
 * Attaches to every snapshot where it is mounted:
 *   fixed    mount -t zfs … / a btrfs bind (blocks deleting)
 *   overlay  an overlay is built on it (blocks too)
 *   auto     .zfs/snapshot automount, e.g. from a file browser (zfs handles it)
 */
function snapshotAttachMounts(array $snaps, array $table, array $backupRoots): array
{
    $disks = btrfsDisks($table);
    $bySnap = [];
    $mountToSnap = [];
    foreach ($table as $m) {
        $id = snapshotOfMount($m, $disks);
        if ($id === null) {
            continue;
        }
        $kind = str_contains($m['mount'], '/.zfs/snapshot/') ? 'auto' : 'fixed';
        $bySnap[$id][] = ['path' => $m['mount'], 'kind' => $kind, 'backup' => inBackupRoots($m['mount'], $backupRoots)];
        $mountToSnap[$m['mount']] = $id;
    }
    foreach ($table as $m) {
        if ($m['fs'] !== 'overlay') {
            continue;
        }
        $ids = [];
        foreach (overlayLayers($m['options']) as $layer) {
            $best = null;
            $len = -1;
            foreach ($mountToSnap as $mount => $id) {
                if (under($layer, $mount) && strlen($mount) > $len) {
                    [$best, $len] = [$id, strlen($mount)];
                }
            }
            if ($best !== null) {
                $ids[$best] = true;
            }
        }
        foreach (array_keys($ids) as $id) {
            $bySnap[$id][] = ['path' => $m['mount'], 'kind' => 'overlay', 'backup' => inBackupRoots($m['mount'], $backupRoots)];
        }
    }
    foreach ($snaps as &$s) {
        $s['mounts'] = $bySnap[$s['id']] ?? [];
    }
    unset($s);
    return $snaps;
}

/** @return list<string> mount points that have to go before deleting */
function snapshotFixedMounts(array $s): array
{
    $paths = [];
    foreach ($s['mounts'] ?? [] as $m) {
        if ($m['kind'] !== 'auto') {
            $paths[] = $m['path'];
        }
    }
    return $paths;
}

/**
 * Everything that has to go to free the snapshot: its mounts, whatever is
 * mounted below them, overlays built on top. Order: last mounted first.
 */
function snapshotUnmountPlan(string $id): array
{
    $table = mountTable();
    $disks = btrfsDisks($table);
    $out = [];
    foreach ($table as $i => $m) {
        if (snapshotOfMount($m, $disks) === $id) {
            $out[$i] = true;
        }
    }
    do {
        $grew = false;
        $paths = array_map(fn ($i) => $table[$i]['mount'], array_keys($out));
        foreach ($table as $i => $m) {
            if (isset($out[$i])) {
                continue;
            }
            $depends = false;
            foreach ($paths as $p) {
                if ($m['mount'] !== $p && under($m['mount'], $p)) {
                    $depends = true;
                    break;
                }
            }
            if (!$depends && $m['fs'] === 'overlay') {
                foreach (overlayLayers($m['options']) as $layer) {
                    foreach ($paths as $p) {
                        if (under($layer, $p)) {
                            $depends = true;
                            break 2;
                        }
                    }
                }
            }
            if ($depends) {
                $out[$i] = $grew = true;
            }
        }
    } while ($grew);

    $plan = [];
    foreach (array_reverse(array_keys($out)) as $i) {
        $plan[] = $table[$i];
    }
    return $plan;
}

/** @return list<string> unmounted paths */
function snapshotUnmount(array $s): array
{
    $plan = snapshotUnmountPlan($s['id']);
    if (!$plan) {
        return [];
    }
    $backup = backupScriptState();
    $roots = backupScriptRoots($backup);
    if ($backup['running']) {
        foreach ($plan as $m) {
            if (inBackupRoots($m['mount'], $roots)) {
                throw new Problem('backup_uses', ['path' => $m['mount']]);
            }
        }
    }
    $umount = bin('umount');
    $done = [];
    foreach ($plan as $m) {
        [$exit, , $err] = run([$umount, $m['mount']], 60);
        if ($exit !== 0) {
            usleep(1500000);
            [$exit, , $err] = run([$umount, $m['mount']], 60);
        }
        if ($exit !== 0) {
            logLine("Ms. Snapshotini: unmount failed: {$m['mount']} — " . trim($err));
            throw new Problem('unmount_failed', ['path' => $m['mount'], 'detail' => trim($err), 'done' => implode(', ', $done)]);
        }
        logLine("Ms. Snapshotini: unmounted {$m['mount']} ({$m['fs']} {$m['source']})");
        $done[] = $m['mount'];
        // tidy up empty mount points in the backup script's area, like it does itself
        if (inBackupRoots($m['mount'], $roots) && is_dir($m['mount']) && !(new FilesystemIterator($m['mount']))->valid()) {
            @rmdir($m['mount']);
        }
    }
    return $done;
}

function snapshotUnmountRequest(string $id, bool $wake = false, array $seen = []): array
{
    $s = snapshotIndex(snapshotScan(false, $wake))[$id] ?? null;
    if (!$s) {
        throw new Problem('snapshot_gone', ['name' => snapshotShortId($id)]);
    }
    snapshotRefuseOther($s, $seen);
    snapshotRefuseAsleep($s);
    $done = snapshotUnmount($s);
    if (!$done) {
        throw new Problem('not_mounted');
    }
    return ['ok' => true, 'unmounted' => $done, 'state' => snapshotScan(false, $wake)];
}

// ===================================================================== actions

/**
 * A partner office's copies among her ZFS datasets and snapshots (under <pool>/UnraidSecretaryOffice-partners): each
 * gets `partner` = {id, name (the pair's, null: none), gone (no pair of that id any more — a leftover), place (the
 * partners' place itself)}. $pairs: the pairs file (tests: `$GLOBALS['snapshotPartnerPairs']`).
 */
function snapshotPartnerMark(array $zfs, ?string $pairs = null): array
{
    $file = $pairs ?? ($GLOBALS['snapshotPartnerPairs'] ?? null);
    $known = null;
    $mark = function (string $name) use (&$known, $file): ?array {
        $d = partnerLookDataset($name);
        if ($d === null) {
            return null;
        }
        $known ??= partnerLookPairs($file);
        if ($d['id'] === null && !$d['trash']) {
            return ['id' => null, 'name' => null, 'gone' => $known === [], 'place' => true, 'trash' => false];
        }
        $pair = !$d['trash'] && $d['id'] !== null ? ($known[$d['id']] ?? null) : null;
        // `trash` (2.0.0): one Ms. Dustdevil put away already — her page's way to her room «What partners left» is not for it
        return ['id' => $d['id'], 'name' => $pair['name'] ?? null, 'gone' => $pair === null, 'place' => false, 'trash' => $d['trash']];
    };
    foreach (['volumes' => 'name', 'snapshots' => 'ds'] as $list => $field) {
        foreach ((array) ($zfs[$list] ?? []) as $i => $x) {
            if (is_array($x) && is_string($x[$field] ?? null) && ($p = $mark($x[$field])) !== null) {
                $zfs[$list][$i]['partner'] = $p;
            }
        }
    }
    return $zfs;
}

/** A partner's copy she keeps her hands off (its pair is still there) */
function snapshotPartnerLocked(array $x): bool
{
    return is_array($x['partner'] ?? null) && empty($x['partner']['gone']);
}

/** Refuses an action on a partner's copy: the door's retention keeps those (a leftover of an ended pair is no longer locked) */
function snapshotRefusePartner(array $s): void
{
    if (snapshotPartnerLocked($s)) {
        throw new Problem('partner_copy', ['name' => snapshotShortId((string) ($s['id'] ?? '')),
            'partner' => (string) ($s['partner']['name'] ?? $s['partner']['id'] ?? PARTNER_PARENT)]);
    }
}

function snapshotShortId(string $id): string
{
    return (string) preg_replace('/^[a-z]+:/', '', $id);
}

/*
 * A snapshot's id as her scans make it — nothing else is ever one (QA 2026-10-08: `../x` answered ok with
 * snapshot_gone; now bad_request, before any scan):
 *   zfs:<pool>/<dataset>@<snapshot>   ZFS's own characters (letters, digits, _ . : - and inner spaces — a share
 *                                      «My Files» is a dataset of that name), the pool beginning with a letter
 *   btrfs:/mnt/<disk>/<path>           an absolute path under /mnt (btrfsDevices() takes only those), every part
 *                                      a name: no empty part (`//`, a trailing `/`), never `.` or `..`
 *   vm:<vm>/<snapshot>                 two names (Unraid's VM names may hold spaces and more), no `/` in either
 * Every name: no control characters, no space at either end, valid UTF-8; `..` inside a name (`a..b`) is a name.
 */
const SNAPSHOT_ID_ZFS_PART = '[A-Za-z0-9_.:-](?:[A-Za-z0-9_.: -]*[A-Za-z0-9_.:-])?';
const SNAPSHOT_ID_NAME     = '(?!\.\.?(?:/|$))[^/\s\x00-\x1f\x7f](?:[^/\x00-\x1f\x7f]*[^/\s\x00-\x1f\x7f])?';

function snapshotIdOk(string $id): bool
{
    $zfs = SNAPSHOT_ID_ZFS_PART;
    $name = SNAPSHOT_ID_NAME;
    if (strlen($id) > 1000 || preg_match('/[\x00-\x1f\x7f]/', $id)) {
        return false;
    }
    $ok = match (true) {
        str_starts_with($id, 'zfs:')   => preg_match("#^zfs:[A-Za-z](?:$zfs)?(?:/$zfs)*@$zfs\$#D", $id)
                                          && !preg_match('#(?:^zfs:|/)\.\.?(?:/|@)|@\.\.?$#D', $id),
        str_starts_with($id, 'btrfs:') => preg_match("#^btrfs:/mnt(?:/$name){2,}\$#Du", $id),
        str_starts_with($id, 'vm:')    => preg_match("#^vm:$name/$name\$#Du", $id),
        default                        => false,
    };
    return (bool) $ok;
}

/** One snapshot id of a request (rename, hold, release, unmount): missing → missing_field, not one of hers → bad_request */
function snapshotIdField(array $r, string $field): string
{
    $id = textField($r, $field);
    if (!snapshotIdOk($id)) {
        throw new Problem('bad_request');
    }
    return $id;
}

/** The snapshot ids of a request (estimate, delete): idList()'s rules, and every one of her shape (else bad_request) */
function snapshotIdList(array $r, string $field): array
{
    $ids = idList($r, $field);
    foreach ($ids as $id) {
        if (!snapshotIdOk($id)) {
            throw new Problem('bad_request');
        }
    }
    return $ids;
}

/**
 * Which snapshot the page showed under each id (`seen`: {id: its guid, a btrfs one's creation time}): a script may have put
 * another one under the same name since (`@latest`), and nothing meant for the first is done to that. An id without an
 * entry (an older page, a time never read) is taken by its name.
 *
 * @return array<string, string>
 */
function snapshotSeen(array $r): array
{
    $seen = $r['seen'] ?? [];
    if (!is_array($seen) || count($seen) > 10000 || array_filter($seen, fn (mixed $is): bool => !is_string($is) || !preg_match('/^\d{1,20}$/D', $is))) {
        throw new Problem('bad_request');
    }
    return $seen;
}

/** Is it another one than the page showed under its id? */
function snapshotIsOther(array $s, array $seen): bool
{
    $is = (string) ($s['fs'] === 'zfs' ? $s['guid'] ?? '' : ($s['fs'] === 'btrfs' && empty($s['detected']) && !empty($s['t']) ? $s['t'] : ''));
    return $is !== '' && isset($seen[$s['id']]) && $seen[$s['id']] !== $is;
}

function snapshotRefuseOther(array $s, array $seen): void
{
    if (snapshotIsOther($s, $seen)) {
        throw new Problem('snapshot_other', ['name' => snapshotShortId((string) $s['id'])]);
    }
}

function snapshotCheckName(string $name): void
{
    if (!preg_match(SNAPSHOT_NAME, $name)) {
        throw new Problem('invalid_name');
    }
}

/**
 * A snapshot she only knows as last seen — its pool sleeps (the scan before the action was asked without
 * `wake`): nothing is done to it. Deleting, renaming, holding would wake the pool; the page asks for that
 * explicitly and sends `wake`, which lists the pool fresh first (then nothing is marked asleep any more).
 */
function snapshotRefuseAsleep(array $s): void
{
    if (!empty($s['asleep'])) {
        throw new Problem('pool_asleep', ['name' => snapshotShortId((string) ($s['id'] ?? '')), 'pool' => (string) ($s['pool'] ?? '')]);
    }
}

/** btrfs mounts an id belongs to (to read them fresh first) */
function snapshotBtrfsMountsOf(array $ids): array
{
    $mounts = [];
    foreach ($ids as $id) {
        if (str_starts_with($id, 'btrfs:')) {
            foreach (btrfsDevices() as $mount => $_) {
                if (str_starts_with(substr($id, 6), "$mount/")) {
                    $mounts[$mount] = true;
                }
            }
        }
    }
    return array_keys($mounts);
}

/** What would deleting free up? (zfs destroy -n, changes nothing; a snapshot on a sleeping pool isn't asked — `asleep` counts them) */
function snapshotEstimate(array $ids): array
{
    $zfs = $GLOBALS['snapshotHost']['zfs'] ?? bin('zfs');
    $index = snapshotIndex($GLOBALS['snapshot'] ?? []);
    $perDataset = [];
    $unknown = 0;
    $asleep = 0;
    foreach ($ids as $id) {
        $s = $index[$id] ?? null;
        if (!$s || $s['docker'] || $s['holds']) {
            continue;
        }
        if (!empty($s['asleep'])) {
            $asleep++;                              // its pool sleeps: not even a dry run touches it
        } elseif ($s['fs'] === 'zfs') {
            $perDataset[$s['ds']][] = $s['name'];
        } else {
            $unknown++;
        }
    }
    $commands = [];
    $bytes = 0;
    $failed = 0;
    foreach ($perDataset as $ds => $names) {
        // the most recent snapshot of a partner's copy: its head goes back with it (snapshotPartnerHeadBack()), so what
        // is free at once is what the dataset holds beyond the one before — a dry run of the destroy alone says 0
        $one = count($ids) === 1 ? ($index[$ids[0]] ?? null) : null;
        $of = $one !== null && snapshotPartnerLocked($one) ? array_values(array_filter(snapshotAll($GLOBALS['snapshot'] ?? []), fn ($x) => is_array($x) && ($x['fs'] ?? '') === 'zfs' && ($x['ds'] ?? null) === $ds)) : [];
        if (count($of) > 1 && ($of[count($of) - 1]['id'] ?? null) === $ids[0]) {
            [$exit, $out] = run([$zfs, 'get', '-H', '-p', '-o', 'value', 'written@' . $of[count($of) - 2]['name'], (string) $ds], 60);
            if ($exit === 0 && ctype_digit(trim((string) $out))) {
                $bytes += (int) trim((string) $out);
            } else {
                $failed++;
            }
            continue;
        }
        $commands[$ds] = [$zfs, 'destroy', '-nvp', "$ds@" . implode(',', $names)];
    }
    foreach ($commands ? runAll($commands, 60) : [] as [$exit, $out]) {
        if ($exit === 0 && preg_match('/^reclaim\t(\d+)/m', $out, $m)) {
            $bytes += (int) $m[1];
        } else {
            $failed++;
        }
    }
    return ['bytes' => $bytes, 'unknown' => $unknown, 'failed' => $failed, 'asleep' => $asleep];
}

/** $made: asked for on her page — what it creates is noted as hers (a plan's are hers by their names) */
function snapshotCreate(array $r, bool $made = false): array
{
    $name = textField($r, 'name');
    snapshotCheckName($name);
    $targets = idList($r, 'targets');
    $recursive = optBool($r, 'recursive');       // absent: no (the dialog says both); the string "false" refused (review 1.81.0 N9)
    $hold = optBool($r, 'hold');
    $wake = boolField($r, 'wake');                // a target on a sleeping pool: listed fresh first (the page and the plans say so)

    $state = snapshotScan(false, $wake);
    $volumes = [];
    foreach ($state['zfs']['volumes'] as $v) {
        $volumes[$v['id']] = $v;
    }
    $devices = [];
    foreach ($state['btrfs']['devices'] as $d) {
        $devices["btrfs:{$d['mount']}"] = $d;
    }

    $zfsPerPool = [];
    $btrfsTargets = [];
    foreach ($targets as $id) {
        if (isset($volumes[$id])) {
            $v = $volumes[$id];
            if (snapshotPartnerLocked($v)) {
                // a partner's copy is the door's: no snapshot of hers there (it would stop no receive — zfs takes a stream onto a copy
                // unchanged since its base — but once the engine's newest there is deleted, hers after it leaves no way but a whole send)
                throw new Problem('partner_dataset', ['target' => $v['name'], 'partner' => (string) ($v['partner']['name'] ?? $v['partner']['id'] ?? PARTNER_PARENT)]);
            }
            $zfsPerPool[$v['pool']][$v['name']] = true;
            if ($recursive) {
                foreach ($volumes as $w) {
                    if (str_starts_with($w['name'], $v['name'] . '/') && !snapshotPartnerLocked($w)) {
                        $zfsPerPool[$w['pool']][$w['name']] = true;   // Docker's layers aren't in $volumes at all; a partner's copies never
                    }
                }
            }
        } elseif (isset($devices[$id])) {
            $btrfsTargets[] = $devices[$id]['mount'];
        } else {
            throw new Problem('unknown_target', ['target' => $id]);
        }
    }
    // never a name of the engine's shape: it would count as Mr. Backupsy's (snapshot-lanes.php)
    snapshotRefuseEngineName($name, array_merge($zfsPerPool ? ['zfs'] : [], $btrfsTargets ? ['btrfs'] : []));

    $zfs = bin('zfs');
    $created = [];
    $failures = [];
    foreach ($zfsPerPool as $pool => $datasets) {
        $args = array_map(fn ($ds) => "$ds@$name", array_keys($datasets));
        [$exit, , $err] = run(array_merge([$zfs, 'snapshot'], $args), 120);   // atomic per pool
        if ($exit !== 0) {
            $failures[] = ['key' => 'create_failed', 'params' => ['target' => $pool, 'detail' => trim($err)]];
            logLine("Ms. Snapshotini: create on $pool failed: " . trim($err));
            continue;
        }
        logLine('Ms. Snapshotini: created ' . implode(', ', $args));
        foreach ($args as $x) {
            $created[] = "zfs:$x";
        }
        if ($hold) {
            [$exit, , $err] = run(array_merge([$zfs, 'hold', SNAPSHOT_HOLD_TAG], $args), 60);
            if ($exit !== 0) {
                $failures[] = ['key' => 'hold_failed', 'params' => ['target' => $pool, 'detail' => trim($err)]];
            }
        }
    }
    foreach ($btrfsTargets as $mount) {
        $dir = "$mount/" . SNAPSHOT_BTRFS_DIR;
        $target = "$dir/$name";
        if (!is_dir($dir) && !@mkdir($dir, 0755)) {
            $failures[] = ['key' => 'mkdir_failed', 'params' => ['path' => $dir]];
            continue;
        }
        if (file_exists($target)) {
            $failures[] = ['key' => 'name_exists', 'params' => ['name' => $name, 'target' => $mount]];
            continue;
        }
        [$exit, , $err] = run([bin('btrfs'), 'subvolume', 'snapshot', '-r', $mount, $target], 120);
        if ($exit !== 0) {
            $failures[] = ['key' => 'create_failed', 'params' => ['target' => $mount, 'detail' => trim($err)]];
            logLine("Ms. Snapshotini: btrfs snapshot $target failed: " . trim($err));
            continue;
        }
        logLine("Ms. Snapshotini: created $target (btrfs)");
        $created[] = "btrfs:$target";
    }

    $state = snapshotScan(false, $wake, $btrfsTargets);
    if ($made && $created) {
        snapshotMadeNote($created, $state);
        $state = snapshotScan(false, $wake);        // … and shown as hers at once
    }
    return ['ok' => true, 'created' => $created, 'failures' => $failures, 'state' => $state];
}

/**
 * $wake: the sleeping pools are listed fresh first (asked for on the page) — without it a snapshot on one is refused
 * (`pool_asleep`). A ZFS snapshot still mounted somewhere ZFS can't drop it by itself — inside a container's own mount
 * namespace (seen before `zfs destroy`), or a host automount `zfs destroy` answered «dataset is busy» for — is named
 * (`busy_in_container`, `busy_in_process`, `busy_on_host`, `busy_unknown`: snapshotMountsEverywhere()); the raw answer goes
 * to the log only. $free (the page's «Free and delete…», `snapshot.free_mounts`): those automounts are unmounted first —
 * inside a container or process through its namespace, never anything else (snapshotFreeMount()).
 * Whose it is decides too (snapshot-lanes.php, asked against this scan): several at once ($bulk — default: more than one
 * id) are only her own (`bulk_not_mine` for each that isn't); one of Mr. Backupsy's never while a backup runs
 * (`engine_running`), never his newest where he still backs up (`engine_newest`). Before every destroy a line in her
 * record says what is about to go («deleting»), and «kept» what then stayed: whoever is killed in between leaves no
 * snapshot the Night Watchman would call gone. $seen: snapshotSeen() — another one under the same name stays.
 */
function snapshotDelete(array $ids, bool $unmount = false, bool $wake = false, bool $free = false, ?bool $bulk = null, array $seen = [], bool $partnerOk = false): array
{
    // read btrfs targets fresh, so only what really exists gets deleted
    $mounts = snapshotBtrfsMountsOf($ids);
    $scan = snapshotScan(false, $wake, $mounts);
    $index = snapshotIndex($scan);
    $lanes = snapshotLaneCtx(snapshotAll($scan));
    $what = ($bulk ?? count($ids) > 1) ? 'bulk' : 'delete';
    $lanes['partner_ok'] = $partnerOk && $what === 'delete';       // one at a time, confirmed on the page
    $gated = [];                                                    // a partner's copies: destroyed behind the door's gate

    $failures = [];
    $perDataset = [];
    $zfsIds = [];
    $btrfsPaths = [];
    foreach ($ids as $id) {
        $s = $index[$id] ?? null;
        $short = snapshotShortId($id);
        if (!$s) {
            $failures[] = ['key' => 'snapshot_gone', 'params' => ['name' => $short]];
        } elseif (snapshotIsOther($s, $seen)) {
            $failures[] = ['key' => 'snapshot_other', 'params' => ['name' => $short]];
        } elseif (!empty($s['asleep'])) {
            $failures[] = ['key' => 'pool_asleep', 'params' => ['name' => $short, 'pool' => (string) $s['pool']]];
        } elseif ($s['docker']) {
            $failures[] = ['key' => 'docker_layer', 'params' => ['name' => $short]];
        } elseif ($s['fs'] === 'vm') {
            $failures[] = ['key' => 'vm_managed_by_unraid', 'params' => ['name' => $short]];
        } elseif (snapshotPartnerLocked($s) && ($refused = snapshotPartnerRefusal($s, $what, $lanes)) !== null) {
            $failures[] = $refused + ['id' => $id];
        } elseif (($refused = snapshotLaneRefusal($s, $what, $lanes)) !== null) {
            $failures[] = $refused + ['id' => $id];
        } elseif ($s['holds']) {
            $failures[] = ['key' => 'held', 'params' => ['name' => $short, 'holds' => implode(', ', $s['holds'])]];
        } elseif ($s['clones']) {
            $failures[] = ['key' => 'has_clones', 'params' => ['name' => $short, 'clones' => implode(', ', $s['clones'])]];
        } else {
            // zfs destroy handles .zfs/snapshot automounts itself (mostly — see above), fixed mounts it doesn't
            $fixed = snapshotFixedMounts($s);
            // a partner's copy somebody mounted (Mr. Restori's look into it): never unmounted by her, whatever the request says
            if ($fixed && (!$unmount || snapshotPartnerLocked($s))) {
                $failures[] = ['key' => 'mounted', 'params' => ['name' => $short, 'paths' => implode(', ', $fixed)]];
                continue;
            }
            if (snapshotPartnerLocked($s)) {
                $gated[(string) $s['ds']] = (string) ($s['partner']['name'] ?? $s['partner']['id'] ?? PARTNER_PARENT);
            }
            if ($fixed) {
                try {
                    snapshotUnmount($s);
                } catch (Problem $p) {
                    $failures[] = ['key' => $p->key, 'params' => $p->params + ['name' => $short]];
                    continue;
                }
            }
            if ($s['fs'] === 'zfs') {
                $zfsIds[$id] = $s;
            } elseif ($s['fs'] === 'btrfs') {
                $btrfsPaths[] = $s['path'];
            }
        }
    }

    // where else they are mounted: in a container's or a process's own namespace zfs destroy can't reach them — said before it is asked
    $where = $zfsIds ? snapshotMountsNow() : [];
    foreach ($zfsIds as $id => $s) {
        $here = array_values(array_filter($where, fn (array $m): bool => $m['ds'] === $s['ds'] && $m['name'] === $s['name']));
        $inside = array_values(array_filter($here, fn (array $m): bool => $m['where'] !== 'host'));
        if ($free) {
            try {
                foreach ($here as $m) {
                    if ($m['auto']) {
                        snapshotFreeMount($m);
                    }
                }
            } catch (Problem $p) {
                $failures[] = ['key' => $p->key, 'params' => $p->params + ['name' => snapshotShortId($id)], 'id' => $id];
                continue;
            }
            $inside = array_values(array_filter($inside, fn (array $m): bool => !$m['auto']));     // a mount by hand stays
        }
        if ($inside) {
            $failures[] = snapshotBusyFailure($id, $free ? $inside : $here);     // freed: only what is left
            continue;
        }
        $perDataset[$s['ds']][] = $s['name'];
    }

    $zfs = $GLOBALS['snapshotHost']['zfs'] ?? bin('zfs');
    foreach ($perDataset as $ds => $names) {
        // a partner's copy: only behind the door's gate — no receive, no send-back, no interrupted transfer of that unit
        $gate = null;
        if (isset($gated[$ds]) && ($ticket = snapshotPartnerTicket((string) $ds)) !== null) {
            foreach ($names as $name) {
                $failures[] = ['key' => 'partner_ticket', 'id' => "zfs:$ds@$name", 'params' => ['name' => "$ds@$name", 'partner' => $gated[$ds], 'server' => $ticket['name'], 'until' => $ticket['until'],
                    'detail' => "$ds@$name — a restore ticket hands the copies of partner {$gated[$ds]} to the new server {$ticket['name']} until {$ticket['until']}: nothing of them is deleted meanwhile"]];
            }
            continue;
        }
        if (isset($gated[$ds]) && ($gate = snapshotPartnerGate((string) $ds, (string) $zfs)) === null) {
            foreach ($names as $name) {
                $failures[] = ['key' => 'partner_transfer', 'id' => "zfs:$ds@$name", 'params' => ['name' => "$ds@$name", 'partner' => $gated[$ds],
                    'detail' => "$ds@$name — a transfer of partner {$gated[$ds]} for this copy runs or waits to go on: nothing of it is deleted meanwhile"]];
            }
            continue;
        }
        // a copy's most recent snapshot: only from a copy nobody wrote into — its head goes back right after (below)
        $head = [];
        if ($gate !== null && count($names) === 1) {
            $head = snapshotPartnerHead((string) $ds, (string) $names[0], $gated[$ds], (string) $zfs);
            if (isset($head['refuse'])) {
                $failures[] = $head['refuse'] + ['id' => "zfs:$ds@{$names[0]}"];
                snapshotPartnerGateFree($gate);
                continue;
            }
        }
        foreach (array_chunk($names, 100) as $batch) {
            // one `zfs destroy ds@a,b,c` is all or nothing: the busy ones are named and taken out, the rest asked again —
            // up to SNAPSHOT_DESTROY_TRIES times; what is still left then is said, never silently kept
            $said = false;
            for ($try = 0; $batch && $try < SNAPSHOT_DESTROY_TRIES; $try++) {
                $arg = "$ds@" . implode(',', $batch);
                snapshotRecord(['do' => 'deleting', 'fs' => 'zfs', 'ds' => $ds, 'names' => array_values($batch)]);
                [$exit, , $err] = run([$zfs, 'destroy', $arg], 600);
                if ($exit !== 0 && ($stayed = snapshotStillThere($zfs, $ds, $batch))) {
                    // «kept» only for those still there: one somebody else destroyed meanwhile (a plan's retention and
                    // the job on the same snapshot) is gone all the same — its «deleted» fact stands
                    snapshotRecord(['do' => 'kept', 'fs' => 'zfs', 'ds' => $ds, 'names' => $stayed]);
                }
                if ($exit === 0) {
                    snapshotRecord(['do' => 'deleted', 'fs' => 'zfs', 'ds' => $ds, 'names' => array_values($batch)]);
                    logLine("Deleted: $arg");
                    $said = true;
                    break;
                }
                logLine("Ms. Snapshotini: delete failed: $arg — " . trim($err));
                $busy = snapshotBusyNames($err, $ds, $batch);
                if (!$busy) {
                    $failures[] = ['key' => 'command_failed', 'params' => ['detail' => trim($err)]];
                    $said = true;
                    break;
                }
                $now = snapshotMountsNow();
                foreach ($busy as $name) {
                    $id = "zfs:$ds@$name";
                    $failures[] = snapshotBusyFailure($id, array_values(array_filter($now, fn (array $m): bool => $m['ds'] === $ds && $m['name'] === $name)));
                }
                $batch = array_values(array_diff($batch, $busy));
            }
            if (!$said && $batch) {
                $left = "$ds@" . implode(',', $batch);
                $failures[] = ['key' => 'command_failed', 'params' => ['detail' => "$left: not deleted — zfs destroy kept answering «dataset is busy» for others"]];
                logLine("Ms. Snapshotini: not deleted after " . SNAPSHOT_DESTROY_TRIES . " tries: $left");
            }
        }
        if ($gate !== null) {
            if (isset($head['onto']) && ($left = snapshotPartnerHeadBack((string) $ds, (string) $names[0], $head['onto'], $gated[$ds], (string) $zfs)) !== null) {
                $failures[] = $left + ['id' => "zfs:$ds@{$names[0]}"];
            }
            snapshotPartnerGateFree($gate);
        }
    }
    foreach ($btrfsPaths as $path) {
        snapshotRecord(['do' => 'deleting', 'fs' => 'btrfs', 'path' => $path]);
        [$exit, , $err] = run([bin('btrfs'), 'subvolume', 'delete', $path], 300);
        if ($exit !== 0) {
            clearstatcache(true, $path);
            if (file_exists($path) || is_link($path)) {     // still there (its disk is awake: the delete just ran on it)
                snapshotRecord(['do' => 'kept', 'fs' => 'btrfs', 'path' => $path]);
            }
            $failures[] = ['key' => 'command_failed', 'params' => ['detail' => "$path: " . trim($err)]];
            logLine("Ms. Snapshotini: delete failed: $path — " . trim($err));
        } else {
            snapshotRecord(['do' => 'deleted', 'fs' => 'btrfs', 'path' => $path]);
            logLine("Deleted: $path (btrfs)");
        }
    }

    $state = snapshotScan(false, $wake, $mounts);
    $still = snapshotIndex($state);
    $deleted = [];
    foreach ($ids as $id) {
        if (isset($index[$id]) && empty($index[$id]['asleep']) && !isset($still[$id])) {
            $deleted[] = $id;
        }
    }
    return ['ok' => true, 'deleted' => $deleted, 'failures' => $failures, 'state' => $state];
}

/** snapshotMountsEverywhere() — the tests hand in their /proc and containers (`$GLOBALS['snapshotHost']`) */
function snapshotMountsNow(): array
{
    $host = $GLOBALS['snapshotHost'] ?? [];
    return snapshotMountsEverywhere($host['containers'] ?? null, $host['proc'] ?? '/proc');
}

/**
 * The snapshots `zfs destroy` named busy (of this dataset and batch only): «cannot destroy snapshot <ds>@<name>: dataset
 * is busy» — [] when it said something else
 *
 * @return list<string>
 */
function snapshotBusyNames(string $err, string $ds, array $batch): array
{
    $busy = [];
    foreach (explode("\n", $err) as $line) {
        if (preg_match('/^cannot destroy snapshot (.+)@([^@:\s]+): dataset is busy$/D', trim($line), $m) && $m[1] === $ds && in_array($m[2], $batch, true)) {
            $busy[$m[2]] = true;
        }
    }
    return array_keys($busy);
}

/**
 * Where a busy snapshot hangs, as a failure: inside a container (busy_in_container — its name and the path there), in
 * another process's mount namespace (busy_in_process — its name, pid and the path there), a host automount ZFS couldn't drop
 * (busy_on_host), or nothing to be seen (busy_unknown: a process may hold a file in it).
 * `free`: «Free and delete…» can help — an automount only (snapshotAutoPath()), never a mount someone made by hand.
 */
function snapshotBusyFailure(string $id, array $here): array
{
    $short = snapshotShortId($id);
    $inside = array_values(array_filter($here, fn (array $m): bool => $m['where'] === 'container'));
    $process = array_values(array_filter($here, fn (array $m): bool => $m['where'] === 'process'));
    $host = array_values(array_filter($here, fn (array $m): bool => $m['where'] === 'host'));
    if ($inside) {
        return ['key' => 'busy_in_container', 'id' => $id, 'free' => (bool) array_filter($inside, fn (array $m): bool => $m['auto']),
                'params' => ['name' => $short, 'container' => implode(', ', array_unique(array_column($inside, 'container'))),
                             'path' => implode(', ', array_column($inside, 'path'))]];
    }
    if ($process) {
        return ['key' => 'busy_in_process', 'id' => $id, 'free' => (bool) array_filter($process, fn (array $m): bool => $m['auto']),
                'params' => ['name' => $short, 'comm' => implode(', ', array_unique(array_column($process, 'comm'))),
                             'pid' => implode(', ', array_unique(array_column($process, 'pid'))),
                             'path' => implode(', ', array_column($process, 'path'))]];
    }
    if ($host) {
        return ['key' => 'busy_on_host', 'id' => $id, 'free' => (bool) array_filter($host, fn (array $m): bool => $m['auto']),
                'params' => ['name' => $short, 'path' => implode(', ', array_column($host, 'path'))]];
    }
    return ['key' => 'busy_unknown', 'id' => $id, 'free' => false, 'params' => ['name' => $short]];
}

/**
 * Unmounts one snapshot automount the reader found (snapshotMountsEverywhere()): on the host `umount <path>`, inside a
 * container or another process's namespace `nsenter --mount=/proc/<pid>/ns/mnt umount <path>` — what runs there keeps
 * running, nothing is written; plain umount, never -f or -l (a file still open in it stays a failure, said as one). The
 * path must be exactly <something>/.zfs/snapshot/<its name>; the pid is the reader's (never the request's), and the mount is
 * looked up in that process once more right before: gone with the container → container_gone; a process that ended is no
 * failure (`zfs destroy` then answers, and whoever else holds the namespace is named from a new look). Recorded in her
 * record (`freed`).
 */
function snapshotFreeMount(array $m): void
{
    $short = "{$m['ds']}@{$m['name']}";
    [$how, $err] = snapshotUnmountAuto($m);           // the shared unmount (agent/lib/mounts.php): the renames use it too
    if ($how === 'not_auto' || $how === 'gone') {
        return;                         // never a mount someone made by hand; gone by itself, or the process ended
    }
    if ($how === 'container_gone') {
        throw new Problem('container_gone', ['container' => (string) $m['container']]);
    }
    $comm = (string) ($m['comm'] ?? '?');
    $at = match ($m['where']) {
        'container' => "inside the container {$m['container']}",
        'process' => "inside the process $comm (pid {$m['pid']})",
        default => 'on the host',
    };
    if ($how !== 'done') {
        logLine("Ms. Snapshotini: could not unmount $short at {$m['path']} $at — $err");
        if ($m['where'] === 'process') {
            throw new Problem('free_failed_process', ['comm' => $comm, 'path' => $m['path']]);
        }
        throw new Problem($m['where'] === 'container' ? 'free_failed' : 'free_failed_host', ['container' => (string) $m['container'], 'path' => $m['path']]);
    }
    logLine("Ms. Snapshotini: unmounted $short at {$m['path']} $at, to delete it");
    snapshotRecord(['do' => 'freed', 'ds' => $m['ds'], 'name' => $m['name'], 'where' => $m['where'], 'container' => $m['container'], 'path' => $m['path']]
        + ($m['where'] === 'process' ? ['comm' => $comm, 'pid' => (int) $m['pid']] : []));
}

function snapshotRename(string $id, string $new, bool $wake = false, array $seen = []): array
{
    snapshotCheckName($new);
    $mounts = snapshotBtrfsMountsOf([$id]);
    $s = snapshotIndex(snapshotScan(false, $wake, $mounts))[$id] ?? null;
    if (!$s) {
        throw new Problem('snapshot_gone', ['name' => snapshotShortId($id)]);
    }
    snapshotRefuseOther($s, $seen);
    snapshotRefuseAsleep($s);
    snapshotRefusePartner($s);
    if ($s['docker'] || $s['fs'] === 'vm') {
        throw new Problem('cannot_rename');
    }
    // only her own: Mr. Backupsy's and another tool's keep their names (their retention and their next copy go by them)
    $lanes = snapshotLaneCtx([]);
    if (($refused = snapshotLaneRefusal($s, 'rename', $lanes)) !== null) {
        throw new Problem($refused['key'], $refused['params']);
    }
    if ($s['name'] === $new) {
        throw new Problem('same_name');
    }
    snapshotRefuseEngineName($new, [(string) $s['fs']]);       // … and none of hers ever takes one of his names
    if ($fixed = snapshotFixedMounts($s)) {
        throw new Problem('rename_mounted', ['paths' => implode(', ', $fixed)]);
    }

    if ($s['fs'] === 'zfs') {
        // every mount of it down first — an automount anywhere (zfsRenameFree(), agent/lib/mounts.php: renamed while still
        // listed for its automount, the next look at the new name can panic Unraid 7.4.0); what still holds it refuses
        if ($left = zfsRenameFree("{$s['ds']}@{$s['name']}", 'Ms. Snapshotini')) {
            $held = zfsRenameHeld("{$s['ds']}@{$s['name']}", $left);
            throw new Problem($held['key'], $held['params']);
        }
        [$exit, , $err] = run([bin('zfs'), 'rename', "{$s['ds']}@{$s['name']}", "{$s['ds']}@$new"], 60);
        if ($exit !== 0) {
            throw new Problem('command_failed', ['detail' => trim($err)]);
        }
        $newId = "zfs:{$s['ds']}@$new";
    } else {
        $target = dirname($s['path']) . "/$new";
        if (file_exists($target)) {
            throw new Problem('name_exists', ['name' => $new, 'target' => $s['ds']]);
        }
        if (!snapshotNoteRename((string) $s['path'], $target)) {      // its note goes by the path: both in one
            throw new Problem('rename_failed');
        }
        $newId = "btrfs:$target";
    }
    snapshotRecord(['do' => 'renamed', 'where' => $s['ds'], 'from' => $s['name'], 'to' => $new]);
    logLine("Renamed: {$s['ds']} {$s['name']} → $new");
    // it was hers and stays hers under the new name (a plan's own no longer reads as the plan's: noted as made here)
    snapshotMadeNote([$newId], snapshotScan(false, $wake, $mounts), $s['fs'] === 'btrfs' ? [(string) $s['path'] => substr($newId, 6)] : []);
    return ['ok' => true, 'id' => $newId, 'state' => snapshotScan(false, $wake, $mounts)];
}

function snapshotHold(string $id, bool $on, bool $wake = false, array $seen = []): array
{
    $s = snapshotIndex(snapshotScan(false, $wake))[$id] ?? null;
    if (!$s || $s['fs'] !== 'zfs' || $s['docker']) {
        throw new Problem('hold_zfs_only');
    }
    snapshotRefuseOther($s, $seen);
    snapshotRefuseAsleep($s);
    snapshotRefusePartner($s);
    // never a hold of hers on one of Mr. Backupsy's: his retention would fail on it every run. One she put there before
    // is still released here
    $lanes = snapshotLaneCtx([]);
    if ($on && ($refused = snapshotLaneRefusal($s, 'hold', $lanes)) !== null) {
        throw new Problem($refused['key'], $refused['params']);
    }
    $full = "{$s['ds']}@{$s['name']}";
    $ours = array_values(array_intersect($s['holds'], SNAPSHOT_HOLD_TAGS));
    if ($on && $ours) {
        throw new Problem('already_held');
    }
    if (!$on && !$ours) {
        throw new Problem('foreign_hold', ['holds' => implode(', ', $s['holds'])]);
    }
    $commands = $on
        ? [[bin('zfs'), 'hold', SNAPSHOT_HOLD_TAG, $full]]
        : array_map(fn ($tag) => [bin('zfs'), 'release', $tag, $full], $ours);
    foreach ($commands as $command) {
        [$exit, , $err] = run($command, 60);
        if ($exit !== 0) {
            throw new Problem('command_failed', ['detail' => trim($err)]);
        }
    }
    if (!$on) {
        snapshotRecord(['do' => 'released', 'ds' => $s['ds'], 'name' => $s['name']]);
    }
    logLine(($on ? 'Held: ' : 'Released: ') . $full);
    return ['ok' => true, 'state' => snapshotScan(false, $wake)];
}

// ===================================================================== her record of what she removed

/*
 * The night watchman takes what she deleted, released and renamed for no news. Her lines in the
 * office's log (Deleted:/Released:/Renamed: — they stay as they are, their shape is his interface too)
 * lie in the data folder, which the web server's user may write: a forged line there would hide a
 * deletion. So the same facts also go into a record only root can write — data/snapshot/deletes.jsonl
 * (a folder of root's own, 0700; the file 0600, one JSON object per line), appended under a lock (her
 * schedules run as a job of their own), never through a link; beyond SNAPSHOT_RECORD_MAX the file
 * becomes deletes.jsonl.1 (one older file kept). A record someone else could have written (Unraid's
 * «New Permissions» on appdata, say) is no record: it is set aside (deletes.jsonl.untrusted-<time>)
 * and a new one begins — the watchman never reads that one.
 *   {"t": <time>, "do": "deleted", "fs": "zfs", "ds": "<dataset>", "names": ["<snapshot>", …]}
 *   {"t": <time>, "do": "deleted", "fs": "btrfs", "path": "<snapshot folder>"}
 *   {"t": <time>, "do": "deleting", …}   the same two shapes, written BEFORE the destroy: what is about to go — a snapshot
 *                                         gone after it is hers even when nothing could write «deleted» any more (a job killed)
 *   {"t": <time>, "do": "kept", …}       the same two shapes, after a destroy that failed: those stayed (only what is still
 *                                         listed — one gone meanwhile by another's hand is not «kept»), the line before is void
 *   {"t": <time>, "do": "released", "ds": "<dataset>", "name": "<snapshot>"}
 *   {"t": <time>, "do": "renamed", "where": "<dataset or disk>", "from": "<old>", "to": "<new>"}
 *   {"t": <time>, "do": "freed", "ds": "<dataset>", "name": "<snapshot>", "where": "host|container|process", "container": <name|null>,
 *    "path": "<where it was mounted>"}   an automount unmounted to delete it («Free and delete…»); a process's also "comm", "pid"
 */
const SNAPSHOT_RECORD_MAX = 1024 * 1024;

/** Her record (tests point it elsewhere) */
/**
 * Those of $names still listed on $ds after a destroy that failed (one `zfs list` of the dataset's own snapshots). The
 * list can't be had: all of them — «kept» is the cautious word (the Night Watchman then excuses none of them).
 *
 * @param  list<string> $names
 * @return list<string>
 */
function snapshotStillThere(string $zfs, string $ds, array $names): array
{
    [$exit, $out] = run([$zfs, 'list', '-H', '-t', 'snapshot', '-o', 'name', '-d', '1', $ds], 120);
    if ($exit !== 0) {
        return array_values($names);
    }
    $there = [];
    foreach (explode("\n", $out) as $line) {
        $full = explode("\t", $line)[0];
        if (str_starts_with($full, "$ds@")) {
            $there[substr($full, strlen($ds) + 1)] = true;
        }
    }
    return array_values(array_filter($names, fn (string $n): bool => isset($there[$n])));
}

function snapshotRecordFile(): string
{
    return $GLOBALS['snapshotRecordFile'] ?? DATA_DIR . '/snapshot/deletes.jsonl';
}

/**
 * The record's folder of root's own and the record in it (created empty when missing, so the watchman
 * knows from now on that only the record counts). False when it can't be — then nothing is written.
 */
function snapshotRecordReady(?string $file = null): bool
{
    $file ??= snapshotRecordFile();
    $dir = dirname($file);
    clearstatcache();
    if (is_link($dir) || (file_exists($dir) && !is_dir($dir))) {
        return false;                       // never through a link
    }
    if (!is_dir($dir) && !@mkdir($dir, 0700)) {
        return false;
    }
    $st = @lstat($dir);
    if ($st && ($st['uid'] !== 0 || $st['gid'] !== 0 || ($st['mode'] & 0077))) {
        @lchown($dir, 0);
        @lchgrp($dir, 0);
        if (!is_link($dir)) {
            @chmod($dir, 0700);
        }
        clearstatcache();
        $st = @lstat($dir);
    }
    if (!$st || ($st['mode'] & 0170000) !== 0040000 || $st['uid'] !== 0 || ($st['mode'] & 0077)) {
        return false;
    }
    $f = @lstat($file);
    if ($f && (($f['mode'] & 0170000) !== 0100000 || $f['uid'] !== 0 || ($f['mode'] & 0077) || $f['nlink'] !== 1)) {
        // others could have written it: set aside, a new one begins
        $aside = "$file.untrusted-" . date('Ymd-His');
        for ($i = 2; file_exists($aside) || is_link($aside); $i++) {
            $aside = "$file.untrusted-" . date('Ymd-His') . "-$i";
        }
        if (!@rename($file, $aside)) {
            return false;
        }
        logLine("Ms. Snapshotini: her record $file could be written by others — set aside as " . basename($aside) . ', a new one begins');
        $f = false;
    }
    if (!$f) {
        $old = umask(0077);
        $h = @fopen($file, 'x');            // new, root's, 0600 from the start
        umask($old);
        if (!$h) {
            return false;
        }
        fclose($h);
    }
    return true;
}

/** One line in her record (see above); a record that can't be written is said in the log, the deletion stands */
function snapshotRecord(array $entry): void
{
    // her job for several at once asks first (snapshotBulkJob()): let go meanwhile, her folder is cleared away and never
    // made anew — what that piece still deletes is in her log lines, as the Night Watchman reads a let-go
    if (isset($GLOBALS['snapshotRecordHired']) && !($GLOBALS['snapshotRecordHired'])()) {
        return;
    }
    $file = snapshotRecordFile();
    if (!snapshotRecordReady($file)) {
        logLine("Ms. Snapshotini: could not write her record $file");
        return;
    }
    $line = jsonEncode(['t' => time()] + $entry) . "\n";
    $h = @fopen($file, 'a');                // in a folder only root can write: no link can be in the way
    if (!$h) {
        logLine("Ms. Snapshotini: could not write her record $file");
        return;
    }
    flock($h, LOCK_EX);
    $st = fstat($h);
    if ($st && $st['size'] + strlen($line) > SNAPSHOT_RECORD_MAX && @rename($file, "$file.1")) {
        flock($h, LOCK_UN);
        fclose($h);
        $old = umask(0077);
        $h = @fopen($file, 'a');            // a new one; whoever still holds the old one writes on into .1, which the watchman reads too
        umask($old);
        if (!$h) {
            logLine("Ms. Snapshotini: could not write her record $file");
            return;
        }
        flock($h, LOCK_EX);
    }
    fwrite($h, $line);
    fflush($h);
    flock($h, LOCK_UN);
    fclose($h);
}
