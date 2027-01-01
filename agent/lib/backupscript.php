<?php
declare(strict_types=1);

/*
 * The backup engine (unraid-backup), part of the office: code in backup/,
 * settings, state and logs in data/unraid-backup — the same rule as UB_DATA in
 * backup/lib/common.sh; the packages of apps and VMs in the backup place
 * (backupDumpsPath()). Mr. Backup runs it (agent/desks/backup.php).
 *
 * While it runs it mounts its snapshots under <mount_root> so Kopia can read
 * them. Those must not be unmounted, deleted or renamed in the meantime.
 */

define('BACKUP_SCRIPT_DIR', OFFICE_DIR . '/backup');
define('BACKUP_DATA_DIR', DATA_DIR . '/unraid-backup');
// … as the engine finds it itself (the plugin's DATA_DIR, usually through /mnt/user): what its runs are told (UB_DATA),
// so the paths it keeps in its state are the same whoever started it (cron or the office)
define('BACKUP_DATA_DIR_USER', DATA_DIR_USER . '/unraid-backup');
define('BACKUP_OFFICE_SHARE', 'UnraidSecretaryOffice');   // the office's share: one folder per desk (lib/common.sh UB_OFFICE_SHARE)
define('BACKUP_DESK_DIR', 'backup');
const BACKUP_STAGE_DIR = '/run/unraid-backup-stage';   // its private staging area
const BACKUP_PART_KEY  = '/^(base:[A-Za-z0-9._-]{1,64}|ds:[0-9]{1,20})$/D';     // a part a source misses (engine 2.87, parts-held.json)
const BACKUP_UNHELD_KEY = '/^sub:[A-Za-z0-9._-]{1,64}:[0-9a-f][0-9a-f-]{31,35}$/D';            // a folder no snapshot can hold (unheld.json): pool or disk and uuid
// the engine's ZFS snapshots: <snap_prefix>YYYYMMDD-HHMM (lib/common.sh UB_SNAP_PREFIX, section 10)
const BACKUP_SNAP_PREFIX        = 'uso-backup-';      // the default since engine 2.20
const BACKUP_SNAP_PREFIX_LEGACY = 'unraidbackup-';    // the default of engines 2.9-2.19: still the engine's
// reserved for the USB targets' own snapshots (engine 2.87: cfg_validate and snap_prefix_ok refuse it as a snap_prefix) - whatever
// carries it is Mr. Backupsy's, never a name another desk gives (Ms. Snapshotini's lanes)
const BACKUP_SNAP_PREFIX_USB    = 'uso-usb-';

/**
 * Is the backup script running right now? It holds an flock on state/lock for
 * the whole run. We only look that up in /proc/locks (flockHeld(), also through
 * shfs) and never take the lock ourselves — a run starting at that very moment
 * would give up otherwise.
 */
function backupScriptState(): array
{
    $state = ['found' => false, 'running' => false, 'since' => null, 'step' => null,
              'prefix' => null, 'prefixes' => [], 'mount_root' => null, 'keep_mounts' => false, 'dir' => null, 'settings' => []];
    $dir = BACKUP_SCRIPT_DIR;
    $data = BACKUP_DATA_DIR;
    if (!is_file("$dir/backup.sh")) {
        return $state;
    }
    $general = readCfg("$data/settings.ini", true)['general'] ?? [];
    $state['found'] = true;
    $state['dir'] = BACKUP_SCRIPT_DIR;
    $state['prefixes'] = backupSnapPrefixes(is_string($general['snap_prefix'] ?? null) ? $general['snap_prefix'] : null);
    $state['prefix'] = $state['prefixes'][0];        // what new snapshots are called
    $state['mount_root'] = $general['mount_root'] ?? null;
    $state['keep_mounts'] = ($general['keep_mounts'] ?? 'no') === 'yes';
    $state['settings'] = $general;
    if (flockHeld("$data/state/lock")) {
        $state['running'] = true;
        $state['since'] = @filemtime("$data/state/lock") ?: null;   // the one that takes the lock touches it (before 2.20: "exec 9>" truncated it)
        $state['step'] = lastLogStep("$data/logs/latest.log");
    }
    return $state;
}

/**
 * The prefixes of the engine's ZFS snapshots — the same rule as snap_prefix_resolve() in
 * backup/lib/common.sh: the first is what new snapshots are called. The old default unraidbackup- counts
 * as the default (engine 2.20): new snapshots get uso-backup-, the old ones stay the engine's and age out
 * by its retention, so both are listed. A prefix of the user's own stays alone.
 *
 * @return list<string>
 */
function backupSnapPrefixes(?string $configured): array
{
    $p = trim((string) $configured);
    if ($p === '' || $p === BACKUP_SNAP_PREFIX || $p === BACKUP_SNAP_PREFIX_LEGACY) {
        return [BACKUP_SNAP_PREFIX, BACKUP_SNAP_PREFIX_LEGACY];
    }
    return [$p];
}

/** The prefixes of the engine's ZFS snapshots on this server (its settings.ini) */
function backupEngineSnapPrefixes(): array
{
    $general = readCfg(BACKUP_DATA_DIR . '/settings.ini', true)['general'] ?? [];
    return backupSnapPrefixes(is_string($general['snap_prefix'] ?? null) ? $general['snap_prefix'] : null);
}

/**
 * Is this one of the engine's snapshot names? ZFS (and anything else): exactly <prefix>YYYYMMDD-HHMM for
 * one of $prefixes (backupSnapPrefixes()) — never anything looser (snap_is_ours() in lib/common.sh);
 * btrfs: also its folders YYYYMMDD-HHMM. The name only, without dataset@.
 *
 * @param list<string> $prefixes
 */
function backupIsEngineSnap(string $name, array $prefixes, string $fs = 'zfs'): bool
{
    if ($fs === 'btrfs' && preg_match('/^\d{8}-\d{4}$/D', $name)) {
        return true;
    }
    foreach ($prefixes as $p) {
        if (is_string($p) && $p !== '' && str_starts_with($name, $p) && preg_match('/^\d{8}-\d{4}$/D', substr($name, strlen($p)))) {
            return true;
        }
    }
    return false;
}

/** Who may hold the engine's lock (engine 2.20): a run of the engine by its mode, the setup, a restore, anybody else */
const BACKUP_HOLDERS = ['backup', 'check', 'dryrun', 'setup', 'restore', 'other'];

/**
 * Who holds the engine's lock (state/lock) right now — null while nobody does. Since engine 2.20
 * whoever takes it notes itself in state/lock-holder.json (backup/README.md, "When the lock is
 * busy"): backup.sh, setup.sh, Mr. Restori's restore jobs. The lock stays the truth; the note
 * counts only while its pid lives — for backup.sh and setup.sh only while that pid runs the script.
 * Without a note that counts, a run status.json calls running while its pid runs backup.sh is the
 * holder (an engine before 2.20 writes no note); anybody else is "other".
 *
 * @return array{holder:string, mode:string, what:string, run:string, pid:int, started:int}|null
 *         holder: backup | check | dryrun (a run of the engine, by its mode) | setup | restore | other
 */
function backupLockHolder(?string $data = null): ?array
{
    $data ??= BACKUP_DATA_DIR;
    if (!flockHeld("$data/state/lock")) {
        return null;
    }
    $holder = backupHolderNote(readJson("$data/state/lock-holder.json"));
    if ($holder['pid'] === 0) {
        $status = readJson("$data/state/status.json");
        if (($status['result'] ?? '') === 'running') {
            $fromStatus = backupHolderNote(['holder' => 'backup'] + array_intersect_key($status, ['mode' => 1, 'run' => 1, 'pid' => 1, 'started' => 1]));
            if ($fromStatus['holder'] !== 'other') {
                return $fromStatus;
            }
        }
    }
    return $holder;
}

/**
 * A command of a job of its own (du, find) that reads on a pool, quietly and with an end ($time seconds: then 124). It holds folders open there,
 * so the array stop has to be able to end it: RUN_DIR/<$mark> names this job (agent.sh drill_release, as for the drill), its TERM ends the
 * command before the job goes - and once the array is being stopped it neither begins nor goes on ($ended). $stopping: the tests'.
 *
 * @param list<string> $cmd
 * @return array{0: int, 1: string, 2: string} exit code (-1: not run to its end), what it said, its errors
 */
function poolRead(string $mark, array $cmd, int $time, ?callable $stopping = null, bool &$ended = false): array
{
    $stopping ??= fn (): bool => !officeSharesKnown();
    $mark = ($GLOBALS['cacheRunDir'] ?? RUN_DIR) . "/$mark";
    $ended = false;
    $was = [];
    foreach (function_exists('pcntl_signal') ? [SIGTERM, SIGINT, SIGHUP] : [] as $sig) {
        $was[$sig] = pcntl_signal_get_handler($sig);
        pcntl_signal($sig, function () use (&$ended): void { $ended = true; });
    }
    $async = $was ? pcntl_async_signals(true) : false;
    $said = [1 => '', 2 => ''];
    $code = -1;
    $p = null;
    $pipes = [];
    $hear = function (array $pipes) use (&$said): void {
        foreach ($pipes as $n => $pipe) {
            while (($x = fread($pipe, 65536)) !== false && $x !== '') {
                $said[$n] = strlen($said[$n]) < 1 << 20 ? $said[$n] . $x : $said[$n];
            }
        }
    };
    try {
        @mkdir(dirname($mark), 0700, true);
        writeAtomic($mark, getmypid() . "\n", 0600, 0, 0);          // before it begins: from here on a stop finds it
        $ended = $ended || $stopping();
        $p = $ended ? false : proc_open($cmd, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, '/',
            ['PATH' => '/usr/local/sbin:/usr/sbin:/sbin:/usr/local/bin:/usr/bin:/bin', 'LC_ALL' => 'C']);
        array_map(fn ($pipe) => stream_set_blocking($pipe, false), $pipes);
        $until = hrtime(true) + $time * 1e9;
        $look = 0;
        while (is_resource($p)) {
            $st = proc_get_status($p);
            $hear($pipes);
            if (!$st['running']) {
                $code = $st['exitcode'];
                break;
            }
            $ended = $ended || (++$look % 10 === 0 && $stopping());
            if ($ended || hrtime(true) > $until) {
                $code = $ended ? -1 : 124;
                break;
            }
            usleep($look < 20 ? 10000 : 100000);
        }
    } catch (Throwable $e) {
        logLine("Mr. Backup: $cmd[0] on a pool not run: " . $e->getMessage());
    } finally {
        if (is_resource($p)) {
            if (proc_get_status($p)['running']) {
                proc_terminate($p, SIGTERM);
                runDied($p) || proc_terminate($p, SIGKILL);
            }
            array_map('fclose', $pipes);
            if (runDied($p)) {                  // (one that waits in the kernel for a dead disk is never waited for)
                proc_close($p);
            }
        }
        @unlink($mark);
        foreach ($was as $sig => $h) {
            pcntl_signal($sig, $h);
        }
        if ($was) {
            pcntl_async_signals($async);
        }
    }
    return [$code, $said[1], $said[2]];
}

/** What a lock-holder.json says, checked against the running processes (see backupLockHolder()) */
function backupHolderNote(?array $note): array
{
    $out = ['holder' => 'other', 'mode' => '', 'what' => '', 'run' => '', 'pid' => 0, 'started' => 0];
    $pid = is_int($note['pid'] ?? null) ? $note['pid'] : 0;
    if ($pid <= 1 || !is_dir("/proc/$pid")) {
        return $out;
    }
    $text = fn (mixed $v): string => is_string($v) ? mb_substr(trim((string) preg_replace('/[\x00-\x1f\x7f]+/', ' ', $v)), 0, 80) : '';
    $holder = (string) ($note['holder'] ?? '');
    $mode = $text($note['mode'] ?? '');
    $script = ['backup' => 'backup.sh', 'setup' => 'setup.sh'][$holder] ?? null;
    if ($script !== null) {
        $runs = false;
        foreach (array_slice(explode("\0", (string) @file_get_contents("/proc/$pid/cmdline")), 0, 4) as $arg) {
            $runs = $runs || $arg === $script || str_ends_with($arg, "/$script");
        }
        if (!$runs) {
            return $out;             // the pid lives on in another program: an old note
        }
    }
    $out['holder'] = match ($holder) {
        'backup'  => in_array($mode, ['check', 'dryrun'], true) ? $mode : 'backup',
        'setup', 'restore' => $holder,
        default   => 'other',
    };
    $out['mode'] = $mode;
    $out['what'] = $text($note['what'] ?? '');
    $out['run'] = is_string($note['run'] ?? null) && preg_match('/^\d{8}-\d{4}$/D', $note['run']) ? $note['run'] : '';
    $out['pid'] = $pid;
    $out['started'] = is_int($note['started'] ?? null) && $note['started'] > 0 ? $note['started'] : 0;
    return $out;
}

/**
 * A run that found the lock busy (engine 2.20: state/skipped.json, and the history.jsonl lines with
 * "result": "skipped"), in the shape the office shows — null for anything else. Engine 2.82: a scheduled start
 * without settings.ini (reason settings_missing) — one line that counts on: `count` starts, the first `first`, the
 * newest `time`; no holder (kind other). Any other line: reason skipped_busy_<kind>, count 1, first = time.
 *
 * @return array{run:string, mode:string, time:int, reason:string, count:int, first:int, holder:array}|null
 */
function backupSkipRow(mixed $j): ?array
{
    if (!is_array($j) || ($j['result'] ?? '') !== 'skipped') {
        return null;
    }
    $text = fn (mixed $v): string => is_string($v) ? mb_substr(trim((string) preg_replace('/[\x00-\x1f\x7f]+/', ' ', $v)), 0, 80) : '';
    $h = is_array($j['holder'] ?? null) ? $j['holder'] : [];
    $kind = in_array($h['kind'] ?? null, BACKUP_HOLDERS, true) ? $h['kind'] : 'other';
    $run = fn (mixed $v): string => is_string($v) && preg_match('/^\d{8}-\d{4}$/D', $v) ? $v : '';
    $time = (int) ($j['time'] ?? $j['started'] ?? 0);
    $unset = ($j['reason'] ?? null) === 'settings_missing';
    return [
        'run'    => $run($j['run'] ?? null),
        'mode'   => in_array($j['mode'] ?? null, ['backup', 'check', 'dryrun'], true) ? $j['mode'] : 'backup',
        'time'   => $time,
        'reason' => $unset ? 'settings_missing' : "skipped_busy_$kind",
        'count'  => $unset && is_int($j['count'] ?? null) && $j['count'] >= 1 ? $j['count'] : 1,
        'first'  => $unset && is_int($j['first'] ?? null) && $j['first'] > 0 && $j['first'] <= $time ? $j['first'] : $time,
        'holder' => [
            'kind'    => $kind,
            'mode'    => $text($h['mode'] ?? ''),
            'what'    => $text($h['what'] ?? ''),
            'run'     => $run($h['run'] ?? null),
            'started' => (int) ($h['started'] ?? 0),
            'phase'   => $text($h['phase'] ?? ''),
            'current' => $text($h['current'] ?? ''),
        ],
    ];
}

/**
 * The backup place in a share — the same rule as the engine's dumps_path(): <share>/unraid-backup,
 * in the office's share <share>/backup. Since engine 2.18 it holds the packages (apps/, vms/,
 * server/, flash/), before that one folder per run.
 */
function backupDumpsPath(string $share): ?string
{
    if ($share === '') {
        return null;
    }
    return $share === BACKUP_OFFICE_SHARE ? "/mnt/user/$share/" . BACKUP_DESK_DIR : "/mnt/user/$share/unraid-backup";
}

/**
 * Which share holds the backup place: settings.ini's dumps_share — or, when the settings are gone (B42: settings.ini
 * deleted; a scheduled start then starts no run, engine 2.82) but the engine has run here, where its last runs wrote their
 * packages (status.json, last-run.json, then the newest of history.jsonl's last lines: packages.base, only in exactly the
 * shape backupDumpsPath() makes), else the office's own share. Never set up (no settings, no run): the office's own share
 * when an engine's packages lie there (backupPlaceHere(): a new server whose share was fetched back from offsite first, as
 * «Onto a new server» says), else none. The one
 * rule for every reader of the place (Mr. Backupsy's packages, Mr. Restori's place, the shares the place isn't, Ms.
 * Dustdevil's kept names, the Night Watchman's office shares); what writes there (setting a package aside, a let-go) and
 * what describes the setup (backupProtectionSet(): what the engine does as set; the partner units it sends) still go by
 * the settings alone. $data: the engine's data folder.
 *
 * @return array{share: string, from: string}  from: settings | last_run | office_share | packages
 */
function backupPlaceShare(array $settings, string $data = BACKUP_DATA_DIR): array
{
    $share = (string) backupSetting($settings, 'general', 'dumps_share', '');
    $st = "$data/state";
    if ($share !== '' || (!is_file("$st/history.jsonl") && !is_file("$st/last-run.json"))) {
        return !$settings && backupPlaceHere() ? ['share' => BACKUP_OFFICE_SHARE, 'from' => 'packages'] : ['share' => $share, 'from' => 'settings'];
    }
    $bases = [readJson("$st/status.json")['packages']['base'] ?? null, readJson("$st/last-run.json")['packages']['base'] ?? null];
    $size = (int) @filesize("$st/history.jsonl");
    $tail = (string) @file_get_contents("$st/history.jsonl", false, null, max(0, $size - (256 << 10)));
    foreach (array_reverse(explode("\n", $tail)) as $line) {
        $b = json_decode($line, true)['packages']['base'] ?? null;
        if (is_string($b)) {
            $bases[] = $b;
            break;
        }
    }
    foreach ($bases as $b) {
        if (is_string($b) && preg_match('#^/mnt/user/([^/]+)/#', $b, $m) && preg_match('/^[\w .-]{1,64}$/uD', $m[1]) && $m[1][0] !== '.'
            && backupDumpsPath($m[1]) === $b) {
            return ['share' => $m[1], 'from' => 'last_run'];
        }
    }
    return ['share' => BACKUP_OFFICE_SHARE, 'from' => 'office_share'];
}

/**
 * Do an engine's packages lie in the office's own share? Told by server/run.json in exactly the engine's shape: a run swaps
 * server/ in last, so it stands for a place a run wrote to its end — never a folder's name, an empty place or one whose
 * server/ isn't back yet. Looked for on the awake pools and disks themselves (a path through /mnt/user may wake every disk
 * of the share). Not found while one sleeps: as the two desks that show the packages last saw it (their state files), so a
 * disk falling asleep takes nothing off the page. OFFICE_PLACE_MNT: the tests' (never the live server's own place).
 */
function backupPlaceHere(): bool
{
    ['awake' => $awake, 'asleep' => $unseen] = backupPlaceSpots();
    foreach ($awake as $dir) {
        $run = readJson("$dir/server/run.json");
        if (($run['interface'] ?? null) === 1 && ($run['kind'] ?? null) === 'server' && is_string($run['engine'] ?? null)
            && is_string($run['run'] ?? null) && preg_match('/^\d{8}-\d{4}$/D', $run['run'])) {
            return true;
        }
    }
    return $unseen && in_array('packages', [readJson(deskFile('restore'))['place']['from'] ?? null, readJson(deskFile('backup'))['packages']['from'] ?? null], true);
}

/**
 * Where an engine's packages could lie in the office's own share: the place's folder on each awake pool and disk
 * (name => path, there or not), and the names of those asleep, which nobody looks into.
 * $mounts: the tests' mount table.
 *
 * @return array{awake: array<string, string>, asleep: list<string>}
 */
function backupPlaceSpots(?array $mounts = null): array
{
    $mnt = getenv('OFFICE_PLACE_MNT') ?: '/mnt';
    $asleep = sleepingDisks();
    $out = ['awake' => [], 'asleep' => []];
    foreach ($mounts ?? mountTable() as $m) {
        $base = dirname($m['mount']) === $mnt ? basename($m['mount']) : '';
        if ($base === '' || in_array($base, ['user', 'user0', 'disks', 'remotes', 'addons', 'rootshare'], true)) {
            continue;
        }
        if (baseAsleep($base, $asleep)) {
            $out['asleep'][] = $base;
        } else {
            $out['awake'][$base] = "$mnt/$base/" . BACKUP_OFFICE_SHARE . '/' . BACKUP_DESK_DIR;
        }
    }
    sort($out['asleep'], SORT_NATURAL);
    return $out;
}

/**
 * What lies in a backup place, as a stamp: changes when a package comes, goes or is written anew, also one whose folder was
 * there before its manifest (a copy from offsite that is still running). Only names, times and sizes; no file is read.
 */
function backupPackagesStamp(string $base): string
{
    clearstatcache();
    $at = function (string $p): string {
        $st = @stat($p);
        return $st ? $st['mtime'] . ':' . $st['size'] : '-';
    };
    $parts = array_map(fn ($p) => $at("$base/$p"), ['', 'apps', 'vms', 'flash', 'flash/manifest.json', 'flash/flash.tar.gz', 'server', 'server/run.json', 'server/settings.ini']);
    foreach (['apps', 'vms'] as $sub) {
        foreach (is_dir("$base/$sub") ? (@scandir("$base/$sub") ?: []) : [] as $n) {
            if ($n[0] !== '.') {
                $parts[] = "$sub/$n:" . $at("$base/$sub/$n") . ':' . $at("$base/$sub/$n/manifest.json");
            }
        }
    }
    return md5(implode('|', $parts));
}

/**
 * The stamp of the office's own share on this server's awake pools and disks, for the two desks that wait for packages
 * while Mr. Backupsy was never set up here. A pool or disk asleep is only named, never touched.
 */
function backupPlaceStamp(?array $mounts = null): string
{
    ['awake' => $awake, 'asleep' => $asleep] = backupPlaceSpots($mounts);
    $parts = ['asleep:' . implode(',', $asleep)];
    foreach ($awake as $base => $dir) {
        if (is_dir($dir)) {
            $parts[] = "$base:" . backupPackagesStamp($dir);
        }
    }
    return implode('|', $parts);
}

/** Was an engine ever set up or run here? Its settings, or a run's traces (two or three stats). */
function backupEverSet(string $data = BACKUP_DATA_DIR): bool
{
    clearstatcache();
    return is_file("$data/settings.ini") || is_file("$data/state/history.jsonl") || is_file("$data/state/last-run.json");
}

/** The non-secret facts of a Kopia repository.config, ['connected' => false] without one — the Consultant and Mr. Restori show them */
function kopiaRepoFacts(string $file): array
{
    clearstatcache(true, $file);
    if (!is_file($file)) {
        return ['connected' => false];
    }
    $j = json_decode((string) @file_get_contents($file, false, null, 0, 1 << 16), true);
    $s = is_array($j['storage']['config'] ?? null) ? $j['storage']['config'] : [];
    $str = fn ($v) => is_string($v) && $v !== '' && strlen($v) <= 512 && !preg_match('/[\x00-\x1f\x7f]/', $v) ? $v : null;
    $user = $str($j['username'] ?? null);
    $host = $str($j['hostname'] ?? null);
    return ['connected' => true, 'type' => $str($j['storage']['type'] ?? null)] + array_filter([
        'bucket' => $str($s['bucket'] ?? null), 'endpoint' => $str($s['endpoint'] ?? null), 'region' => $str($s['region'] ?? null),
        'prefix' => $str($s['prefix'] ?? null), 'path' => $str($s['path'] ?? null),
        'client' => $user !== null && $host !== null ? "$user@$host" : null,
        // plain HTTP to the storage (S3 «doNotUseTLS»): the KopiaUI needs its tick for it when connecting again
        'http' => ($s['doNotUseTLS'] ?? null) === true ? true : null,
    ], fn ($v) => $v !== null);
}

/** Where the backup script mounts things */
function backupScriptRoots(array $state): array
{
    return array_values(array_filter([$state['mount_root'] ?? null, BACKUP_STAGE_DIR]));
}

function inBackupRoots(string $path, array $roots): bool
{
    foreach ($roots as $root) {
        if (under($path, $root)) {
            return true;
        }
    }
    return false;
}

/**
 * Does anybody hold an flock on this file? Looked up in /proc/locks, never by taking the lock: a run of the engine
 * starting that very moment takes it with `flock -n` and would skip the night. The PID in /proc/locks is the one that
 * took the lock — it may be long gone while backup.sh keeps the inherited handle. So only the entry itself counts.
 *
 * Through shfs (/mnt/user/… of a share that isn't exclusive — a partner test server's appdata, 2026-10-08) the lock lies on the
 * disk's or pool's file: FUSE hands the flock down, and /proc/locks names that file (`00:28:266`), never the inode
 * stat() shows through /mnt/user. shfs numbers its inodes (st_dev << 48) | st_ino of the file behind (Unraid 7.3.2,
 * seen on ZFS and btrfs, on two test servers), so that file's id is looked for too — when the device it names is mounted
 * (/proc/self/mountinfo). A FUSE file whose number doesn't name a mounted device (another scheme) is probed instead:
 * a non-blocking shared flock on a read-only handle, let go at once (flockProbe()).
 * $st and $mountinfo: the tests' (a file as shfs would show it).
 */
function flockHeld(string $file, ?array $st = null, ?string $mountinfo = null): bool
{
    $st ??= @stat($file) ?: null;
    if (!$st) {
        return false;
    }
    $look = flockIds($st, $mountinfo);
    foreach (@file('/proc/locks', FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        if (preg_match('/^\d+:\s+FLOCK\s+\S+\s+\S+\s+\d+\s+(\S+)\s/', $line, $m) && in_array($m[1], $look['ids'], true)) {
            return true;
        }
    }
    return $look['probe'] && flockProbe($file);
}

/** A device and an inode the way /proc/locks writes them (MAJOR:MINOR:INODE, the numbers in hex but the inode) */
function flockId(int $dev, int $ino): string
{
    return sprintf('%02x:%02x:%d', (($dev >> 8) & 0xfff) | (($dev >> 32) & ~0xfff), ($dev & 0xff) | (($dev >> 12) & ~0xff), $ino);
}

/**
 * What to look for in /proc/locks for a file stat() saw: its own id, and for a file on shfs the one of the file behind it
 * (see flockHeld()); `probe` when it lies on FUSE and its number names no mounted device.
 *
 * @param  array{dev:int, ino:int} $st
 * @param  ?string $mountinfo  /proc/self/mountinfo (the tests' own)
 * @return array{ids: list<string>, probe: bool}
 */
function flockIds(array $st, ?string $mountinfo = null): array
{
    $ids = [flockId($st['dev'], $st['ino'])];
    $major = (($st['dev'] >> 8) & 0xfff) | (($st['dev'] >> 32) & ~0xfff);
    if ($major !== 0) {
        return ['ids' => $ids, 'probe' => false];    // a block device: never FUSE
    }
    $mounts = [];
    foreach (explode("\n", $mountinfo ?? (string) @file_get_contents('/proc/self/mountinfo')) as $line) {
        // 59 44 0:52 / /mnt/user rw,… shared:15 - fuse.shfs shfs rw,…
        if (preg_match('/^\d+ \d+ (\d+):(\d+) .* - (\S+) /', $line, $m)) {
            $mounts[sprintf('%02x:%02x', (int) $m[1], (int) $m[2])] = $m[3];
        }
    }
    $fs = $mounts[substr($ids[0], 0, strrpos($ids[0], ':'))] ?? '';
    if (!str_starts_with($fs, 'fuse')) {
        return ['ids' => $ids, 'probe' => false];
    }
    $behind = flockId(($st['ino'] >> 48) & 0xffff, $st['ino'] & 0xffffffffffff);
    if ($st['ino'] >> 48 !== 0 && isset($mounts[substr($behind, 0, strrpos($behind, ':'))])) {
        $ids[] = $behind;
        return ['ids' => $ids, 'probe' => false];
    }
    return ['ids' => $ids, 'probe' => true];
}

/**
 * Is the flock on this file held? Asked by taking a shared one without waiting on a read-only handle, and letting go
 * at once — only where /proc/locks can't tell (flockIds()): a run taking the lock at that very moment would find it busy.
 */
function flockProbe(string $file): bool
{
    $h = @fopen($file, 'r');
    if (!$h) {
        return false;
    }
    $free = flock($h, LOCK_SH | LOCK_NB, $busy);
    if ($free) {
        flock($h, LOCK_UN);
    }
    fclose($h);
    return !$free && (bool) $busy;
}

/**
 * The running backup's step in the office's words (D-F6, 2026-10-19): the status file's coded phase (state/status.json
 * next to the log's folder) as Mr. Backupsy's step (his desk.js STEPS), from his words step.<step> in the office's last
 * language - null when the status file names no phase of a run going on. Never a raw log line: up to 1.66.8 this was the
 * log's last line, English on every page (Ms. Dustdevil's «Where is what»). The name stays for its callers.
 */
function lastLogStep(string $log): ?string
{
    static $steps = ['prepare' => ['start', 'inventory'], 'dumps' => ['vm_shutdown', 'maintenance', 'manifest', 'stopping_apps', 'dumps'],
                     'snapshots' => ['stopping', 'vms', 'snapshots', 'starting'], 'partner' => ['partner'], 'kopia' => ['mounting', 'kopia'],
                     'finish' => ['unmounting', 'cleanup', 'aborting', 'done']];
    $status = readJson(dirname($log, 2) . '/state/status.json');
    $phase = is_array($status) && ($status['result'] ?? null) === 'running' && is_string($status['phase'] ?? null) ? $status['phase'] : '';
    foreach ($steps as $step => $phases) {
        if (in_array($phase, $phases, true)) {
            $text = function_exists('officeNotifyText') ? officeNotifyText('backup', "step.$step", [], officeNotifyLang()) : '';
            return $text !== '' ? $text : null;
        }
    }
    return null;
}

/**
 * settings.ini: [section] or [type "name"] (key "type|name"), key = value,
 * keys may repeat (lists). Values are lists only where that makes sense.
 */
function backupReadSettings(string $file): array
{
    $result = [];
    $section = null;
    foreach (@file($file, FILE_IGNORE_NEW_LINES) ?: [] as $i => $line) {
        $line = trim($i === 0 && str_starts_with($line, "\xEF\xBB\xBF") ? substr($line, 3) : $line);   // a byte order mark an editor put in front
        if ($line === '' || $line[0] === '#' || $line[0] === ';') {
            continue;
        }
        if (preg_match('/^\[\s*([A-Za-z0-9_-]+)(?:\s+"(.*)")?\s*\]$/', $line, $m)) {
            $section = isset($m[2]) ? "$m[1]|$m[2]" : $m[1];
            $result[$section] ??= [];
            continue;
        }
        if ($section !== null && preg_match('/^([A-Za-z0-9_.-]+)\s*=\s*(.*)$/', $line, $m)) {
            $result[$section][$m[1]][] = $m[2];
        }
    }
    return $result;
}

function backupSetting(array $settings, string $section, string $key, ?string $default = null): ?string
{
    $values = $settings[$section][$key] ?? [];
    return $values ? end($values) : $default;
}

/** Engine 2.87: the keys of a target in targets.ini (the engine's UB_TARGET_KEYS) and how many it takes at most */
const BACKUP_TARGET_KEYS = ['kind', 'mode', 'name', 'created', 'config', 'repo', 'fs_uuid', 'folder', 'disk_hint', 'keep', 'keep_vms', 'path_host'];
const BACKUP_TARGETS_MAX = 16;
/** Engine 2.92, a USB disk in files mode: this server's folder on it - ONE name, no way out (the engine's UB_TGT_FOLDER_RE) */
const TARGET_FOLDER_RE = '/^[A-Za-z0-9][A-Za-z0-9._-]{0,62}$/D';
/** ... and its retention, days weeks months (the engine's UB_TGT_KEEP and its rule) */
const TARGET_KEEP    = '7 4 6';
const TARGET_KEEP_RE = '/^[1-9][0-9]{0,2}( (0|[1-9][0-9]{0,2})){2}$/D';
/** Engine 2.99.6: ... and of a VM so many full copies, the newest (the engine's UB_TGT_KEEP_VMS and its rule) */
const TARGET_KEEP_VMS    = 2;
const TARGET_KEEP_VMS_RE = '/^[1-9][0-9]{0,2}$/D';

/**
 * Does this office write unencrypted copies (mode files)? The engine's own sign: its file with target_files_phase
 * (backup/lib/files.sh). Without it such a target may stand in targets.ini - nothing is ever mounted or written for
 * it, and whoever shows it says so. $GLOBALS['backupFilesWriter']: the tests' word.
 */
function backupFilesWriter(): bool
{
    return (bool) ($GLOBALS['backupFilesWriter'] ?? is_file(OFFICE_DIR . '/backup/lib/files.sh'));
}

/** targets.ini beside settings.ini (engine 2.87) */
function backupTargetsFile(): string
{
    return BACKUP_DATA_DIR . '/targets.ini';
}

/**
 * Engine 2.87: the extra backup targets - targets.ini beside settings.ini, never a section of settings.ini (an older
 * engine refuses unknown sections; an older office's backupReadSettings() would only keep it). The engine's rules
 * (lib/common.sh targets_load, target_validate): [target "<8 hex>"] with the known keys, a value's « ; comment» cut
 * off; other sections and keys left alone; at most BACKUP_TARGETS_MAX. A target that isn't whole has 'ok' false and
 * its 'problem': invalid | no_repo | duplicate (an id twice, or a repository - in files mode: a disk - another target
 * names before it).
 * No file (or a link): none.
 *
 * @return array<string, array<string, mixed>>  id => the keys (strings; 'mode' and 'name' with their defaults) + ok, problem
 */
function backupReadTargets(?string $file = null): array
{
    $file ??= backupTargetsFile();
    clearstatcache(true, $file);
    if (!is_file($file) || is_link($file)) {
        return [];
    }
    $out = $dup = [];
    $sec = null;
    foreach (@file($file, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        $line = rtrim($line, "\r");
        if (preg_match('/^\s*([;#].*)?$/D', $line)) {
            continue;
        }
        if (preg_match('/^\s*\[(.*)\]\s*$/D', $line, $m)) {
            $sec = null;
            if (!preg_match('/^target\s+"([0-9a-f]{8})"$/D', $m[1], $mm)) {
                continue;
            }
            if (isset($out[$mm[1]])) {
                $dup[$mm[1]] = true;
                continue;
            }
            if (count($out) >= BACKUP_TARGETS_MAX) {
                continue;
            }
            $out[$mm[1]] = [];
            $sec = $mm[1];
            continue;
        }
        if ($sec === null || !preg_match('/^\s*([a-z_]+)\s*=\s*(.*)$/D', $line, $m) || !in_array($m[1], BACKUP_TARGET_KEYS, true)) {
            continue;
        }
        $v = (string) preg_replace('/[\x00-\x1f\x7f]/', '', rtrim((string) preg_replace('/\s+[;#].*$/D', '', $m[2])));
        if (preg_match('/^"(.*)"$/D', $v, $q)) {
            $v = $q[1];
        }
        $out[$sec][$m[1]] = $v;
    }
    $repos = $disks = [];
    foreach ($out as $id => $t) {
        $problem = isset($dup[$id]) ? 'duplicate' : backupTargetProblem((string) $id, $t);
        $kind = $t['kind'] ?? '';
        if (in_array($kind, ['folder', 's3'], true) && ($t['mode'] ?? '') === '') {
            $t['mode'] = 'kopia';
        }
        $t['name'] = ($t['name'] ?? '') !== '' ? $t['name'] : (string) $id;
        if ($problem === null && ($t['mode'] ?? '') === 'kopia') {
            if (isset($repos[$t['repo']])) {
                $problem = 'duplicate';
            }
            $repos[$t['repo']] = true;
        }
        if ($problem === null && ($t['mode'] ?? '') === 'files') {
            $uuid = strtolower((string) $t['fs_uuid']);
            if (isset($disks[$uuid])) {
                $problem = 'duplicate';
            }
            $disks[$uuid] = true;
        }
        $out[$id] = $t + ['ok' => $problem === null, 'problem' => $problem];
    }
    return $out;
}

/**
 * Where a target's copies lie (concept v3 §7.2), from what it is - never a box the user ticks: `usb` (a USB disk, either
 * mode; a folder under /mnt/disks/ - Unassigned Devices), `offsite` (S3; a folder under /mnt/remotes/ - another
 * computer's share), `local` (a folder on this server's array or pools). A Kopia folder on a USB disk is never offsite.
 */
function backupTargetLevel(array $t): string
{
    $kind = (string) ($t['kind'] ?? '');
    $path = (string) ($t['path_host'] ?? '');
    return match (true) {
        $kind === 'usb', $kind === 'folder' && str_starts_with($path, '/mnt/disks/') => 'usb',
        $kind === 's3', $kind === 'folder' && str_starts_with($path, '/mnt/remotes/') => 'offsite',
        default => 'local',
    };
}

/**
 * Where «main»'s copies lie (review S1 / Q2), by the same rule as a folder target's: its repository's storage type and,
 * for a filesystem repository, its folder on the server (engine 2.89: kopia-count.json path_host). Any other storage
 * (S3, B2, SFTP, WebDAV …) is offsite; null when it can't be told yet - no count kept, or a folder whose place the
 * engine didn't name (an engine before 2.89). Limit: an S3 or SFTP endpoint on this very server still says offsite.
 */
function backupMainLevel(string $storage, string $pathHost): ?string
{
    if ($storage === '') {
        return null;
    }
    if ($storage !== 'filesystem') {
        return 'offsite';
    }
    return str_starts_with($pathHost, '/') ? backupTargetLevel(['kind' => 'folder', 'path_host' => $pathHost]) : null;
}

/** «main»'s level for a row's protection: where it lies, else as before - a folder whose place is unknown only local */
function backupMainProtLevel(array $kopia): string
{
    $l = $kopia['level'] ?? null;
    return is_string($l) ? $l : (($kopia['storage'] ?? '') === 'filesystem' ? 'local' : 'offsite');
}

/** Why a target of targets.ini isn't whole (the engine's target_validate), null when it is */
function backupTargetProblem(string $id, array $t): ?string
{
    $kind = $t['kind'] ?? '';
    $mode = $t['mode'] ?? '';
    if ($kind === 'usb') {
        if (!in_array($mode, ['kopia', 'files'], true)) {
            return 'invalid';
        }
    } elseif (in_array($kind, ['folder', 's3'], true)) {
        if ($mode !== '' && $mode !== 'kopia') {
            return 'invalid';
        }
        $mode = 'kopia';
    } else {
        return 'invalid';
    }
    if ($mode === 'kopia') {
        // its own config file, by name: never the container's default one («main»'s), never a way out (..)
        if (!preg_match('#^(/[A-Za-z0-9_][A-Za-z0-9._-]*)*/uso-' . $id . '\.config$#D', $t['config'] ?? '')) {
            return 'invalid';
        }
        if (($t['repo'] ?? '') === '') {
            return 'no_repo';
        }
        if (!preg_match('/^[0-9a-f]{16,128}$/D', $t['repo'])) {
            return 'invalid';
        }
    }
    $ok = match ("$kind:$mode") {
        'usb:kopia' => (bool) preg_match('/^[0-9A-Fa-f-]{4,64}$/D', $t['fs_uuid'] ?? ''),
        'usb:files' => preg_match('/^[0-9A-Fa-f-]{4,64}$/D', $t['fs_uuid'] ?? '') && preg_match(TARGET_FOLDER_RE, $t['folder'] ?? '')
            && (($t['keep'] ?? '') === '' || preg_match(TARGET_KEEP_RE, $t['keep']))
            && (($t['keep_vms'] ?? '') === '' || preg_match(TARGET_KEEP_VMS_RE, $t['keep_vms'])),
        'folder:kopia' => (bool) preg_match('#^/mnt/[^/]#', $t['path_host'] ?? '') && !in_array('..', explode('/', (string) $t['path_host']), true),
        default => true,
    };
    return $ok ? null : 'invalid';
}

/**
 * Engine 2.87: sets keys of one target in targets.ini (a new file + rename), the section added when it isn't there;
 * every other line - comments, other sections, keys it doesn't know - stays as it is. A key the engine doesn't know, a
 * value with a control character, « ;» or « #» (the reader would cut it there) or spaces around it: nothing written.
 */
function backupTargetSet(string $id, array $keys, ?string $file = null): bool
{
    $file ??= backupTargetsFile();
    if (!preg_match('/^[0-9a-f]{8}$/D', $id) || !$keys || is_link($file)) {
        return false;
    }
    foreach ($keys as $k => $v) {
        $v = (string) $v;
        if (!in_array($k, BACKUP_TARGET_KEYS, true) || preg_match('/[\x00-\x1f\x7f]|\s[;#]/', $v) || trim($v) !== $v) {
            return false;
        }
    }
    clearstatcache(true, $file);
    $lines = is_file($file) ? (@file($file, FILE_IGNORE_NEW_LINES) ?: []) : [];
    $start = null;
    $end = count($lines);
    foreach ($lines as $i => $l) {
        if (preg_match('/^\s*\[(.*)\]\s*$/D', $l, $m)) {
            if ($start !== null) {
                $end = $i;
                break;
            }
            if (preg_match('/^target\s+"' . $id . '"$/D', $m[1])) {
                $start = $i;
            }
        }
    }
    if ($start === null) {
        if ($lines && trim((string) end($lines)) !== '') {
            $lines[] = '';
        }
        $lines[] = "[target \"$id\"]";
        $start = count($lines) - 1;
        $end = count($lines);
    }
    foreach ($keys as $k => $v) {
        $set = false;
        for ($i = $start + 1; $i < $end; $i++) {
            if (preg_match('/^\s*' . $k . '\s*=/', $lines[$i])) {
                $lines[$i] = "$k = $v";
                $set = true;
            }
        }
        if (!$set) {
            $at = $end;
            while ($at - 1 > $start && trim($lines[$at - 1]) === '') {
                $at--;
            }
            array_splice($lines, $at, 0, ["$k = $v"]);
            $end++;
        }
    }
    try {
        writeAtomic($file, implode("\n", $lines) . "\n", 0600);
    } catch (RuntimeException) {
        return false;
    }
    return true;
}

/**
 * Takes one target's section(s) out of targets.ini (a new file + rename) - every other line stays as it is. Nothing
 * else is touched: not the target's disk, not its config file, not its state folder. true: it is not in the file
 * (any more); false: the file could not be read or written.
 */
function backupTargetDrop(string $id, ?string $file = null): bool
{
    $file ??= backupTargetsFile();
    if (!preg_match('/^[0-9a-f]{8}$/D', $id) || is_link($file)) {
        return false;
    }
    clearstatcache(true, $file);
    if (!is_file($file)) {
        return true;
    }
    $lines = @file($file, FILE_IGNORE_NEW_LINES);
    if ($lines === false) {
        return false;
    }
    $keep = [];
    $in = false;
    $n = 0;
    foreach ($lines as $l) {
        if (preg_match('/^\s*\[(.*)\]\s*$/D', $l, $m)) {
            $in = (bool) preg_match('/^target\s+"' . $id . '"$/D', $m[1]);
            $n += $in ? 1 : 0;
        }
        if (!$in) {
            $keep[] = $l;
        }
    }
    if ($n === 0) {
        return true;
    }
    while ($keep && trim((string) end($keep)) === '') {
        array_pop($keep);
    }
    try {
        writeAtomic($file, $keep ? implode("\n", $keep) . "\n" : '', 0600);
    } catch (RuntimeException) {
        return false;
    }
    return true;
}

/**
 * Engine 2.37: the app/VM shares - the shares Unraid names as the place for app configs (docker.cfg
 * DOCKER_APP_CONFIG_PATH) and for VMs (domain.cfg DOMAINDIR), only when that path is the share itself
 * (/mnt/<user|pool>/<share>[/]); the engine's ub_app_shares_load(). Only there a new top-level folder waits for a
 * decision (or follows its app/VM); in every other share it goes with its share. A file that can't be read: none.
 * $boot for the tests (default /boot).
 *
 * @return array<string, list<string>>  share => ['docker'] / ['vm'] / both
 */
function backupAppShares(string $boot = '/boot'): array
{
    static $cache = [];
    $files = ['docker' => ["$boot/config/docker.cfg", 'DOCKER_APP_CONFIG_PATH'], 'vm' => ["$boot/config/domain.cfg", 'DOMAINDIR']];
    $stamp = $boot . '|' . implode('|', array_map(fn ($f) => (int) @filemtime($f[0]), $files));
    if (isset($cache[$stamp])) {
        return $cache[$stamp];
    }
    $out = [];
    foreach ($files as $kind => [$file, $key]) {
        $p = (string) (readCfg($file)[$key] ?? '');
        if (preg_match('#^/mnt/([^/]+)/([^/]+)/?$#D', $p, $m) && !in_array($m[1], ['disks', 'remotes', 'addons', 'rootshare'], true)
            && $m[2][0] !== '.' && !preg_match('/[@:"|\x00-\x1f]/', $m[2])) {
            $out[$m[2]][] = $kind;
        }
    }
    $cache = [$stamp => $out];
    return $out;
}

/**
 * How is a path protected by the backup? For any desk that shows paths: what is really there (the truth review, P1) —
 * the level settings.ini sets (backupProtectionSet()) lowered to what the engine's results show (backupProtectionInfo()).
 *   offsite  local snapshot + Kopia      local  local snapshot (or dump) only
 *   usb      a copy on a USB disk target (2.0.0)
 *   none     not backed up               null   no backup set up (or can't tell)
 * Tests pass their own settings (and $truth; without it the settings alone count, as before).
 */
function backupProtection(string $path, int $depth = 0, ?array $settings = null, ?array $appShares = null, ?array $truth = null): ?string
{
    return backupProtectionInfo($path, $settings, $appShares, $truth, $depth)['level'];
}

/**
 * A path's protection with its reasons, for a page that says why (Office.backupChip(level, note)):
 *   level     what is really there: offsite only once Kopia made a copy of it (its repository not held), local only where
 *             a run took a snapshot (its share's file system takes one), else lower
 *   set       what settings.ini sets
 *   why       codes, in this order: no_run (no backup run yet), cleared (his let-go cleared the engine's snapshots away,
 *             no backup run since), no_snaps (its share's file system takes no snapshot),
 *             kopia_held (the repository suddenly empty: the engine holds Kopia), kopia_never (Kopia made no copy of it
 *             yet), kopia_gone (Kopia's container is gone), kopia_docker_off (Docker switched off: no new copies),
 *             kopia_stuck / kopia_away (the storage takes nothing /
 *             can't be reached since `since`), kopia_failed (its last upload failed: an older copy is there),
 *             target_old (2.0.0: its copy on a backup target is older than the newest run - `since` is that copy's time),
 *             target_suspect / target_live (its newest state on an unencrypted USB disk: a loss nobody confirmed · copied while in use), part_missing
 *             (engine 2.87: a part of it isn't there — held, nothing new is backed up; the earlier copies stay), not_held (engine
 *             2.86.3: no snapshot can hold it, so Kopia has nothing of it either), held_partly (a folder in it is not_held)
 *   partners  the partner offices whose newest try received the unit it lies in (names)
 *   missed    the partner offices that should have it and don't: {name, why: never|skipped|failed, code: the engine's why}
 *   lacks     2.0.2, only when there is something: {name, list} per partner in `partners` whose copy came without a folder
 *             in it - a ZFS dataset of its own (the run's partner.left_out); list: the folders, from this path on
 *   targets   2.0.0: each extra target (targets.ini) {id, name, level: usb|offsite|local, ok: a good copy of its source
 *             arrived there}; the level is raised to the best level a target holds it at (usb: a USB disk - a disk
 *             defect and a deletion, never a fire in the same room)
 * backupProtectionNote() is the short form a state file carries (without the targets).
 *
 * @return array{level: ?string, set: ?string, why: list<string>, since: ?int, partners: list<string>, missed: list<array{name: string, why: string, code: string}>, targets: list<array{id: string, name: string, level: string, ok: bool}>}
 */
function backupProtectionInfo(string $path, ?array $settings = null, ?array $appShares = null, ?array $truth = null, int $depth = 0): array
{
    static $cache = [];
    if ($settings === null) {           // the engine's settings.ini and its results (tests pass their own)
        $file = BACKUP_DATA_DIR . '/settings.ini';
        $stamp = (int) @filemtime($file);
        if (($cache['stamp'] ?? null) !== $stamp) {
            $cache = ['stamp' => $stamp, 'settings' => $stamp ? backupReadSettings($file) : []];
        }
        $settings = $cache['settings'];
        $truth ??= $settings ? backupTruth() : null;
    }
    $at = [];
    $set = backupProtectionSet($path, $depth, $settings, $appShares, $at);
    return backupProtectionTruth($set, $at, $settings, $truth);
}

/**
 * A level as set (backupProtectionSet(), or a row's own as backupProtectionRows() works it out), lowered to what the
 * engine's results show — the one place for it (office 1.99.8, the audit's F2: Mr. Backupsy's page reckoned it a second
 * time in its JS, and the two had drifted apart). $at as backupProtectionSet() leaves it (share, rel, source, archive);
 * $row: app:<name> | vm:<name> — its own part may be the one held (parts-held.json's rows name it). The shape of
 * backupProtectionInfo() - with the extra targets (2.0.0), raised here too: one place for every row.
 *
 * @return array{level: ?string, set: ?string, why: list<string>, since: ?int, partners: list<string>, missed: list<array{name: string, why: string, code: string}>, targets: list<array{id: string, name: string, level: string, ok: bool}>}
 */
function backupProtectionTruth(?string $set, array $at, array $settings, ?array $truth, ?string $row = null): array
{
    $out = ['level' => $set, 'set' => $set, 'why' => [], 'since' => null, 'partners' => [], 'missed' => [], 'targets' => []];
    if ($set === null || $set === 'none') {
        return $out;
    }
    foreach (backupProtectionPartners($settings, $at, $truth) as $p) {
        if ($p['ok']) {
            $out['partners'][] = $p['name'];
            if (!empty($p['lacks'])) {
                $out['lacks'][] = ['name' => $p['name'], 'list' => $p['lacks']];
            }
        } else {
            $out['missed'][] = ['name' => $p['name'], 'why' => $p['why'], 'code' => $p['code']];
        }
    }
    if ($truth === null) {
        return $out;
    }
    $share = $at['share'] ?? null;
    $local = true;
    if (!$truth['runs']) {
        $out['why'][] = 'no_run';
        $local = false;
    } elseif (($truth['cleared'] ?? null) !== null) {
        $out['why'][] = 'cleared';          // his let-go cleared the engine's snapshots away, no run since
        $local = false;
    } elseif ($share !== null && (isset($truth['no_snaps'][$share]) || backupSetting($settings, "share|$share", 'method') === 'live')) {
        $out['why'][] = 'no_snaps';
        $local = false;
    }
    $out['level'] = $local ? 'local' : 'none';
    if ($set === 'offsite' && $truth['runs']) {
        $k = backupKopiaTruth($truth, $at['source'] ?? null);
        if (isset($truth['archive_out'][$at['archive'] ?? ''])) {
            $out['why'][] = 'archive_out';      // engine 2.87.2: a rule Kopia reads for the place leaves the archive out
        } else {
            if ($k['why'] !== null) {
                $out['why'][] = $k['why'];
            }
            $out['since'] = $k['since'];
            if ($k['offsite']) {
                $out['level'] = backupMainProtLevel($truth['kopia']);       // «main» in a folder on a USB disk: «USB disk» (S1)
            }
        }
    }
    // 2.0.0: the extra targets (targets.ini) - what ARRIVED at each, its level by what the target is (backupTargetLevel()):
    // a good copy on a USB disk makes it «USB disk», one in S3 or another computer's share «offsite» (results, not settings)
    // S5: a copy older than the newest run's start (that run should have written it: the disk unplugged, the tries
    // failed) still counts, but says so - «last copy on the backup target from …», the chip then never green
    // the sources that hold it: its own or its share's ($at source), and what else may ($at also: a VM's own source while «main» is off)
    $srcs = array_values(array_filter(array_merge([$at['source'] ?? null], (array) ($at['also'] ?? [])), 'is_string'));
    $rank = ['none' => 0, 'local' => 1, 'usb' => 2, 'offsite' => 3];
    $lastStart = (int) ($truth['last_start'] ?? 0);
    $old = null;
    $marks = [];            // level => the mark of the copy that makes it (null: one without)
    foreach ((array) ($truth['targets'] ?? []) as $id => $tg) {
        if (!is_array($tg) || !isset($rank[$tg['level'] ?? ''])) {
            continue;
        }
        $when = 0;
        $mark = null;
        foreach ($truth['runs'] ? $srcs : [] as $src) {
            if ((int) ($tg['good'][$src] ?? 0) > $when) {
                $when = (int) $tg['good'][$src];
                $mark = $tg['mark'][$src] ?? null;
            }
        }
        $ok = $when > 0;
        $out['targets'][] = ['id' => (string) $id, 'name' => (string) ($tg['name'] ?? $id), 'level' => $tg['level'], 'ok' => $ok];
        if (!$ok) {
            continue;
        }
        $marks[$tg['level']][] = $mark;
        if ($lastStart > 0 && $when < $lastStart) {
            if ($old === null || $rank[$tg['level']] > $rank[$old['level']] || ($tg['level'] === $old['level'] && $when > $old['when'])) {
                $old = ['level' => $tg['level'], 'when' => $when];
            }
        } elseif ($rank[$tg['level']] > $rank[$out['level']]) {
            $out['level'] = $tg['level'];
        }
    }
    if ($old !== null && $rank[$old['level']] > $rank[$out['level']]) {
        $out['level'] = $old['level'];
        if ($out['since'] === null) {           // one `since` per row: Kopia's own (stuck, away) is said first
            $out['why'][] = 'target_old';
            $out['since'] = $old['when'];
        }
    }
    // an unencrypted USB disk's state that a loss nobody confirmed or a writing app makes doubtful counts, and says so - not when
    // another copy holds the same level (or a better one) without a doubt
    $kopiaLevel = $set === 'offsite' && $truth['runs'] && !isset($truth['archive_out'][$at['archive'] ?? '']) && backupKopiaTruth($truth, $at['source'] ?? null)['offsite'] ? backupMainProtLevel($truth['kopia']) : null;
    if (isset($marks[$out['level']]) && $kopiaLevel !== $out['level'] && !in_array(null, $marks[$out['level']], true)) {
        $out['why'][] = in_array('suspect', $marks[$out['level']], true) ? 'target_suspect' : 'target_live';
    }
    $held = $share !== null ? backupUnheld($truth['unheld'] ?? [], $share, (string) $at['rel']) : null;
    if ($held === 'not_held') {
        $out['level'] = 'none';
        $out['why'] = ['not_held'];         // the reason that counts: whatever its share has offsite, or keeps while it is held, is without it
        $out['since'] = null;
        $out['missed'] = [];
    } elseif ($share !== null && $out['level'] !== 'none') {
        if (isset($truth['parts']["share:$share"]) || isset($truth['parts'][$at['source'] ?? '']) || ($row !== null && isset($truth['parts'][$row]))) {
            $out['why'][] = 'part_missing';
        }
        if ($held !== null) {
            $out['why'][] = $held;
        }
    }
    if ($out['level'] === 'none') {
        $out['partners'] = [];
        unset($out['lacks']);
    }
    return $out;
}

/**
 * Engine 2.86.3: is a path in a share among what no snapshot can hold (backupTruth()'s unheld)? not_held: it is one of
 * them or lies in one · held_partly: one lies in it · null: neither.
 */
function backupUnheld(array $unheld, string $share, string $rel): ?string
{
    $partly = null;
    foreach ($unheld as $u) {
        if ($u['share'] === $share) {
            if (under($rel, $u['path'])) {
                return 'not_held';
            }
            $partly = $rel === '' || under($u['path'], $rel) ? 'held_partly' : $partly;
        }
    }
    return $partly;
}

/** What no snapshot can hold in one line, as the engine's warning names it (unheld_say): the VMs' first, at most five */
function backupUnheldNames(array $unheld): string
{
    $vms = $rest = [];
    foreach ($unheld as $u) {
        $u['vms'] ? $vms[] = 'VM ' . implode(', VM ', $u['vms']) . " ({$u['share']}/{$u['path']})" : $rest[] = "{$u['share']}/{$u['path']}";
    }
    $all = array_merge($vms, $rest);
    return implode(', ', array_slice($all, 0, 5)) . (count($all) > 5 ? ' + ' . (count($all) - 5) : '');
}

/**
 * The parts of sources the engine misses and holds them for (2.87, state/parts-held.json, backup/lib/parts.sh) — a locked or
 * unmounted dataset, a pool or disk that is away — in exactly its shape: `key` («that's intended», backup.sh
 * --part-accept), `why` gone | new | unreadable | locked | unmounted | covered (1.99.6: another dataset on top of it), `name` the pool, disk or dataset, `accept` whether the click
 * is offered (never for the backup place's own dataset), `sources` the names of what isn't backed up, `rows` the same as
 * share:<s> | app:<n> | vm:<n>; `over` (1.99.6, why covered) the dataset mounted on top, else null.
 *
 * @return list<array{key: string, why: string, name: string, accept: bool, sources: list<string>, rows: list<string>, time: int, over: ?string}>
 */
function backupPartsHeld(?string $file = null): array
{
    $file ??= BACKUP_DATA_DIR . '/state/parts-held.json';
    $j = is_file($file) && !is_link($file) && (int) @filesize($file) < (1 << 20) ? readJson($file) : null;
    if (!is_array($j) || ($j['v'] ?? null) !== 1 || !is_int($j['time'] ?? null) || !is_array($j['held'] ?? null)) {
        return [];
    }
    $names = fn (mixed $l): array => array_values(array_filter(is_array($l) ? $l : [], fn ($n) => is_string($n) && preg_match('/^[^\x00-\x1f]{1,255}$/uD', $n)));
    $out = [];
    foreach (array_slice($j['held'], 0, 100) as $h) {
        if (is_array($h) && is_string($h['key'] ?? null) && preg_match(BACKUP_PART_KEY, $h['key'])
            && in_array($h['why'] ?? null, ['gone', 'new', 'unreadable', 'locked', 'unmounted', 'covered'], true) && $names([$h['name'] ?? null])) {
            $out[] = ['key' => $h['key'], 'why' => $h['why'], 'name' => $h['name'], 'accept' => ($h['accept'] ?? null) === true,
                      'sources' => $names($h['sources'] ?? null), 'rows' => $names($h['rows'] ?? null), 'time' => $j['time'],
                      'over' => $names([$h['over'] ?? null])[0] ?? null];      // 1.99.6: the dataset mounted on top (why covered)
        }
    }
    return $out;
}

/**
 * Is there an offsite copy of a Kopia source (the share, app:<name>, vm:<name>, flash)? → offsite (a good copy is there,
 * the repository not held) and the one reason worth saying (backupProtectionInfo()'s kopia_* codes, `since` with it).
 *
 * @return array{offsite: bool, why: ?string, since: ?int}
 */
function backupKopiaTruth(array $truth, ?string $src): array
{
    $k = $truth['kopia'];
    if ($k['held']) {
        return ['offsite' => false, 'why' => 'kopia_held', 'since' => null];
    }
    if ($src === null || !isset($k['good'][$src])) {
        return ['offsite' => false, 'why' => 'kopia_never', 'since' => null];
    }
    $why = $k['gone'] ? 'kopia_gone' : (($k['docker_off'] ?? false) ? 'kopia_docker_off' : ($k['stuck'] ? 'kopia_stuck' : ($k['away'] ? 'kopia_away' : (($k['last'][$src] ?? true) === false ? 'kopia_failed' : null))));
    return ['offsite' => true, 'why' => $why, 'since' => $why === 'kopia_stuck' ? $k['stuck'] : ($why === 'kopia_away' ? $k['away'] : null)];
}

/**
 * What a state file carries beside a level (backupProtection()): null when the level says it all — set as it is, no
 * reason, no partner — else {set, why, since, partners, missed} (backupProtectionInfo()). A page of an older agent has
 * none: its chip is the level alone.
 */
function backupProtectionNote(array $info): ?array
{
    if ($info['level'] === $info['set'] && !$info['why'] && !$info['partners'] && !$info['missed']) {
        return null;
    }
    return array_diff_key($info, ['level' => 0, 'targets' => 0]);
}

/**
 * An app's package (its dumps and database copies with it) as kept: protected like the backup place's share — or, with
 * the app's own Kopia source ($own, app:<name>), offsite only once Kopia made a copy of it (the truth review T09). One
 * place for Mr. Restori's package label and Mr. Backupsy's app rows (backupProtectionRows()). $truth for the tests.
 *
 * @return array{level: ?string, set: ?string, why: list<string>, since: ?int, partners: list<string>, missed: list<array{name: string, why: string, code: string}>}
 */
function backupPackageProtectionInfo(string $path, ?string $own, ?array $settings = null, ?array $truth = null, ?array $appShares = null): array
{
    $info = backupProtectionInfo($path, $settings, $appShares, $truth);
    if ($own === null || $info['set'] === null) {
        return $info;
    }
    $truth ??= $settings === null ? backupTruth() : null;
    $info['set'] = 'offsite';
    $info['why'] = array_values(array_filter($info['why'], fn ($w) => !str_starts_with($w, 'kopia_')));
    $tgOld = in_array('target_old', $info['why'], true) ? $info['since'] : null;       // 2.0.0: an extra target's older copy keeps its date
    $info['since'] = $tgOld;
    if ($truth === null || !$truth['runs']) {
        $info['level'] = $truth === null ? 'offsite' : $info['level'];
        return $info;
    }
    $k = backupKopiaTruth($truth, $own);
    if ($k['why'] !== null) {
        $info['why'][] = $k['why'];
    }
    $info['since'] = $k['since'] ?? $tgOld;
    if ($k['offsite']) {
        // «main» in a folder on a USB disk: «USB disk» (S1) - and never below what an extra target already holds it at
        $rank = ['none' => 0, 'local' => 1, 'usb' => 2, 'offsite' => 3];
        $main = backupMainProtLevel($truth['kopia']);
        if (($rank[$main] ?? 0) > ($rank[$info['level'] ?? ''] ?? 0)) {
            $info['level'] = $main;
        }
    }
    return $info;
}

/**
 * Every row of Mr. Backupsy's «Is everything protected?» with its level and why (office 1.99.8, the audit's F2): worked out
 * here, once, the way every desk says it (backupProtectionInfo()/backupProtectionTruth()) — his page only draws them
 * (desk.js protRows()); before, it reckoned them a second time in JS, and an app whose folder no snapshot can hold read
 * «offsite» there and «not backed up» everywhere else. Keys:
 *   share:<name>  the share as a whole (/mnt/user/<name>)
 *   flash         /boot as the engine keeps it (snapshot mode: its Kopia source «flash»; tar: an archive in the backup place)
 *   place         the backup place's own folder (where the packages lie): the head of his apps group
 *   vm:<name>     its level as set (vmLevel()'s rules: a disk no snapshot holds, its share at «off», left out of its share's
 *                 Kopia source …) lowered to what is there at its folder; a disk in a btrfs subvolume: none, not_held
 *   app:<folder>  the weakest of its package (backupPackageProtectionInfo()) and of each folder it binds (its manifest's
 *                 dirs, <share>/<folder>) — what its folders say on every other desk (Mr. Restori's data label, «Where is
 *                 what»); among equals a folder before the package, one that says why before one that doesn't
 * 2.0.1: an app's row counts a partner only when the app's package is there too - inside a folder of it that went (engine
 * 2.99.9 names them, `inside`) or with the backup place; else that partner stands in partners_data (its data only)
 * No settings: none (nothing is judged). $shares, $vms, $apps: the scan's (backupShares(), backupVms(),
 * backupPackages()['apps']); $truth and $appShares for the tests.
 *
 * @return array<string, array{level: ?string, set: ?string, why: list<string>, since: ?int, partners: list<string>, missed: list<array{name: string, why: string, code: string}>}>
 */
function backupProtectionRows(array $settings, array $shares, array $vms, array $apps, ?array $truth = null, ?array $appShares = null): array
{
    if (!$settings) {
        return [];
    }
    $truth ??= backupTruth();
    $appShares ??= backupAppShares();
    $kopia = in_array(strtolower((string) backupSetting($settings, 'kopia', 'enabled', 'no')), ['yes', 'ja', '1', 'true'], true);
    $info = function (string $path, ?string $row = null) use ($settings, $appShares, $truth): array {
        $at = [];
        $set = backupProtectionSet($path, 0, $settings, $appShares, $at);
        return backupProtectionTruth($set, $at, $settings, $truth, $row);
    };
    $out = [];
    foreach ($shares as $s) {
        if (is_array($s) && is_string($s['name'] ?? null) && empty($s['flash'])) {
            $out['share:' . $s['name']] = $info('/mnt/user/' . $s['name']);
        }
    }
    $out['flash'] = $info('/boot/config');
    $place = backupDumpsPath((string) backupSetting($settings, 'general', 'dumps_share', ''));
    if ($place !== null) {
        $out['place'] = $info($place);
    }
    foreach ($vms as $v) {
        if (is_array($v) && is_string($v['name'] ?? null)) {
            $out['vm:' . $v['name']] = backupVmProtection($v, $settings, $kopia, $truth);
        }
    }
    $rank = ['none' => 0, 'local' => 1, 'usb' => 2, 'offsite' => 3];        // 2.0.0: usb between local and offsite
    foreach ($apps as $a) {
        if (!is_array($a) || !is_string($a['name'] ?? null) || !is_string($a['folder'] ?? null)) {
            continue;
        }
        $row = 'app:' . $a['name'];
        $own = $kopia && backupSetting($settings, "app|{$a['name']}", 'kopia', 'no') === 'yes' ? $row : null;
        $all = [];
        $withPkg = [];              // the partners that have its package
        foreach ((array) ($a['dirs'] ?? []) as $d) {
            if (is_string($d) && $d !== '' && !str_contains("/$d/", '/../')) {
                $all[] = $one = $info('/mnt/user/' . trim($d, '/'), $row);
                if (in_array($d, (array) ($a['inside'] ?? []), true)) {
                    array_push($withPkg, ...$one['partners']);
                }
            }
        }
        if ($place !== null) {
            $pkg = backupPackageProtectionInfo("$place/apps/{$a['folder']}", $own, $settings, $truth, $appShares);
            if (isset($truth['parts'][$row]) && $pkg['level'] !== null && $pkg['level'] !== 'none' && !in_array('part_missing', $pkg['why'], true)) {
                $pkg['why'][] = 'part_missing';         // its data isn't there: the engine keeps its package as it was
            }
            $all[] = $pkg;
            array_push($withPkg, ...$pkg['partners']);
        }
        // the weakest; among equals the first that says why (folders come first)
        $says = fn (array $x): int => $x['why'] || $x['missed'] || !empty($x['lacks']) ? 0 : 1;
        usort($all, fn ($x, $y) => (($rank[$x['level'] ?? ''] ?? 4) <=> ($rank[$y['level'] ?? ''] ?? 4)) ?: ($says($x) <=> $says($y)));
        $out['app:' . $a['folder']] = $all[0] ?? ['level' => null, 'set' => null, 'why' => [], 'since' => null, 'partners' => [], 'missed' => [], 'targets' => []];
        if (is_array($a['inside'] ?? null)) {          // an older engine's package doesn't say: as before, never guessed
            $r = &$out['app:' . $a['folder']];
            $bare = array_values(array_diff($r['partners'], $withPkg));
            if ($bare) {
                $r['partners'] = array_values(array_intersect($r['partners'], $withPkg));
                $r['partners_data'] = $bare;
            }
            unset($r);
        }
    }
    return $out;
}

/**
 * A VM's row (backupProtectionRows()): the level as set by the rules his page had (desk.js vmLevel(): none for a disk no
 * snapshot holds — the plan's snap block | live | missing | none —, one in a btrfs subvolume, a VM at «off» in a dataset
 * of its own, a share at «off» or none known; offsite with its share's Kopia source unless its folder is left out of it
 * (kopia_ignore), or with a source of its own), lowered to what is there at its folder (its share, its own source vm:<name>).
 * $v: a row of backupVms().
 */
function backupVmProtection(array $v, array $settings, bool $kopia, array $truth): array
{
    $name = (string) $v['name'];
    $share = is_string($v['share'] ?? null) ? $v['share'] : '';
    $src = (string) (((array) ($v['disks'] ?? []))[0]['source'] ?? '');
    $dir = preg_match('#^/mnt/[^/]+/([^/]+)/([^/]+)/#', $src, $m) && ($share === '' || $m[1] === $share) ? $m[2] : '';
    $share = $share !== '' ? $share : ($dir !== '' ? $m[1] : '');
    $own = $kopia && backupSetting($settings, "vm|$name", 'kopia', 'no') === 'yes';
    $shareMode = is_string($v['share_mode'] ?? null) ? $v['share_mode'] : '';
    $set = 'local';
    if ((($v['snap'] ?? null) !== null && $v['snap'] !== 'yes') || (($v['mode'] ?? '') === 'off' && !empty($v['own'])) || $shareMode === '' || $shareMode === 'off') {
        $set = 'none';
    } elseif ($kopia && (($shareMode === 'kopia' && !in_array("/$dir/", $dir !== '' ? (array) ($settings["share|$share"]['kopia_ignore'] ?? []) : [], true)) || $own)) {
        $set = 'offsite';
    }
    if (!empty($v['unheld']) && $set !== 'none') {
        return ['level' => 'none', 'set' => $set, 'why' => ['not_held'], 'since' => null, 'partners' => [], 'missed' => [], 'targets' => []];
    }
    // 2.0.0, at the extra targets: its own source, or its share's unless its folder is left out there. «main» off: an extra Kopia
    // target or a USB disk still gets a source of its own for a VM set so (the engine's kopia_items) - either may have it (review B2)
    $leftOut = $dir !== '' && in_array("/$dir/", (array) ($settings["share|$share"]['kopia_ignore'] ?? []), true);
    $at = ['share' => $share !== '' ? $share : null, 'rel' => $dir, 'source' => $own ? "vm:$name" : ($share !== '' && !$leftOut ? $share : null)];
    if (!$kopia && backupSetting($settings, "vm|$name", 'kopia', 'no') === 'yes') {
        $at['also'] = ["vm:$name"];
    }
    return backupProtectionTruth($set, $at, $settings, $truth, "vm:$name");
}

/**
 * The packages a backup place held before the engine's first run there and that it moved aside whole (office 1.99.8, the
 * audit's F1; backup.sh place_found_aside: found-<day>, found-<run>, found-<run>-<n>) — their names, newest first; real
 * folders only (never a link). Mr. Restori offers them, Mr. Backupsy names them; nothing ever deletes them.
 *
 * @return list<string>
 */
function backupFoundSets(string $base): array
{
    $out = [];
    foreach (@scandir($base) ?: [] as $n) {
        if (preg_match('/^found-\d{8}(?:-\d{4}(?:-\d{1,4})?)?$/D', $n) && !is_link("$base/$n") && is_dir("$base/$n")) {
            $out[] = $n;
        }
    }
    rsort($out, SORT_STRING);
    return $out;
}

/**
 * The level settings.ini sets for a path - the same rules as the engine: share mode, Kopia ignore rules, a new top-level
 * folder of an app/VM share (not in kopia_known, engine 2.21; since 2.37 only there - in a data share it goes with the
 * share) only local, flash mode for /boot, and /etc/libvirt lives in libvirt.img. A new folder of an app or VM going
 * offsite counts as local here (its owner needs Docker's view); one of an app or VM set up before and only local (engine
 * 2.38: it stays local with it, silently) is local here as it is in the run. $at gets where the path was judged: share,
 * rel (its path inside the share), source (the Kopia source that takes it: the share, app:<name>, vm:<name>, flash).
 * $appShares for the tests (backupAppShares()).
 */
function backupProtectionSet(string $path, int $depth, array $s, ?array $appShares, array &$at): ?string
{
    if (!$s || $depth > 3) {
        return null;
    }
    $at = ['share' => null, 'rel' => '', 'source' => null];
    $kopia = in_array(strtolower((string) backupSetting($s, 'kopia', 'enabled', 'no')), ['yes', 'ja', '1', 'true'], true);
    $path = rtrim($path, '/');

    // archives and packages lie in the backup place: protected like its share — as set (the engine's next run goes by
    // the settings; without them nothing is judged here, null above), never backupPlaceShare()'s guess
    $place = backupDumpsPath((string) backupSetting($s, 'general', 'dumps_share', ''));
    if ($path === '/boot' || str_starts_with($path, '/boot/')) {
        $at['source'] = 'flash';
        $mode = backupSetting($s, 'flash', 'mode', 'off');
        if ($mode === 'tar' && $place) {
            $level = backupProtectionSet($place, $depth + 1, $s, $appShares, $at);
            $at['archive'] = 'flash';         // 1.99.6: a rule may leave the archive out of the place's copy (backupProtectionInfo)
            return $level;
        }
        return match ($mode) {
            'snapshot' => $kopia ? 'offsite' : 'local',
            default    => 'none',
        };
    }
    if ($path === '/etc/libvirt' || str_starts_with($path, '/etc/libvirt/')) {
        // the engine puts every VM's configuration into its package and all of libvirt.img into server/
        // (libvirt mode tar, the default); else only the image's share counts
        if ($place && backupSetting($s, 'libvirt', 'mode', 'tar') === 'tar') {
            $level = backupProtectionSet($place, $depth + 1, $s, $appShares, $at);
            $at['archive'] = 'libvirt';
            return $level;
        }
        $img = readCfg('/boot/config/domain.cfg')['IMAGE_FILE'] ?? null;
        return $img ? backupProtectionSet($img, $depth + 1, $s, $appShares, $at) : null;
    }
    // /mnt/user/<share>/…, /mnt/<pool or disk>/<share>/…, or a resolved exclusive share
    if (!preg_match('#^/mnt/([^/]+)/([^/]+)(?:/(.*))?$#', $path, $m) || in_array($m[1], ['disks', 'remotes', 'addons'], true)) {
        return str_starts_with($path, '/mnt/') ? null : 'none';
    }
    $share = $m[2];
    $rel = $m[3] ?? '';
    $at = ['share' => $share, 'rel' => $rel, 'source' => $share];
    // a folder of an app or VM with a Kopia source of its own (engine 2.19) goes offsite there,
    // whatever its share does - as long as the share takes a snapshot to read it from
    // («main» off: only local as set - a Kopia target may still have it, so its source is named all the same, review B2)
    if ($rel !== '' && backupSetting($s, "share|$share", 'mode', 'off') !== 'off') {
        foreach ($s as $section => $keys) {
            if (preg_match('/^(app|vm)\|(.+)$/D', (string) $section, $own) && ($keys['kopia'] ?? []) && end($keys['kopia']) === 'yes') {
                foreach ($keys['folder'] ?? [] as $f) {
                    if ($f === "$share/$rel" || str_starts_with("$share/$rel", rtrim($f, '/') . '/')) {
                        $at['source'] = "$own[1]:$own[2]";
                        return $kopia ? 'offsite' : 'local';
                    }
                }
            }
        }
    }
    $mode = backupSetting($s, "share|$share", 'mode');
    if ($mode === null || $mode === 'off') {
        return 'none';
    }
    // engine 2.90: Mr. Restori's restore folder in the office's share never goes with the backup place's copy
    // (lib/common.sh kopia_place_rules) - not to «main», not to an extra target
    if ($share === BACKUP_OFFICE_SHARE && $share === backupSetting($s, 'general', 'dumps_share') && ($rel === 'restore' || str_starts_with($rel, 'restore/'))) {
        $at['source'] = null;
        return 'local';
    }
    if ($mode === 'snapshot') {
        return 'local';
    }
    // left out of Kopia (below): its share's copies don't hold it, at no target either - no source
    foreach ($s["share|$share"]['kopia_ignore'] ?? [] as $rule) {
        $r = trim($rule, '/');
        if (str_starts_with($rule, '/') && $r !== '' && !preg_match('/[*?\[]/', $r) && ($rel === $r || str_starts_with($rel, "$r/"))) {
            $at['source'] = null;
            return 'local';
        }
    }
    // engine 2.21: a top-level folder that is not in kopia_known is new - only local until the user decides
    // (an app's or VM's own part went offsite above; the backup place's own folder always goes); since 2.37
    // only in an app/VM share - in a data share every folder goes with the share
    $top = explode('/', $rel, 2)[0];
    if ($top !== '' && isset(($appShares ?? backupAppShares())[$share]) && isset($s["share|$share"]['kopia_known']) && !array_intersect(["/$top/", '*'], $s["share|$share"]['kopia_known'])
        && !($share === backupSetting($s, 'general', 'dumps_share') && $top === ($share === BACKUP_OFFICE_SHARE ? BACKUP_DESK_DIR : 'unraid-backup'))) {
        $at['source'] = null;
        return 'local';
    }
    return $kopia ? 'offsite' : 'local';
}

/**
 * The units of settings.ini a path ($at: {share, rel}) travels in to a partner, whoever gets them: its share's (and the place's), or -
 * in a dataset of its own - its app's or VM's own; none: it goes with nothing. $children ("<share>/<sub>"): the tests', else the mount table.
 *
 * @return list<string>
 */
function backupPathUnits(array $s, array $at, ?array $children = null): array
{
    $share = $at['share'] ?? null;
    if ($share === null) {
        return [];
    }
    $child = backupChildDataset($share, (string) ($at['rel'] ?? ''), $children);
    $units = [];
    if ($child === null) {
        $units[] = "share:$share";
        if ($share === backupSetting($s, 'general', 'dumps_share')) {
            $units[] = 'place';
        }
    } else {
        foreach ($s as $section => $keys) {
            // the engine's app:<name> sends only its FIRST folder's dataset, <share>/<first dir> (app_own_ds) — another
            // folder of the app, a dataset of its own, isn't in that stream (review 1.72.0 H1: count what really goes)
            $first = ((array) ($keys['folder'] ?? []))[0] ?? null;
            if (preg_match('/^app\|(.+)$/D', (string) $section, $a) && is_string($first) && preg_match('#^([^/]+)/([^/]+)#', $first, $f)
                && "$f[1]/$f[2]" === "$share/$child") {
                $units[] = "app:$a[1]";
            } elseif (preg_match('/^vm\|(.+)$/D', (string) $section, $v) && explode('/', $child, 2)[0] === $v[1]) {
                $units[] = "vm:$v[1]";
            }
        }
    }
    return $units;
}

/**
 * The partner offices that should keep a path (settings.ini's units, backupPartnersFromSettings()) and whether their
 * newest try received it ($truth: the history; null: as set). The unit a path travels in: its share (`share:<s>`, the
 * backup place's share also as `place`) — but a folder in a dataset of its own (a ZFS child of the share's dataset) is
 * no part of the share's stream (engine: `zfs send` without -R) and goes only as its app's (`app:<a>`, [app] folder) or
 * its VM's own unit (`vm:<v>`, its folder in a VM share). $at as backupProtectionSet() leaves it. 2.0.2: `lacks`, only when
 * there is something: the folders below the path that stayed here when its unit went (by what the engine sent, never by the names).
 *
 * @return list<array{name: string, ok: bool, why: string, code: string, lacks?: list<string>}>
 */
function backupProtectionPartners(array $s, array $at, ?array $truth): array
{
    $share = $at['share'] ?? null;
    $units = backupPathUnits($s, $at, $truth['children'] ?? null);
    if (!$units) {
        return [];
    }
    $out = [];
    foreach (backupPartnersFromSettings($s) as $p) {
        $mine = array_values(array_intersect($units, $p['units']));
        if (!$mine) {
            continue;
        }
        $best = null;
        foreach ($mine as $u) {
            $o = $truth === null ? ['ok' => true, 'why' => '', 'code' => ''] : ($truth['partner'][$p['id']][$u] ?? ['ok' => false, 'why' => 'never', 'code' => '']);
            if ($best === null || ($o['ok'] && !$best['ok'])) {
                $best = $o;
            }
        }
        $lacks = [];
        $top = rtrim("$share/" . trim((string) ($at['rel'] ?? ''), '/'), '/') . '/';
        foreach ($best['ok'] ? (array) ($best['left'] ?? []) : [] as $path) {
            if (str_starts_with((string) $path, $top)) {
                $lacks[] = substr((string) $path, strlen($top));
            }
        }
        $out[] = ['name' => $p['name'], 'ok' => $best['ok'], 'why' => $best['ok'] ? '' : $best['why'], 'code' => $best['ok'] ? '' : (string) $best['code']]
            + ($lacks ? ['lacks' => $lacks] : []);
    }
    return $out;
}

/**
 * 2.0.2 (RT1): what stayed here of what goes to the partners - datasets inside a share, an app or a VM; a partner gets only the
 * unit's own dataset (engine: zfs send without -R). From the last run that brought each unit there. For the overview's
 * callout: a group per partner with something new, until «I know, thanks» (kept with the declined proposals: `$known`, the keys
 * "<pair id>|<share>/<folder>"); null: nothing to say. `owned`: the VMs and apps among them that have a level of their
 * own and could go themselves.
 *
 * @param list<string> $known
 * @param list<string> $ended the pairs ended at the Team Lead
 * @param list<string> $stays what stays here on purpose (kopiaKeysStays(), 2.1.2): missing there, and no news
 * @return array{known: list<string>, partners: list<array{id: string, name: string, list: list<string>, keys: list<string>, owned: list<string>}>}|null
 */
function backupPartnerLeft(array $settings, array $truth, array $known = [], array $ended = [], array $stays = []): ?array
{
    $out = [];
    foreach (backupPartnersFromSettings($settings) as $p) {
        if (in_array($p['id'], $ended, true)) {
            continue;
        }
        $g = ['id' => $p['id'], 'name' => $p['name'], 'list' => [], 'keys' => [], 'owned' => []];
        foreach ($p['units'] as $u) {
            foreach ((array) ($truth['partner'][$p['id']][$u]['left'] ?? []) as $path) {
                $key = $p['id'] . '|' . $path;
                if (!in_array($key, $known, true) && !in_array($key, $g['keys'], true) && !in_array($path, $stays, true)) {
                    $g['list'][] = (string) $path;
                    $g['keys'][] = $key;
                    $owner = $truth['partner'][$p['id']][$u]['owners'][$path] ?? null;
                    if (is_string($owner) && !in_array($owner, $p['units'], true)) {
                        $g['owned'][] = $owner;
                    }
                }
            }
        }
        if ($g['list']) {
            $g['owned'] = array_values(array_unique($g['owned']));
            $out[] = $g;
        }
    }
    return $out ? ['known' => array_values($known), 'partners' => $out] : null;
}

/**
 * Does a path inside a share lie in a ZFS dataset of its own (a child of the share's dataset, mounted at
 * /mnt/<pool>/<share>/<sub>)? → <sub> (the deepest), else null. $children ("<share>/<sub>") for the tests, else the
 * mount table (backupZfsChildren()).
 */
function backupChildDataset(string $share, string $rel, ?array $children = null): ?string
{
    $best = null;
    foreach ($children ?? backupZfsChildren() as $c) {
        if (!str_starts_with($c, "$share/")) {
            continue;
        }
        $sub = substr($c, strlen($share) + 1);
        if (($rel === $sub || str_starts_with($rel, "$sub/")) && ($best === null || strlen($sub) > strlen($best))) {
            $best = $sub;
        }
    }
    return $best;
}

/** The ZFS datasets mounted inside a share's folder on a pool or disk ("<share>/<sub>"), from the mount table, kept 10 s */
function backupZfsChildren(bool $fresh = false): array
{
    static $cache = ['t' => 0, 'list' => []];
    if (!$fresh && time() - $cache['t'] < 10) {
        return $cache['list'];
    }
    $list = [];
    foreach (mountTable() as $m) {
        if ($m['fs'] === 'zfs' && preg_match('#^/mnt/([^/]+)/([^/]+)/(.+)$#D', $m['mount'], $x)
            && !in_array($x[1], ['user', 'user0', 'disks', 'remotes', 'addons', 'rootshare'], true)) {
            $list[] = "$x[2]/$x[3]";
        }
    }
    $cache = ['t' => time(), 'list' => array_values(array_unique($list))];
    return $cache['list'];
}

/**
 * What the engine's results say (its interface only — state/history.jsonl, drift.json, setup-plan.json, kopia-held.json,
 * kopia-watch.json, kopia-reach.json) and, for `new`, what settings.ini and Unraid's list of shares say beside them; read
 * again only when one of them changed (officeSharesStamp(): the share files, the flash and RAM only — never a disk, never
 * the engine asked):
 *   runs      how many backup runs the history holds (skipped ones not)
 *   kopia     good: source => when its newest good copy was made · last: source => whether its newest upload went ·
 *             held (the repository suddenly empty) · gone (drift: Kopia's container gone) · stuck / away (since when the
 *             storage takes nothing / can't be reached, else null)
 *   no_snaps  share => true: its file system takes no snapshot (drift share_live / share_snapshot_no_fs; a newer plan's
 *             method decides for the shares it lists)
 *   archive_out  flash|libvirt => true: a rule Kopia reads for the backup place leaves that archive out of its offsite copy
 *             (engine 2.87.2, drift flash_archive_out / libvirt_archive_out)
 *   new       share => true: new or renamed, not in settings.ini (drift share_new / share_renamed; what the engine says
 *             stays, also for a share no longer listed) · 2026-11-07: every share Unraid lists (shares.ini) that settings.ini has
 *             no section for, as the engine's drift check says it: not the office's own, not one [drift] ignore names, none
 *             before the first setup (no settings: everything is still to be set up, nothing is new) — known at once, not
 *             only at the next drift check, also while it is still empty
 *   partner   id => unit => {ok, why: skipped|failed, code: the engine's why, time} — its newest try; 2.0.2, only when there is
 *             something: left (the folders its copy there is without, "<share>/<folder>"), owners (of them => vm:<n> | app:<n>)
 *   arrived   2.1.2: id => unit => when the newest run that brought it there began - a later try that failed takes nothing back
 *   unheld    engine 2.86.3 (state/unheld.json): what should be in the backup and no snapshot can hold —
 *             list of {reason: subvol, share, path (in the share), vms: names, key (engine 2.87: for «that's intended», ''
 *             without one), accepted (the user said so: no warning, the folder is in no backup all the same), later
 *             (vm:<n>, app:<n>: who uses it and wasn't there at the click — the yes no longer counts)}; unheld_time: when that
 *             was looked at (null: no such file)
 *   cleared   when his let-go cleared the engine's snapshots away (backupLetGoCleared()), as long as no backup run came
 *             after — no local snapshot holds anything then, whatever the runs before made (else null)
 *   targets   2.0.0: id => {name, level (backupTargetLevel()), good: source => when its newest good copy arrived there}
 *             for every target targets.ini names now (the history's runs, engine 2.87 "targets"; 200 runs at most) - an
 *             unencrypted USB disk: its complete states alone (backupTargetHolds()), with `mark`: source => suspect | live
 * Engine 2.80: state/results.json (backupResults()) fills in what the history no longer holds (it keeps 200 runs): a
 * source's newest good Kopia copy, a unit's newest partner try — the history decides wherever it says something.
 */
function backupTruth(?string $data = null, string $sharesIni = OFFICE_SHARES_INI, string $sharesDir = OFFICE_SHARES_CFG_DIR): array
{
    static $cache = [];
    $data ??= BACKUP_DATA_DIR;
    $f = ['history' => "$data/state/history.jsonl", 'drift' => "$data/state/drift.json", 'plan' => "$data/state/setup-plan.json",
          'held' => "$data/state/kopia-held.json", 'parts' => "$data/state/parts-held.json", 'watch' => "$data/state/kopia-watch.json", 'reach' => "$data/state/kopia-reach.json",
          'unheld' => "$data/state/unheld.json", 'results' => "$data/state/results.json", 'settings' => "$data/settings.ini", 'targets' => "$data/targets.ini",
          'count' => "$data/state/kopia-count.json"];
    clearstatcache();
    $letgo = backupLetGoJournalDir($data);
    $journals = backupLetGoJournals($letgo);
    $stamp = $data . '|' . implode('|', array_map(fn ($x) => @filemtime($x) . ':' . @filesize($x), $f))
        . '|' . implode(',', array_map(fn ($x) => $x . ':' . @filemtime($x) . ':' . @filesize($x), glob("$data/state/target-*/{states,confirm}.json", GLOB_BRACE) ?: []))
        . '|' . implode(',', array_map(fn ($n) => $n . ':' . @filemtime("$letgo/$n") . ':' . @filesize("$letgo/$n"), $journals))
        . "|$sharesIni|" . officeSharesStamp($sharesDir, $sharesIni);
    if (($cache['stamp'] ?? null) === $stamp) {
        return $cache['truth'];
    }
    $t = ['runs' => 0, 'kopia' => ['good' => [], 'last' => [], 'held' => false, 'gone' => false, 'docker_off' => false, 'stuck' => null, 'away' => null,
          'storage' => '', 'level' => null],
          'no_snaps' => [], 'new' => [], 'partner' => [], 'arrived' => [], 'parts' => [], 'cleared' => null, 'unheld' => [], 'unheld_time' => null, 'archive_out' => [], 'targets' => []];
    $lastRun = 0;
    $lastStart = 0;
    $targetGood = [];
    foreach (@file($f['history'], FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {      // oldest first
        $j = json_decode($line, true);
        if (!is_array($j) || !is_string($j['run'] ?? null) || ($j['result'] ?? '') === 'skipped') {
            continue;
        }
        $t['runs']++;
        // engine 2.75: Docker switched off, Kopia not asked - the newest run that looked at Kopia says (review 1.72.0 L9)
        $ks = $j['kopia']['state'] ?? '';
        if (is_string($ks) && $ks !== '' && $ks !== 'skip') {
            $t['kopia']['docker_off'] = $ks === 'docker_off';
        }
        $when = is_int($j['finished'] ?? null) && $j['finished'] > 0 ? $j['finished'] : (int) ($j['started'] ?? 0);
        $lastRun = max($lastRun, $when);
        $lastStart = max($lastStart, (int) ($j['started'] ?? 0));
        foreach (is_array($j['kopia']['done'] ?? null) ? $j['kopia']['done'] : [] as $k) {
            if (is_array($k) && is_string($k['name'] ?? null)) {
                $t['kopia']['last'][$k['name']] = !empty($k['ok']);
                if (!empty($k['ok'])) {
                    $t['kopia']['good'][$k['name']] = is_int($k['finished'] ?? null) && $k['finished'] > 0 ? $k['finished'] : $when;
                }
            }
        }
        // 2.0.0: what arrived at each extra target (engine 2.87: the run's "targets" with their done list)
        foreach (is_array($j['targets'] ?? null) ? $j['targets'] : [] as $tg) {
            if (!is_array($tg) || !is_string($tg['id'] ?? null) || !preg_match('/^[0-9a-f]{8}$/D', $tg['id'])) {
                continue;
            }
            foreach (is_array($tg['done'] ?? null) ? $tg['done'] : [] as $k) {
                if (is_array($k) && is_string($k['name'] ?? null) && !empty($k['ok'])) {
                    $targetGood[$tg['id']][$k['name']] = is_int($k['finished'] ?? null) && $k['finished'] > 0 ? $k['finished'] : $when;
                }
            }
        }
        foreach (backupPartnerRun($j['partner'] ?? null) ?? [] as $p) {
            $left = [];             // 2.0.2: what the copy that went is without; a later try that failed changes nothing there
            foreach ($p['left'] as $x) {
                $left[$x['unit']]['left'][] = $x['path'];
                if ($x['owner'] !== null) {
                    $left[$x['unit']]['owners'][$x['path']] = $x['owner'];
                }
            }
            $was = fn (string $u): array => array_intersect_key($t['partner'][$p['id']][$u] ?? [], ['left' => 0, 'owners' => 0]);
            foreach ($p['units'] as $u) {
                $t['partner'][$p['id']][$u['unit']] = ['ok' => true, 'why' => '', 'code' => '', 'time' => $when] + ($left[$u['unit']] ?? []);
                $t['arrived'][$p['id']][$u['unit']] = (int) ($j['started'] ?? 0) ?: $when;
            }
            foreach (['skipped', 'failed'] as $kind) {
                foreach ($p[$kind] as $u) {
                    $t['partner'][$p['id']][$u['unit']] = ['ok' => false, 'why' => $kind, 'code' => $u['why'], 'time' => $when] + $was($u['unit']);
                }
            }
            // a transfer the run's end interrupted didn't arrive in this run either (review 1.72.0 M2: every one of them)
            $code = in_array($j['message'] ?? '', ['array_stopping', 'signal'], true) ? $j['message'] : 'array_stopping';
            foreach ($p['interrupted_all'] as $u) {
                $t['partner'][$p['id']][$u] = ['ok' => false, 'why' => 'skipped', 'code' => $code, 'time' => $when] + $was($u);
            }
        }
    }
    // engine 2.80: what the 200 runs of the history no longer hold, from the result file (none: as before)
    $res = backupResults($data);
    foreach ($res['kopia'] ?? [] as $name => $r) {
        if (!array_key_exists($name, $t['kopia']['last'])) {
            $t['kopia']['last'][$name] = $r['result'] === 'ok';
        }
        if ($r['good'] > ($t['kopia']['good'][$name] ?? 0)) {
            $t['kopia']['good'][$name] = $r['good'];
        }
    }
    foreach ($res['partner'] ?? [] as $id => $units) {
        foreach ($units as $u => $r) {
            if ($r['good'] > 0 && !isset($t['arrived'][$id][$u])) {
                $t['arrived'][$id][$u] = $r['good'];
            }
            if (!isset($t['partner'][$id][$u])) {
                $t['partner'][$id][$u] = ['ok' => $r['result'] === 'ok', 'why' => $r['result'] === 'ok' ? '' : $r['result'], 'code' => $r['code'], 'time' => $r['time']];
            }
        }
    }
    $drift = readJson($f['drift']) ?? [];
    foreach (is_array($drift['items'] ?? null) ? $drift['items'] : [] as $d) {
        $code = is_array($d) && is_string($d['code'] ?? null) ? $d['code'] : '';
        $name = is_array($d) && is_string($d['params']['name'] ?? null) ? $d['params']['name'] : null;
        if ($name !== null && in_array($code, ['share_live', 'share_snapshot_no_fs'], true)) {
            $t['no_snaps'][$name] = true;
        } elseif ($name !== null && in_array($code, ['share_new', 'share_renamed'], true)) {
            $t['new'][$name] = true;
        } elseif (in_array($code, ['kopia_no_container', 'kopia_container_gone'], true)) {
            $t['kopia']['gone'] = true;
        } elseif (in_array($code, ['flash_archive_out', 'libvirt_archive_out'], true)) {
            $t['archive_out'][substr($code, 0, -12)] = true;      // engine 2.87.2: left out of the place's offsite copy by a rule
        }
    }
    $settings = backupReadSettings($f['settings']);
    if ($settings) {
        foreach (array_keys(readCfg($sharesIni, true)) as $name) {
            $name = (string) $name;       // array_keys() makes a share called 2024 an int
            if ($name !== BACKUP_OFFICE_SHARE && !isset($settings["share|$name"])
                && !array_filter($settings['drift']['ignore'] ?? [], fn ($g) => $g !== '' && fnmatch($g, $name))) {      // the engine's matches_any
                $t['new'][$name] = true;
            }
        }
    }
    $plan = readJson($f['plan']);
    if ($plan && (int) @filemtime($f['plan']) > (int) ($drift['time'] ?? 0)) {
        foreach (is_array($plan['shares'] ?? null) ? $plan['shares'] : [] as $sh) {
            if (is_array($sh) && is_string($sh['name'] ?? null) && in_array($sh['method'] ?? null, ['snap', 'live'], true)) {
                if ($sh['method'] === 'live') {
                    $t['no_snaps'][$sh['name']] = true;
                } else {
                    unset($t['no_snaps'][$sh['name']]);
                }
            }
        }
    }
    // where «main» lies (S1 / Q2): the engine's last count names the storage and, since 2.89, a folder's place
    $count = readJson($f['count']);
    $str = fn (string $k): string => is_array($count) && is_string($count[$k] ?? null) && !preg_match('/[\x00-\x1f]/', $count[$k]) ? $count[$k] : '';
    $t['kopia']['storage'] = $str('storage');
    $t['kopia']['level'] = backupMainLevel($t['kopia']['storage'], $str('path_host'));
    $held = readJson($f['held']);
    $t['kopia']['held'] = is_array($held) && ($held['v'] ?? null) === 1 && is_string($held['repo'] ?? null);
    foreach (backupPartsHeld($f['parts']) as $p) {      // engine 2.87: a part of it isn't there
        $t['parts'] += array_fill_keys($p['rows'], true);
    }
    $watch = readJson($f['watch']);
    if (is_array($watch) && ($watch['v'] ?? null) === 1 && ($watch['state'] ?? '') === 'stuck' && is_int($watch['since'] ?? null) && $watch['since'] > 0) {
        $t['kopia']['stuck'] = $watch['since'];
    }
    $reach = readJson($f['reach']);
    if (is_array($reach) && ($reach['v'] ?? null) === 1 && is_int($reach['since'] ?? null) && $reach['since'] > 0) {
        $t['kopia']['away'] = $reach['since'];
    }
    foreach (backupReadTargets($f['targets']) as $id => $tg) {
        $t['targets'][(string) $id] = ['name' => (string) $tg['name'], 'level' => backupTargetLevel($tg), 'good' => $targetGood[(string) $id] ?? []];
        if ($tg['ok'] && ($tg['mode'] ?? '') === 'files') {        // an unencrypted disk: what lies there complete, never a run's word
            $t['targets'][(string) $id] = backupTargetHolds((string) $id, $tg, "$data/state") + $t['targets'][(string) $id];
        }
    }
    $unheld = readJson($f['unheld']);
    $unheld = is_array($unheld) && ($unheld['v'] ?? null) === 1 && is_array($unheld['items'] ?? null) ? $unheld : null;
    $t['unheld_time'] = $unheld !== null && is_int($unheld['time'] ?? null) ? $unheld['time'] : null;
    foreach ($unheld['items'] ?? [] as $u) {
        if (is_array($u) && is_string($u['reason'] ?? null) && is_string($u['share'] ?? null) && is_string($u['path'] ?? null) && $u['share'] !== '' && $u['path'] !== '') {
            $key = is_string($u['key'] ?? null) && preg_match(BACKUP_UNHELD_KEY, $u['key']) ? $u['key'] : '';
            $t['unheld'][] = ['reason' => $u['reason'], 'share' => $u['share'], 'path' => $u['path'],
                              'vms' => array_values(array_filter(is_array($u['vms'] ?? null) ? $u['vms'] : [], 'is_string')),
                              'key' => $key, 'accepted' => $key !== '' && ($u['accepted'] ?? null) === true,
                              'later' => array_values(array_filter(is_array($u['later'] ?? null) ? $u['later'] : [], fn ($n) => is_string($n) && preg_match('/^(vm|app):[^\x00-\x1f]{1,255}$/uD', $n)))];
        }
    }
    $cleared = backupLetGoCleared($letgo, $journals);
    $t['cleared'] = $t['runs'] && $cleared !== null && $cleared >= $lastRun ? $cleared : null;
    $t['last_start'] = $lastStart;          // the newest run's start: a target's copy older than it is said (S5)
    $cache = ['stamp' => $stamp, 'truth' => $t];
    return $t;
}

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

/**
 * 2.0.4: how long the states on a disk of plain files stayed, for the moment it is taken up again - its section left targets.ini
 * with the target, and with it 30 days would have become the 7 of the default: the next run deletes before it copies. As it was
 * when the target was removed (removed.json, backupTargetKeepNote()), else as the engine's last run there had it (states.json) -
 * of this very disk and folder only, and only while the disk was this server's all along (N1): its mark ($marker, $whose) names this
 * server, and nobody else wrote there since (backupTargetUntouched()). Null: not known, or nobody confirmed it so far
 * (backupTargetKeepAsked()).
 *
 * @return ?array{keep: string, keep_vms: string}
 */
function backupTargetKeepWas(array $marker, string $whose, string $uuid, array $ctx = []): ?array
{
    [$id, $folder] = [(string) $marker['id'], (string) $marker['folder']];
    if ($whose !== 'mine' || backupTargetKeepAsked($id, $uuid, $ctx) || !backupTargetUntouched($marker, $uuid, $ctx)) {
        return null;
    }
    foreach (['removed.json', 'states.json'] as $file) {
        $j = backupTargetNote($id, $file, $ctx);
        if ($j !== null && ($j['id'] ?? null) === $id && is_string($j['fs_uuid'] ?? null) && strcasecmp($j['fs_uuid'], $uuid) === 0 && ($j['folder'] ?? null) === $folder
            && is_string($j['keep'] ?? null) && preg_match(TARGET_KEEP_RE, $j['keep']) && is_int($j['keep_vms'] ?? null) && preg_match(TARGET_KEEP_VMS_RE, (string) $j['keep_vms'])) {
            return ['keep' => $j['keep'], 'keep_vms' => (string) $j['keep_vms']];
        }
    }
    return null;
}

/**
 * Nobody but this server has written to the disk since its own last run there: every run that opens one gives its mark a new token
 * and notes it on its server (session.json, backup/lib/files.sh files_session_open()). Another server's run leaves a token nobody
 * here knows - and may have kept its states far longer than this server's numbers say. Not known here counts as written to
 */
function backupTargetUntouched(array $marker, string $uuid, array $ctx = []): bool
{
    $j = backupTargetNote((string) $marker['id'], 'session.json', $ctx);
    $tokens = $j !== null && is_string($j['fs_uuid'] ?? null) && strcasecmp($j['fs_uuid'], $uuid) === 0 ? $j['disks'][$marker['disk_id'] ?? '']['tokens'] ?? null : null;
    return is_string($marker['token'] ?? null) && is_array($tokens) && in_array($marker['token'], $tokens, true);
}

/** A target of plain files is about to leave targets.ini: its retention beside its states, for backupTargetKeepWas() */
function backupTargetKeepNote(string $id, array $t, array $ctx = []): void
{
    $dir = ($ctx['state'] ?? BACKUP_DATA_DIR . '/state') . "/target-$id";
    if (($t['mode'] ?? '') !== 'files' || !is_dir($dir) || is_link($dir) || backupTargetKeepAsked($id, (string) ($t['fs_uuid'] ?? ''), $ctx)) {
        return;                                             // no run wrote there yet: nothing on it that a retention could take
    }
    writeAtomic("$dir/removed.json", jsonEncode(['v' => 1, 'id' => $id, 'fs_uuid' => (string) ($t['fs_uuid'] ?? ''), 'folder' => (string) ($t['folder'] ?? ''),
        'keep' => preg_match(TARGET_KEEP_RE, (string) ($t['keep'] ?? '')) ? $t['keep'] : TARGET_KEEP,
        'keep_vms' => preg_match(TARGET_KEEP_VMS_RE, (string) ($t['keep_vms'] ?? '')) ? (int) $t['keep_vms'] : TARGET_KEEP_VMS, 'time' => time()]) . "\n", 0600, 0, 0);
}

/**
 * Taken over with states on it whose retention nobody here knows: until the user says one (backupTargetKeep()), no run deletes a
 * state there (state/target-<id>/keep-ask.json, engine 2.99.12 files_keep_asked()). $on null: is it so? true/false: set, taken off
 */
function backupTargetKeepAsked(string $id, string $uuid, array $ctx = [], ?bool $on = null): bool
{
    $dir = ($ctx['state'] ?? BACKUP_DATA_DIR . '/state') . "/target-$id";
    if ($on === true) {
        if (!is_dir($dir) && !@mkdir($dir, 0700, true)) {
            throw new RuntimeException("$dir could not be made");
        }
        writeAtomic("$dir/keep-ask.json", jsonEncode(['v' => 1, 'id' => $id, 'fs_uuid' => $uuid, 'time' => time()]) . "\n", 0600, 0, 0);
        return true;
    }
    if ($on === false) {
        foreach (['keep-ask.json', 'removed.json'] as $file) {
            is_file("$dir/$file") && !is_link("$dir/$file") && @unlink("$dir/$file");
        }
        return false;
    }
    $j = backupTargetNote($id, 'keep-ask.json', $ctx);
    return $j !== null && is_string($j['fs_uuid'] ?? null) && strcasecmp($j['fs_uuid'], $uuid) === 0;
}

/** What the user confirmed on this target: unit => the state's number up to which every loss is right (confirm.json) */
function backupTargetConfirmed(string $id, array $ctx = []): array
{
    $units = backupTargetNote($id, 'confirm.json', $ctx)['units'] ?? null;
    return array_filter(is_array($units) ? $units : [], fn ($seq, $u) => backupTargetUnitOk($u) && is_int($seq) && $seq > 0, ARRAY_FILTER_USE_BOTH);
}

/**
 * What an unencrypted USB disk holds (the engine's states.json, backupTargetStates()): good - source => when its newest
 * complete state was finished, for every unit still backed up; mark - what is to be said of that state: `suspect` (a loss
 * nobody has confirmed, backupTargetFiles()), `live` (copied while its app or VM was writing). A suspicious or live state
 * counts all the same. A unit whose states were deleted holds nothing, whatever the history's runs say.
 *
 * @return array{good: array<string, int>, mark: array<string, string>}
 */
function backupTargetHolds(string $id, array $t, string $state): array
{
    $out = ['good' => [], 'mark' => []];
    $j = backupTargetStates($id, $t, ['state' => $state]);
    $confirmed = backupTargetConfirmed($id, ['state' => $state]);
    foreach (is_array($j['units'] ?? null) ? $j['units'] : [] as $u) {
        $new = is_array($u) && is_array($u['states'][0] ?? null) ? $u['states'][0] : null;
        if ($new === null || ($u['current'] ?? null) !== true || !backupTargetUnitOk($u['dir'] ?? null) || !is_string($u['name'] ?? null)) {
            continue;
        }
        $src = match (explode('/', $u['dir'])[0]) {
            'Shares' => $u['name'],
            'Apps'   => 'app:' . $u['name'],
            'VMs'    => 'vm:' . $u['name'],
            default  => 'flash',
        };
        $when = is_int($new['finished'] ?? null) && $new['finished'] > 0 ? $new['finished'] : (int) ($new['source_time'] ?? 0);
        if ($when <= 0) {
            continue;
        }
        $out['good'][$src] = $when;
        $open = array_filter($u['states'], fn ($s) => is_array($s) && ($s['open'] ?? null) === true && (int) ($s['seq'] ?? 0) > ($confirmed[$u['dir']] ?? 0));
        if ($open || !empty($new['live'])) {
            $out['mark'][$src] = $open ? 'suspect' : 'live';
        }
    }
    return $out;
}

/**
 * The engine's result file (2.80, state/results.json, backup/README.md): per source and unit its newest result —
 * {local, package, kopia, partner} — each entry {result: ok|failed|skipped, code, time, run, good} (a partner's ok also
 * snap). Tolerant: a file of another version or shape is none (null — read history.jsonl as before); an entry not in
 * exactly that shape is left out, keys it doesn't know are kept in the entry; sections it doesn't know are kept too.
 *
 * @return array{v: int, engine: string, updated: int, run: string, local: array, package: array, kopia: array, partner: array}|null
 */
function backupResults(?string $data = null): ?array
{
    $file = ($data ?? BACKUP_DATA_DIR) . '/state/results.json';
    if (!is_file($file) || is_link($file) || (int) @filesize($file) > (8 << 20)) {
        return null;
    }
    $j = readJson($file);
    if (!is_array($j) || ($j['v'] ?? null) !== 1) {
        return null;
    }
    $ok = fn (mixed $r): bool => is_array($r) && in_array($r['result'] ?? null, ['ok', 'failed', 'skipped'], true) && is_string($r['code'] ?? null)
        && is_int($r['time'] ?? null) && is_string($r['run'] ?? null) && is_int($r['good'] ?? null) && $r['good'] >= 0;
    $out = ['v' => 1, 'engine' => is_string($j['engine'] ?? null) ? $j['engine'] : '', 'updated' => is_int($j['updated'] ?? null) ? $j['updated'] : 0,
            'run' => is_string($j['run'] ?? null) ? $j['run'] : ''] + $j;
    foreach (['local', 'package', 'kopia'] as $sec) {
        $out[$sec] = [];
        foreach (is_array($j[$sec] ?? null) ? $j[$sec] : [] as $k => $r) {
            if (is_string($k) && $k !== '' && $ok($r)) {
                $out[$sec][$k] = $r;
            }
        }
    }
    $out['partner'] = [];
    foreach (is_array($j['partner'] ?? null) ? $j['partner'] : [] as $id => $units) {
        foreach (is_string($id) && preg_match('/^[0-9a-f]{8}$/D', $id) && is_array($units) ? $units : [] as $u => $r) {
            if (is_string($u) && preg_match('/^(share:.+|vm:.+|app:.+|place)$/D', $u) && $ok($r)) {
                $out['partner'][$id][$u] = $r;
            }
        }
    }
    return $out;
}

/**
 * Mr. Backupsy's let-go journals (agent/desks/backup-letgo.php backupLetGoDir(): `backup/` in the data folder, beside the
 * engine's `unraid-backup/`) — for $data, the engine's data folder.
 */
function backupLetGoJournalDir(string $data): string
{
    return dirname($data) . '/backup';
}

/** The let-go's journals `letgo-<stamp>.json` in $dir, the newest 20 first (none through a link) */
function backupLetGoJournals(string $dir): array
{
    if (is_link($dir) || !is_dir($dir)) {
        return [];
    }
    $names = array_values(array_filter(@scandir($dir) ?: [], fn ($n) => preg_match('/^letgo-\d{8}-\d{6}(?:-\d+)?\.json$/D', $n) === 1));
    usort($names, fn ($a, $b) => strnatcmp($b, $a));
    return array_slice($names, 0, 20);
}

/**
 * When his let-go last cleared the engine's snapshots away (truth review INV-TRUTH, 2026-10-27: after «Also clear away»
 * every row still said «only local», as if the runs' snapshots were there): the newest journal (backupLetGoJournals())
 * that deleted at least one snapshot — its end (finished, else its last heartbeat; a clearing holds the engine's lock, so
 * no run lies inside it). Journals read in exactly their shape; null: none.
 */
function backupLetGoCleared(string $dir, ?array $journals = null): ?int
{
    foreach ($journals ?? backupLetGoJournals($dir) as $n) {
        $j = is_link("$dir/$n") ? null : readJson("$dir/$n");
        if (!is_array($j) || ($j['interface'] ?? null) !== 1 || !is_array($j['deleted'] ?? null) || !$j['deleted']) {
            continue;
        }
        foreach (['finished', 'heartbeat', 'started', 'created'] as $k) {
            if (is_int($j[$k] ?? null) && $j[$k] > 0) {
                return $j[$k];
            }
        }
    }
    return null;
}

/**
 * Engine 2.27: the partner offices settings.ini sends to - [partner "<id>"] name, address, port, rate_mbit - and per
 * partner its units (place, share:<s>, vm:<v>: [general] partner_place, [share|vm "<n>"] partner = <id>).
 *
 * @return list<array{id:string, name:string, address:string, port:int, rate_mbit:int, units:list<string>}>
 */
function backupPartnersFromSettings(array $s): array
{
    $out = [];
    foreach (array_keys($s) as $sec) {
        if (!preg_match('/^partner\|([0-9a-f]{8})$/D', (string) $sec, $m)) {
            continue;
        }
        $id = $m[1];
        $units = in_array($id, $s['general']['partner_place'] ?? [], true) ? ['place'] : [];
        foreach ($s as $k => $keys) {
            if (preg_match('/^(share|vm|app)\|(.+)$/D', (string) $k, $mm) && in_array($id, $keys['partner'] ?? [], true)) {
                $units[] = "$mm[1]:$mm[2]";
            }
        }
        $out[] = ['id' => $id, 'name' => (string) backupSetting($s, $sec, 'name', $id), 'address' => (string) backupSetting($s, $sec, 'address', ''),
                  'port' => (int) backupSetting($s, $sec, 'port', '22'), 'rate_mbit' => (int) backupSetting($s, $sec, 'rate_mbit', '0'), 'units' => $units];
    }
    return $out;
}

/**
 * Engine 2.27: a run's partner phase (status.json / a history line "partner") per partner - what went, how much, how
 * fast, what didn't and why. Only the engine's shape is taken; anything else is null. 2.0.2 `left`: the datasets inside a unit
 * that went which stayed here (engine 2.74 left_out): {unit, path: "<share>/<folder>", owner: vm:<n> | app:<n> | null}.
 *
 * @return ?list<array{id:string, name:string, sent:int, bytes:int, seconds:int, mbit:?float, units:list<array>, skipped:list<array>, failed:list<array>, interrupted:?string, interrupted_all:list<string>, left:list<array>}>
 */
function backupPartnerRun(mixed $p): ?array
{
    if (!is_array($p) || !is_array($p['partners'] ?? null)) {
        return null;
    }
    $str = fn ($v) => is_string($v) ? substr(preg_replace('/[\x00-\x1f]/', '', $v), 0, 120) : '';
    $by = [];
    $wall = [];
    foreach ($p['partners'] as $x) {
        $id = $str($x['id'] ?? null);
        if (preg_match('/^[0-9a-f]{8}$/D', $id)) {
            // engine 2.76: seconds = the wall time of its transfers (several at once), the Mbit/s over it (review L6)
            $wall[$id] = is_int($x['seconds'] ?? null) && $x['seconds'] >= 0 ? $x['seconds'] : null;
            $by[$id] = ['id' => $id, 'name' => $str($x['name'] ?? null) ?: $id, 'sent' => 0, 'bytes' => 0, 'seconds' => 0, 'mbit' => null,
                        'units' => [], 'skipped' => [], 'failed' => [], 'interrupted' => null, 'interrupted_all' => [], 'left' => []];
        }
    }
    foreach ((array) ($p['done'] ?? []) as $d) {
        $id = $str($d['id'] ?? null);
        if (!isset($by[$id]) || !is_array($d)) {
            continue;
        }
        $b = max(0, (int) ($d['bytes'] ?? 0));
        $sec = max(0, (int) ($d['seconds'] ?? 0));
        $by[$id]['sent']++;
        $by[$id]['bytes'] += $b;
        $by[$id]['seconds'] += $sec;
        $by[$id]['units'][] = ['unit' => $str($d['unit'] ?? null), 'snap' => $str($d['snap'] ?? null), 'from' => is_string($d['from'] ?? null) ? $str($d['from']) : null,
                               'bytes' => $b, 'seconds' => $sec, 'resumed' => !empty($d['resumed'])];
    }
    foreach (['skipped', 'failed'] as $kind) {
        foreach ((array) ($p[$kind] ?? []) as $d) {
            $id = is_array($d) ? $str($d['id'] ?? null) : '';
            if (isset($by[$id])) {
                $by[$id][$kind][] = ['unit' => $str($d['unit'] ?? null), 'why' => $str($d['why'] ?? null)];
            }
        }
    }
    $i = $p['interrupted'] ?? null;
    if (is_array($i) && isset($by[$str($i['id'] ?? null)])) {
        $by[$str($i['id'])]['interrupted'] = $str($i['unit'] ?? null);
    }
    // engine 2.73: every transfer the array stop (or a stop by hand) ended - interrupted_all; an older engine names only
    // one, interrupted (review 1.72.0 M2)
    $all = is_array($p['interrupted_all'] ?? null) ? $p['interrupted_all'] : (is_array($i) ? [$i] : []);
    foreach ($all as $d) {
        $id = is_array($d) ? $str($d['id'] ?? null) : '';
        $u = is_array($d) ? $str($d['unit'] ?? null) : '';
        if (isset($by[$id]) && $u !== '' && !in_array($u, $by[$id]['interrupted_all'], true)) {
            $by[$id]['interrupted_all'][] = $u;
        }
    }
    foreach (is_array($p['left_out'] ?? null) ? $p['left_out'] : [] as $d) {
        $id = is_array($d) ? $str($d['id'] ?? null) : '';
        $unit = is_array($d) ? $str($d['unit'] ?? null) : '';
        $path = is_array($d) ? backupLeftPath($unit, $d['dataset'] ?? null, $d['folder'] ?? null) : null;
        if (isset($by[$id]) && $path !== null && in_array($unit, array_column($by[$id]['units'], 'unit'), true) && count($by[$id]['left']) < 200) {
            $by[$id]['left'][] = ['unit' => $unit, 'path' => $path,
                                  'owner' => is_string($d['owner'] ?? null) && preg_match('/^(vm|app):[^\x00-\x1f]{1,120}$/uD', $d['owner']) ? $d['owner'] : null];
        }
    }
    foreach ($by as $id => &$x) {
        if ($wall[$id] !== null && $x['sent']) {
            $x['seconds'] = $wall[$id];
        }
        // the rate of what went, over the seconds it took (a transfer under a second counts as one)
        $x['mbit'] = $x['sent'] ? round($x['bytes'] * 8 / max(1, $x['seconds']) / 1e6, 1) : null;
    }
    unset($x);
    return array_values($by);
}

/**
 * 2.0.2 (the restore tester): what each run says its partners' copies are without - for every state of a copy, not only the newest: a
 * snapshot is named after its run. run => pair => unit that went => the folders (<share>/<folder>), [] when the run named none;
 * a run of an engine that doesn't say (before 2.74), or that is no longer among the history's: not in it.
 *
 * @return array<string, array<string, array<string, list<string>>>>
 */
function backupPartnerLeftRuns(?string $data = null): array
{
    static $memo = [];
    $file = ($data ?? BACKUP_DATA_DIR) . '/state/history.jsonl';
    clearstatcache(true, $file);
    $stamp = $file . '|' . @filemtime($file) . '|' . @filesize($file);
    if (($memo['stamp'] ?? null) === $stamp) {
        return $memo['runs'];
    }
    $runs = [];
    foreach (@file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $j = json_decode($line, true);
        if (!is_array($j) || !is_string($j['run'] ?? null) || !preg_match('/^\d{8}-\d{4}$/D', $j['run']) || !is_array($j['partner'] ?? null) || !array_key_exists('left_out', $j['partner'])) {
            continue;
        }
        foreach (backupPartnerRun($j['partner']) ?? [] as $p) {
            foreach ($p['units'] as $u) {
                $runs[$j['run']][$p['id']][$u['unit']] = array_values(array_unique(array_column(array_filter($p['left'], fn ($x) => $x['unit'] === $u['unit']), 'path')));
            }
        }
    }
    return ($memo = ['stamp' => $stamp, 'runs' => $runs])['runs'];
}

/**
 * A dataset the engine names as left out of a unit (partner.left_out: `dataset`, `folder` inside its share), as people know it:
 * <share>/<folder>. The dataset's name without its pool says it (Unraid mounts <pool>/<share>/<folder> there); one mounted elsewhere
 * than it is called: the unit's share with the folder. Null: not in the engine's shape, or what Mr. Restori put aside or brought
 * back beside the original (an engine before 2.99.10 names that too, its runs stay in the history): no gap of anybody's.
 */
function backupLeftPath(string $unit, mixed $dataset, mixed $folder): ?string
{
    $ok = fn (mixed $v): bool => is_string($v) && $v !== '' && strlen($v) <= 400 && preg_match('/^[^\x00-\x1f]+$/uD', $v) === 1;
    if (!$ok($dataset) || !$ok($folder) || preg_match('#\.(aside|putback|restored)-\d{8}-\d{6}(/|$)#D', $dataset)) {
        return null;
    }
    $in = explode('/', $dataset, 2)[1] ?? '';
    if (str_ends_with($in, "/$folder")) {
        return $in;
    }
    return str_starts_with($unit, 'share:') ? substr($unit, 6) . "/$folder" : ($in !== '' ? $in : $folder);
}
