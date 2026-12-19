<?php
declare(strict_types=1);

/*
 * A backup target's USB disk (release 2.0.0, engine 2.88; the engine's side: backup/lib/common.sh section 14).
 *
 * Kopia mode: the disk is plain XFS, one partition, holding a Kopia repository in its folder kopia/ (Kopia encrypts
 * its own data - the disk itself is never encrypted). It is known by its filesystem's UUID (targets.ini fs_uuid) plus
 * the marker on it, never by a device name, a serial or devs.ini (many enclosures report the same or a generic serial;
 * devs.ini isn't rewritten when a disk is plugged in; HOTPLUG lies - only TRAN=usb says «USB»).
 *
 *   the mount   the office mounts it itself at TARGET_ROOT/<id> (RAM, /mnt/addons - nothing directly in /mnt, never
 *               Unassigned Devices' /mnt/disks) for as long as it is used, and unmounts it afterwards. Whoever uses a
 *               target holds its lock first (state/target-<id>/busy, flock - the engine's fd 8 for its step,
 *               targetBusyTake() here): never two at once, never an unmount under a reader.
 *   the mapping the Kopia container sees TARGET_ROOT at TARGET_INSIDE through ONE mapping, Read/Write - Slave (the
 *               Consultant's template; an existing container: his advice, the user clicks Apply in Unraid's form).
 *   the marker  <mount>/.uso-target.json {v: 1, id, mode, server_id, server_name, created, repo? | folder} - no secret.
 *               server_id = sha256("uso-target:" + upper(GUID))[0:16] with the GUID the licence is registered to,
 *               else the flash's (reportGuid()) - computed each time, NEVER kept in a file: a restored data folder or
 *               flash must not make a new server look like the old one.
 *   the RAM guard  before a repository is created there and before anything is written: the marker with this id is
 *               seen from INSIDE the container (targetSeenInside()) - else Kopia would look at, and write into, the
 *               RAM folder underneath the mount.
 *
 * Files mode (engine 2.92, the ground - nothing writes the copies yet): the same plain XFS, the same mount and marker,
 * but this server's folder (`folder`, one name) with plain files instead of a repository; no container, no mapping, no
 * RAM guard from inside. The interface for whoever writes and reads them: docs/DEVELOPMENT.md «The unencrypted USB disk».
 *
 * Every mount of a target's disk - to write, to read, for a look - has TARGET_MOUNT_OPTS: the disk may be lent, found or
 * edited by hand; nosymfollow keeps a link on it from leading a copy or a delete onto this server.
 *
 * $ctx (the tests' own places): root, uuid_dir, mounts, var_ini, state, lsblk (its JSON), disks_ini, sys_block, sys_xfs.
 */

const TARGET_ROOT     = '/mnt/addons/' . BACKUP_OFFICE_SHARE . '/targets';
const TARGET_INSIDE   = '/uso-targets';
const TARGET_MARKER   = '.uso-target.json';
const TARGET_REPO_DIR = 'kopia';
const TARGET_ID_RE    = '/^[0-9a-f]{8}$/D';
/** Every mount of a target's disk, in either mode (the engine's UB_TGT_MOUNT_OPTS) */
const TARGET_MOUNT_OPTS = 'noatime,nodev,nosuid,noexec,nosymfollow';
/** A mount, an unmount may take so long (s) — then it is left (a disk pulled, a bridge that hangs) */
const TARGET_MOUNT_WAIT = 60;
/**
 * Writing out (sync, umount) is waited for as long as the disk MOVES (targetDiskCounters()): left only when nothing moved
 * for TARGET_STILL seconds - longer than the kernel's own five tries of 30 s and a reset of the bridge - or after
 * TARGET_WRITE_MAX seconds in all (the engine's UB_TGT_STILL, UB_TGT_WRITE_MAX).
 */
const TARGET_STILL     = 300;
const TARGET_WRITE_MAX = 3600;
/** Disks under this size are not offered as a target (a stick, a card) */
const TARGET_MIN_BYTES = 32 * 1024 ** 3;

/** This server's id for the markers; null when Unraid's var.ini names no GUID (then nothing is taken for «ours») */
function targetServerId(array $ctx = []): ?string
{
    $guid = reportGuid($ctx['var_ini'] ?? '/var/local/emhttp/var.ini');
    return $guid === null ? null : substr(hash('sha256', 'uso-target:' . strtoupper($guid)), 0, 16);
}

/** Where a target's disk is mounted */
function targetMountPoint(string $id, array $ctx = []): string
{
    if (!preg_match(TARGET_ID_RE, $id)) {
        throw new Problem('target_unknown');
    }
    return ($ctx['root'] ?? TARGET_ROOT) . "/$id";
}

/** The partition a filesystem UUID names right now (/dev/sdX1), null when it isn't plugged in */
function targetPartition(string $fsUuid, array $ctx = []): ?string
{
    if (!preg_match('/^[0-9A-Fa-f-]{4,64}$/D', $fsUuid)) {
        return null;
    }
    $link = ($ctx['uuid_dir'] ?? '/dev/disk/by-uuid') . "/$fsUuid";
    clearstatcache(true, $link);
    $dev = @realpath($link);
    return is_string($dev) ? $dev : null;
}

/**
 * Is a target's disk mounted read-only by the office right now (a reader's mount: Mr. Restori's look, a restore)? What both desks
 * say as «being read - don't unplug» (review M3, K2): the mount itself, never whose lock is seen - through /mnt/user a reader's flock
 * may not show in /proc/locks at all. /proc/mounts only, no look at the disk.
 */
function targetReadMounted(string $id, array $ctx = []): bool
{
    if (!preg_match(TARGET_ID_RE, $id)) {
        return false;
    }
    $mount = targetMountPoint($id, $ctx);
    return targetMountSource($mount, $ctx) !== null && targetMountIsReadOnly($mount, $ctx);
}

/** What is mounted at a path (/proc/mounts' last word on it), null when nothing */
function targetMountSource(string $mount, array $ctx = []): ?string
{
    $src = null;
    foreach (@file($ctx['mounts'] ?? '/proc/mounts', FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        $f = explode(' ', $line);
        if (count($f) >= 3 && str_replace('\040', ' ', $f[1]) === $mount) {
            $src = $f[0];
        }
    }
    return $src;
}

/** Where else a partition is mounted (Unassigned Devices, by hand), null when nowhere but at $own */
function targetMountedElsewhere(string $dev, string $own, array $ctx = []): ?string
{
    foreach (@file($ctx['mounts'] ?? '/proc/mounts', FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        $f = explode(' ', $line);
        if (count($f) >= 3 && $f[0] === $dev && str_replace('\040', ' ', $f[1]) !== $own) {
            return str_replace('\040', ' ', $f[1]);
        }
    }
    return null;
}

/**
 * The partitions that carry this filesystem's UUID right now: those udev remembers (lsblk - no disk is read) and $dev, the one the link names. More than
 * one: a clone is plugged in too. Its marker, its id and its folder are the original's, and /dev/disk/by-uuid names
 * whichever came last - then neither is touched. null: not to be told.
 *
 * @return list<string>|null
 */
function targetTwins(string $fsUuid, string $dev, array $ctx = []): ?array
{
    $raw = targetLsblk($ctx);
    $j = $raw === null ? null : json_decode($raw, true);
    if (!is_array($j) || !is_array($j['blockdevices'] ?? null)) {
        return null;
    }
    $out = [basename($dev) => true];
    $walk = function (array $devs) use (&$walk, &$out, $fsUuid): void {
        foreach (array_filter($devs, 'is_array') as $d) {
            if (is_string($d['uuid'] ?? null) && $d['uuid'] !== '' && strcasecmp($d['uuid'], $fsUuid) === 0 && is_string($d['name'] ?? null)) {
                $out[(string) preg_replace('/[^A-Za-z0-9._-]/', '', $d['name'])] = true;
            }
            $walk((array) ($d['children'] ?? []));
        }
    };
    $walk($j['blockdevices']);
    return array_map('strval', array_keys($out));
}

/**
 * What a partition and its disk have COMPLETED so far (sysfs `stat`: requests and sectors read, written and discarded,
 * caches flushed) - one text, another one whenever anything was finished. Not in it: what is only under way (`in_flight`
 * and the times that go on running with it): behind a stalled bridge requests stay in flight, the times grow, and
 * nothing is completed. null: not to be had.
 */
function targetDiskCounters(string $dev, array $ctx = []): ?string
{
    $out = '';
    $at = realpath(($ctx['sys_block'] ?? '/sys/class/block') . '/' . basename($dev));            // …/block/sdb/sdb1: PHP itself would take «sdb1/..» for the folder of the links
    if ($at === false) {
        return null;
    }
    foreach ([$at, dirname($at)] as $i => $d) {                // the partition's, and the disk's (the flushes are counted there)
        $v = preg_split('/\s+/', trim((string) @file_get_contents("$d/stat", false, null, 0, 512))) ?: [];
        if ($i === 0 && count($v) < 11) {
            return null;
        }
        $out .= implode('.', array_map(fn ($i) => $v[$i] ?? '', [0, 2, 4, 6, 11, 13, 15])) . '|';
    }
    return $out;
}

/** A command that writes a disk out: waited for while the disk moves (TARGET_STILL), without its counters TARGET_MOUNT_WAIT - run()'s answer */
function targetRunMoving(array $cmd, string $dev, array $ctx = []): array
{
    $last = targetDiskCounters($dev, $ctx);
    if ($last === null) {
        return run($cmd, (int) ($ctx['mount_wait'] ?? TARGET_MOUNT_WAIT));
    }
    $t0 = $moved = hrtime(true) / 1e9;
    $look = (int) ($ctx['look_every'] ?? 5);
    return run($cmd, $look, RUN_OUT_MAX, function () use (&$last, &$moved, $t0, $dev, $ctx, $look): int {
        if (function_exists('houseDockerPulse')) {
            houseDockerPulse();                              // the agent waits here, and it is alive
        }
        $now = hrtime(true) / 1e9;
        $c = targetDiskCounters($dev, $ctx);
        if ($c !== null && $c !== $last) {
            [$last, $moved] = [$c, $now];
        }
        return $c !== null && empty($GLOBALS['formatStop']) && $now - $moved < ($ctx['still'] ?? TARGET_STILL) && $now - $t0 < ($ctx['write_max'] ?? TARGET_WRITE_MAX) ? $look : 0;
    });
}

/**
 * «May be unplugged», proven: nothing mounts this partition any more, and the kernel's XFS has let go of it
 * (/sys/fs/xfs/<partition> is there for as long as the filesystem lives - also detached, also in another mount
 * namespace, also with a file still open; given a few seconds). Not to be asked: not proven. The tests without a place
 * of their own for it ($ctx['sys_xfs']) have stand-ins for mount, and no kernel to ask.
 */
function targetReleased(string $dev, string $mount, array $ctx = []): bool
{
    $xfs = $ctx['sys_xfs'] ?? (isset($ctx['bin']) || targetTestRun() ? null : '/sys/fs/xfs');
    if (targetMountSource($mount, $ctx) !== null || targetMountedElsewhere($dev, $mount, $ctx) !== null || ($xfs !== null && !is_dir($xfs))) {
        return false;
    }
    for ($until = hrtime(true) + 5e9; $xfs !== null; usleep(200000)) {
        clearstatcache();
        if (!file_exists("$xfs/" . basename($dev))) {
            break;
        }
        if (hrtime(true) > $until) {
            return false;
        }
    }
    return true;
}

/**
 * A read or a write of a mounted disk with a limit (runApart()) - $lost when nothing answered in time. A path that is no
 * mount of a disk's (the tests' folders) is read right here. $each: asked while waiting (runApart()).
 */
function targetApart(string $mount, callable $f, mixed $lost = null, ?callable $each = null): mixed
{
    if (!str_starts_with($mount, '/mnt/') && empty($GLOBALS['targetApart'])) {
        return $f();
    }
    try {
        return runApart($f, (int) ($GLOBALS['targetApartWait'] ?? TARGET_MOUNT_WAIT), $each);
    } catch (ApartLost $e) {
        logLine("Target disk at $mount: " . $e->getMessage());
        return is_callable($lost) ? $lost() : $lost;
    }
}

/** A folder on a mounted disk, seen to be empty. One that can't be listed, or is none: not empty */
function targetFolderEmpty(string $mount, string $dir): bool
{
    return targetApart($mount, fn () => is_dir($dir) && !is_link($dir) && is_array($l = @scandir($dir)) && count($l) === 2, false);
}

/**
 * The marker on a mounted target disk, in exactly the office's shape — null without one (or a link, or another shape, or
 * a disk that does not answer). In files mode also: at most 4096 bytes, and `folder` is one name (TARGET_FOLDER_RE) - a
 * path is built from it.
 *
 * `heir_of` (files mode): the ids of servers this one replaced - their states on the disk are this server's too (the engine's FL_IDS).
 *
 * @return array{v: int, id: string, mode: string, server_id: string, server_name: string, created: string, repo: ?string, folder: ?string, disk_id: ?string, token: ?string, closed: ?string, target_name: string, heir_of: list<string>}|null
 */
function targetMarkerRead(string $mount): ?array
{
    return targetApart($mount, fn () => targetMarkerHere($mount));
}

/** ... read right here (targetMarkerRead() gives it a limit) */
function targetMarkerHere(string $mount): ?array
{
    $file = "$mount/" . TARGET_MARKER;
    clearstatcache(true, $file);
    if (!is_file($file) || is_link($file)) {
        return null;
    }
    $j = json_decode((string) @file_get_contents($file, false, null, 0, 4096), true);
    if (!is_array($j) || ($j['v'] ?? null) !== 1 || !is_string($j['id'] ?? null) || !preg_match(TARGET_ID_RE, $j['id'])
        || !is_string($j['server_id'] ?? null) || !preg_match('/^[0-9a-f]{16}$/D', $j['server_id'])
        || !in_array($j['mode'] ?? null, ['kopia', 'files'], true)) {
        return null;
    }
    $folder = null;
    if ($j['mode'] === 'files') {
        $folder = $j['folder'] ?? null;
        if (!is_string($folder) || !preg_match(TARGET_FOLDER_RE, $folder) || (int) @filesize($file) > 4096) {
            return null;
        }
    }
    $text = fn ($v) => is_string($v) && strlen($v) <= 200 && !preg_match('/[\x00-\x1f\x7f]/', $v) ? $v : '';
    $repo = $folder === null && is_string($j['repo'] ?? null) && preg_match('/^[0-9a-f]{16,128}$/D', $j['repo']) ? $j['repo'] : null;
    $hex = fn ($v) => $folder !== null && is_string($v) && preg_match('/^[0-9a-f]{16}$/D', $v) ? $v : null;
    $heirs = $folder === null ? [] : array_values(array_unique(array_filter(is_array($j['heir_of'] ?? null) ? $j['heir_of'] : [$j['heir_of'] ?? null],
        fn ($v) => is_string($v) && preg_match('/^[0-9a-f]{16}$/D', $v))));
    return ['v' => 1, 'id' => $j['id'], 'mode' => $j['mode'], 'server_id' => $j['server_id'], 'server_name' => $text($j['server_name'] ?? null),
            'created' => $text($j['created'] ?? null), 'repo' => $repo, 'folder' => $folder, 'disk_id' => $hex($j['disk_id'] ?? null), 'token' => $hex($j['token'] ?? null),
            // engine 2.99.6: `closed` the token of the session that ended cleanly (its last sync went through and it said so on the disk);
            // the office 2.0.0: `target_name` what the server that wrote it last called the target (review K3) - both only shown, read with a default
            'closed' => $hex($j['closed'] ?? null), 'target_name' => $text($j['target_name'] ?? null),
            'heir_of' => array_slice($heirs, -16)];            // the last ones: whoever was replaced last
}

/** This server's folder on an unencrypted disk: its name, made one safe name (TARGET_FOLDER_RE) - never the repository's folder */
function targetFolderName(string $server): string
{
    $name = substr(ltrim((string) preg_replace('/[^A-Za-z0-9._-]+/', '-', $server), '._-'), 0, 63);
    return match (true) {
        !preg_match(TARGET_FOLDER_RE, $name) => 'Server',
        strtolower($name) === TARGET_REPO_DIR => "$name-server",
        default => $name,
    };
}

/**
 * Writes this server's marker onto a mounted target disk (a new file + rename, root's, readable by all — no secret in
 * it). Only onto a real mount point: never into the RAM folder underneath. $repo: the Kopia repository's id, once known.
 * $folder: the disk is in files mode, this its server's folder (one name) - the marker then never names a repository, and it
 * carries the disk's own id (disk_id, 16 hex: two disks cloned from each other are told apart by it and by the token the engine
 * changes each time it opens the disk) - kept from the marker there for the same target, else made new. $heirs (files mode): the
 * servers this one replaces on the disk (`heir_of`: a take-over with the answer «replacement» - only that gives their states to
 * this server); null: as the marker there says for the same target.
 *
 * @param list<string>|null $heirs
 */
function targetMarkerWrite(string $id, string $mount, ?string $repo = null, array $ctx = [], ?string $folder = null, ?array $heirs = null, ?string $name = null): array
{
    $sid = targetServerId($ctx);
    if ($sid === null) {
        throw new Problem('target_no_server_id');
    }
    if (!preg_match(TARGET_ID_RE, $id) || targetMountSource($mount, $ctx) === null || is_link($mount)) {
        throw new Problem('target_not_mounted');
    }
    if ($folder !== null && (!preg_match(TARGET_FOLDER_RE, $folder) || $repo !== null)) {
        throw new Problem('internal');
    }
    $old = targetMarkerRead($mount);
    $m = ['v' => 1, 'id' => $id, 'mode' => $folder === null ? 'kopia' : 'files', 'server_id' => $sid, 'server_name' => hostname(),
          'created' => $old !== null && $old['id'] === $id && $old['created'] !== '' ? $old['created'] : date('Y-m-d\TH:i')];
    if ($repo !== null && preg_match('/^[0-9a-f]{16,128}$/D', $repo)) {
        $m['repo'] = $repo;
    }
    // what this server calls the target: another server that finds the disk can say «here it was called …» (review K3)
    $name ??= $old !== null && $old['id'] === $id ? $old['target_name'] : '';
    if ($name !== '' && strlen($name) <= 200 && !preg_match('/[\x00-\x1f\x7f]/', $name)) {
        $m['target_name'] = $name;
    }
    if ($folder !== null) {
        $m['folder'] = $folder;
        $same = $old !== null && $old['id'] === $id && $old['disk_id'] !== null;
        $m['disk_id'] = $same ? $old['disk_id'] : bin2hex(random_bytes(8));
        if ($same && $old['token'] !== null) {
            $m['token'] = $old['token'];
            if ($old['closed'] === $old['token']) {
                $m['closed'] = $old['closed'];            // its last session ended cleanly: still so (review K4)
            }
        }
        $heirs = array_values(array_diff(array_filter($heirs ?? ($same ? $old['heir_of'] : []), fn ($v) => is_string($v) && preg_match('/^[0-9a-f]{16}$/D', $v)), [$sid]));
        if ($heirs) {
            $m['heir_of'] = array_slice($heirs, -16);
        }
    }
    targetApart($mount, function () use ($mount, $m): void {
        writeAtomic("$mount/" . TARGET_MARKER, json_encode($m, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n", 0644, 0, 0);
    }, fn () => throw new Problem('target_mount_failed', ['path' => $mount]));
    return $m;
}

/**
 * Whose a marker is, seen from this server: 'mine' (this target id, this server), 'other_target' (this server, another
 * id), 'other_server', 'none' (no marker), 'unknown' (this server's id can't be told)
 */
function targetMarkerWhose(?array $marker, string $id, array $ctx = []): string
{
    if ($marker === null) {
        return 'none';
    }
    $sid = targetServerId($ctx);
    if ($sid === null) {
        return 'unknown';
    }
    return $marker['server_id'] !== $sid ? 'other_server' : ($marker['id'] === $id ? 'mine' : 'other_target');
}

/**
 * Takes a target for as long as the handle lives (the engine's lock, state/target-<id>/busy: its step holds it on
 * fd 8) — never waited for. null: someone else has it (the backup writes there, Mr. Restori reads it).
 *
 * @return resource|null
 */
function targetBusyTake(string $id, array $ctx = [])
{
    if (!preg_match(TARGET_ID_RE, $id)) {
        return null;
    }
    $dir = ($ctx['state'] ?? BACKUP_DATA_DIR . '/state') . "/target-$id";
    if ((!is_dir($dir) && !@mkdir($dir, 0700, true)) || is_link($dir) || is_link("$dir/busy")) {
        return null;
    }
    $h = @fopen("$dir/busy", 'ce');         // close-on-exec: a child (docker exec, a launched job) never inherits the hold
    if ($h === false) {
        return null;
    }
    if (!flock($h, LOCK_EX | LOCK_NB)) {
        fclose($h);
        return null;
    }
    return $h;
}

/**
 * Is a target being read right now - Mr. Restori's shared hold on its lock (targetBusyShare(), LOCK_SH), never the
 * engine's or the Consultant's exclusive one? Read from /proc/locks alone (a READ flock on the busy file's inode):
 * nothing is taken, so a backup step starting meanwhile never finds the lock held by a look. $locks: the tests' text.
 */
function targetBeingRead(string $id, array $ctx = [], ?string $locks = null): bool
{
    if (!preg_match(TARGET_ID_RE, $id)) {
        return false;
    }
    $file = ($ctx['state'] ?? BACKUP_DATA_DIR . '/state') . "/target-$id/busy";
    $st = is_link($file) ? null : (@stat($file) ?: null);
    if ($st === null) {
        return false;
    }
    $look = flockIds($st)['ids'];
    foreach (explode("\n", $locks ?? $ctx['locks'] ?? (string) @file_get_contents('/proc/locks')) as $line) {
        // 3: FLOCK  ADVISORY  READ  12345 08:11:1234 0 EOF   (a waiter's line «3: -> FLOCK …» is no holder)
        if (preg_match('/^\d+:\s+FLOCK\s+\S+\s+READ\s+\d+\s+(\S+)\s/', $line, $m) && in_array($m[1], $look, true)) {
            return true;
        }
    }
    return false;
}

/** Lets a target go again (targetBusyTake()'s handle) */
function targetBusyFree(mixed $h): void
{
    if (is_resource($h)) {
        flock($h, LOCK_UN);
        fclose($h);
    }
}

/**
 * Mounts a target's disk at its mount point (XFS; read-only for a reader). The caller holds the target's lock. Refuses
 * (Problem): not plugged in (target_absent), two disks with its UUID (target_twins: which), mounted elsewhere (target_mounted_elsewhere: path), something else at its
 * mount point (target_mount_failed), files in the RAM folder underneath (target_ram_files: never mounted over, never
 * deleted from here). Already mounted from that partition: left as it is. Returns the mount point.
 */
function targetMount(string $id, string $fsUuid, bool $readOnly = false, array $ctx = []): string
{
    $mount = targetMountPoint($id, $ctx);
    $dev = targetPartition($fsUuid, $ctx) ?? throw new Problem('target_absent');
    $twins = targetTwins($fsUuid, $dev, $ctx);
    if ($twins === null || count($twins) > 1) {
        logLine("Target $id: " . ($twins === null ? 'lsblk did not say which disks carry its UUID' : 'more than one disk carries its UUID (' . implode(', ', $twins) . ')') . ' - neither is touched');
        throw $twins === null ? new Problem('target_mount_failed', ['path' => $mount]) : new Problem('target_twins', ['disks' => implode(', ', $twins)]);
    }
    $else = targetMountedElsewhere($dev, $mount, $ctx);
    if ($else !== null) {
        throw new Problem('target_mounted_elsewhere', ['path' => $else]);
    }
    $src = targetMountSource($mount, $ctx);
    if ($src === $dev) {
        return $mount;
    }
    if ($src !== null || is_link($mount) || (file_exists($mount) && !is_dir($mount)) || (!is_dir($mount) && !@mkdir($mount, 0700, true))) {
        throw new Problem('target_mount_failed', ['path' => $mount]);
    }
    if (count(@scandir($mount) ?: []) > 2) {
        throw new Problem('target_ram_files', ['path' => $mount]);
    }
    [$exit, , $err] = run([targetBin('mount', $ctx), '-t', 'xfs', '-o', TARGET_MOUNT_OPTS . ($readOnly ? ',ro' : ''), $dev, $mount], TARGET_MOUNT_WAIT);
    if ($exit !== 0 || targetMountSource($mount, $ctx) !== $dev) {
        @rmdir($mount);
        logLine("Target $id: its disk ($dev) could not be mounted - " . substr(trim($err), 0, 300));
        throw new Problem('target_mount_failed', ['path' => $mount]);
    }
    return $mount;
}

/** mount, umount, sync: the host's — $ctx['bin'] (tests): a folder of stand-ins */
function targetBin(string $name, array $ctx = []): string
{
    return isset($ctx['bin']) ? rtrim((string) $ctx['bin'], '/') . "/$name" : $name;
}

/** Whether what is mounted at a path is mounted read-only (/proc/mounts' last word on it) */
function targetMountIsReadOnly(string $mount, array $ctx = []): bool
{
    $ro = false;
    foreach (@file($ctx['mounts'] ?? '/proc/mounts', FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        $f = explode(' ', $line);
        if (count($f) >= 4 && str_replace('\040', ' ', $f[1]) === $mount) {
            $ro = in_array('ro', explode(',', $f[3]), true);
        }
    }
    return $ro;
}

/**
 * Is what is mounted at a path (/proc/mounts' last word) mounted with every option of TARGET_MOUNT_OPTS, read-only
 * ($readOnly) or read/write as asked? Asked before anything on an unencrypted disk is read, believed or written - a
 * mount somebody else made is none of ours.
 */
function targetMountSafe(string $mount, bool $readOnly, array $ctx = []): bool
{
    $have = [];
    foreach (@file($ctx['mounts'] ?? '/proc/mounts', FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        $f = explode(' ', $line);
        if (count($f) >= 4 && str_replace('\040', ' ', $f[1]) === $mount) {
            $have = explode(',', $f[3]);
        }
    }
    return $have !== [] && array_diff([...explode(',', TARGET_MOUNT_OPTS), $readOnly ? 'ro' : 'rw'], $have) === [];
}

/**
 * The partitions plugged in that carry the office's label (USO-xxxx) on a USB disk, by filesystem UUID — from the
 * device links and sysfs alone (/dev/disk/by-label, by-uuid, /sys/class/block): no process, no look at any disk, so
 * fit for a state scan and for the hiring question. Whether it is XFS and whose it is: the click «Look for backup
 * disks» (targetLookDisks()). $ctx['dev_disk'], ['sys_block']: the tests' places (OFFICE_DEV_DISK for a whole run -
 * a test server's own disks are never seen by a test).
 *
 * @return array<string, true>
 */
function targetPlugged(array $ctx = []): array
{
    return array_map(fn () => true, targetPluggedLabels($ctx));
}

/**
 * ... each with its label, as the links say it: what the page may call a disk nobody looked at yet
 *
 * @return array<string, string>
 */
function targetPluggedLabels(array $ctx = []): array
{
    $env = getenv('OFFICE_DEV_DISK');
    $root = $ctx['dev_disk'] ?? (is_string($env) && $env !== '' ? $env : '/dev/disk');
    $sys = $ctx['sys_block'] ?? '/sys/class/block';
    $devs = [];
    foreach (@scandir("$root/by-label") ?: [] as $label) {
        if (preg_match('/^USO-[0-9a-f]{4}$/D', $label) && is_string($dev = @realpath("$root/by-label/$label"))) {
            $devs[$dev] = $label;
        }
    }
    $out = [];
    if (!$devs) {
        return $out;
    }
    foreach (@scandir("$root/by-uuid") ?: [] as $uuid) {
        if (!preg_match('/^[0-9A-Fa-f-]{4,64}$/D', $uuid) || !is_string($dev = @realpath("$root/by-uuid/$uuid")) || !isset($devs[$dev])) {
            continue;
        }
        $where = @realpath("$sys/" . basename($dev));            // …/usb1/1-3/…/block/sdx/sdx1 for a USB disk's partition
        if (is_string($where) && str_contains($where, '/usb')) {
            $out[$uuid] = $devs[$dev];
        }
    }
    return $out;
}

/**
 * Unmounts a target's disk: synced and unmounted, each waited for while the disk moves (targetRunMoving()); busy or given
 * up: detached lazily - never with $lazy false (a reader's read-only mount, round 4 review A2: it stays mounted and is
 * said as «being read» on both desks while something outside the office's lock still stands on it; false). true = «may be unplugged»: written out without an error, unmounted, and the filesystem gone from
 * the kernel (targetReleased()); false = anything less. The caller's
 * Kopia calls have ended (they are synchronous) - a disk is never detached under a Kopia still writing there, it
 * would make its folders anew in the RAM folder underneath. After a detach the mount folder stays (the engine's
 * target_unmount: the same rule).
 *
 * $why (round 6, review 5 F5/K1) says what «false» was: 'busy' (umount refused - something stands on the mount, it stays),
 * 'hangs' (a sync or umount not done in time - left behind waiting in the kernel, or killed at the limit; it stays), 'held' (unmounted, but the server
 * still holds the filesystem - not mounted here any more), 'write' (unmounted, the sync said an error); '' with true. A sync or
 * umount of this target left behind and still waiting: never a second one beside it - without $lazy at once 'hangs' (one
 * click of a reader on a disk that hangs stands TARGET_STILL, the next ones say so at once and leave nothing behind).
 *
 * @param-out string $why
 */
function targetUnmount(string $id, array $ctx = [], bool $lazy = true, ?string &$why = null): bool
{
    $why = '';
    $mount = targetMountPoint($id, $ctx);
    $dev = targetMountSource($mount, $ctx);
    if ($dev === null) {
        @rmdir($mount);
        return true;
    }
    if (!$lazy && targetLeftWaits($id)) {
        $why = 'hangs';
        return false;
    }
    $s = targetMountIsReadOnly($mount, $ctx) ? [0, '', ''] : targetRunMoving([targetBin('sync', $ctx), '-f', $mount], $dev, $ctx);      // nothing to sync on a read-only mount (a reader's)
    // a sync left behind waits in the kernel with the disk open: an unmount could only wait with it
    $u = runWasLeft($s) ? $s : targetRunMoving([targetBin('umount', $ctx), $mount], $dev, $ctx);
    if (runWasLeft($u) && ($GLOBALS['runLeft'] ?? []) !== []) {
        $GLOBALS['targetLeft'][$id] = end($GLOBALS['runLeft']);       // the one just left behind (runAll()): asked before the next try
    }
    if ($u[0] !== 0) {
        if (!$lazy) {
            // round 7 (review 6 K4): any sync or umount ended by the time limit hangs - left behind or killed; only a refusal is «busy»
            $why = $u[0] === 124 ? 'hangs' : 'busy';
            if ($why === 'hangs') {
                logLine("Target $id: its disk was not written out or unmounted in time - it does not answer, the mount stays ($mount)");
            }
            return false;                                      // a reader's mount someone still stands on: stays mounted, said as read (review A2)
        }
        if (targetMountSource($mount, $ctx) !== null) {
            run([targetBin('umount', $ctx), '-l', $mount], 20);
        }
        logLine("Target $id: its disk was " . ($u[0] === 124 ? 'not written out in time' : 'busy') . " - detached lazily ($mount)");
        return false;
    }
    @rmdir($mount);
    if ($s[0] !== 0) {
        $why = 'write';
        logLine("Target $id: the server could not write everything to its disk - " . substr(trim($s[2]), 0, 200));
        return false;
    }
    if (!targetReleased($dev, $mount, $ctx)) {
        $why = 'held';
        logLine("Target $id: its disk is unmounted, but the server still holds its filesystem - not to be unplugged yet ($dev)");
        return false;
    }
    return true;
}

/** A sync or umount of this target that targetUnmount() left behind, still waiting in the kernel (forgotten once it ended) */
function targetLeftWaits(string $id): bool
{
    $p = $GLOBALS['targetLeft'][$id] ?? null;
    if (is_resource($p) && !empty(proc_get_status($p)['running'])) {
        return true;
    }
    unset($GLOBALS['targetLeft'][$id]);
    return false;
}

/**
 * The Kopia container's mapping of the folder the targets are mounted in, from its inspect: null when it maps none;
 * 'ok' only read/write and as a slave (or shared) — a disk mounted after the container started reaches it only then.
 * A folder above it mapped (never «/») counts as well, the deepest one — the engine's rule (target_mapping_ok, k_map):
 * `target` is then where the targets' folder appears inside.
 *
 * @return array{host: string, target: string, rw: bool, slave: bool, ok: bool}|null
 */
function targetMapping(array $inspect, array $ctx = []): ?array
{
    $root = $ctx['root'] ?? TARGET_ROOT;
    $best = null;
    $len = -1;
    foreach ((array) ($inspect['Mounts'] ?? []) as $m) {
        $src = is_array($m) && ($m['Type'] ?? 'bind') === 'bind' ? rtrim((string) ($m['Source'] ?? ''), '/') : '';
        if ($src !== '' && ($src === $root || str_starts_with($root, "$src/")) && strlen($src) > $len) {
            $rw = !empty($m['RW']);
            $slave = in_array((string) ($m['Propagation'] ?? ''), ['slave', 'rslave', 'shared', 'rshared'], true);
            $len = strlen($src);
            $best = ['host' => $root, 'target' => rtrim((string) ($m['Destination'] ?? ''), '/') . substr($root, $len) ?: '/', 'rw' => $rw, 'slave' => $slave, 'ok' => $rw && $slave];
        }
    }
    return $best;
}

/**
 * The RAM guard: the target's marker, with this id, read from INSIDE the container at $inside/<id> — proves that the
 * mount reached the container (propagation) and that Kopia will not look at the RAM folder underneath.
 */
function targetSeenInside(string $container, string $id, string $inside = TARGET_INSIDE, string $docker = 'docker'): bool
{
    if (!preg_match(TARGET_ID_RE, $id) || !preg_match('#^/[A-Za-z0-9._/-]{1,200}$#D', $inside)) {
        return false;
    }
    [$exit, $out] = houseDocker(['exec', $container, 'cat', "$inside/$id/" . TARGET_MARKER], 30, $docker);
    $j = $exit === 0 ? json_decode(substr($out, 0, 4096), true) : null;
    return is_array($j) && ($j['id'] ?? null) === $id;
}

/**
 * What the engine noted of a target's disk (state/target-<id>/disk.json, exactly its shape) — for the pages: plugged in,
 * being written, may be unplugged, not plugged in since. null: never looked at.
 *
 * @return array{present: bool, mounted: bool, safe_to_unplug: bool, dev: string, device: string, last_seen: int, last_copy: int, absent_since: int, told: list<int>, time: int}|null
 */
function targetDiskState(string $id, array $ctx = []): ?array
{
    if (!preg_match(TARGET_ID_RE, $id)) {
        return null;
    }
    $file = ($ctx['state'] ?? BACKUP_DATA_DIR . '/state') . "/target-$id/disk.json";
    $j = is_link($file) ? null : readJson($file);
    if ($j === null || ($j['v'] ?? null) !== 1 || ($j['id'] ?? null) !== $id) {
        return null;
    }
    $int = fn ($v) => is_int($v) || is_float($v) ? max(0, (int) $v) : 0;
    $str = fn ($v) => is_string($v) && preg_match('/^[A-Za-z0-9._:+-]{0,200}$/D', $v) ? $v : '';
    return ['present' => ($j['present'] ?? null) === true, 'mounted' => ($j['mounted'] ?? null) === true, 'safe_to_unplug' => ($j['safe_to_unplug'] ?? null) === true,
            'dev' => $str($j['dev'] ?? null), 'device' => $str($j['device'] ?? null), 'last_seen' => $int($j['last_seen'] ?? 0), 'last_copy' => $int($j['last_copy'] ?? 0),
            'absent_since' => $int($j['absent_since'] ?? 0), 'told' => array_values(array_map($int, array_filter((array) ($j['told'] ?? []), 'is_numeric'))),
            'time' => $int($j['time'] ?? 0)];
}

/** What a reading of a target's marker can say (targetMarkerWord()) */
const TARGET_MARKER_WORDS = ['mine', 'other_server', 'wrong_disk', 'no_marker'];

/**
 * The last real reading of a target's marker (state/target-<id>/marker.json, review M1 F4/F5): by the engine's step that read it, or by
 * a reader here - Mr. Restori's look, his «Take over as this server's». A step that never got to the marker (not plugged in, busy)
 * leaves it as it is. `whose` (TARGET_MARKER_WORDS), `server_id` this server's id at that moment, `name` the server the marker names
 * ('' none), `time`; `adopted` when this server took the disk over (Mr. Restori: «Take over…», review M2) - kept by every later
 * reading that finds it this server's, so that the engine's next step knows why another server's token is on it. null: none yet,
 * or not in exactly this shape.
 *
 * @return array{whose: string, server_id: string, name: string, time: int, adopted: ?int}|null
 */
function targetMarkerWord(string $id, array $ctx = []): ?array
{
    if (!preg_match(TARGET_ID_RE, $id)) {
        return null;
    }
    $file = ($ctx['state'] ?? BACKUP_DATA_DIR . '/state') . "/target-$id/marker.json";
    clearstatcache(true, $file);
    $j = is_link($file) ? null : readJson($file);
    if ($j === null || ($j['v'] ?? null) !== 1 || ($j['id'] ?? null) !== $id || !in_array($j['whose'] ?? null, TARGET_MARKER_WORDS, true)
            || !is_string($j['server_id'] ?? null) || !preg_match('/^[0-9a-f]{16}$/D', $j['server_id']) || !is_int($j['time'] ?? null)) {
        return null;
    }
    $name = $j['name'] ?? '';
    return ['whose' => $j['whose'], 'server_id' => $j['server_id'], 'name' => is_string($name) && strlen($name) <= 200 && !preg_match('/[\x00-\x1f\x7f]/', $name) ? $name : '',
            'time' => max(0, $j['time']), 'adopted' => is_int($j['adopted'] ?? null) && $j['adopted'] > 0 ? $j['adopted'] : null];
}

/**
 * A reading of a target's marker here, noted (targetMarkerWord()). $adopted: this server took it over just now (its time); else a
 * take-over noted before stays while the disk is this server's. false: not noted (no server id, no folder for it)
 */
function targetMarkerWordWrite(string $id, string $whose, string $name, array $ctx = [], ?int $adopted = null): bool
{
    $sid = targetServerId($ctx);
    if ($sid === null || !preg_match(TARGET_ID_RE, $id) || !in_array($whose, TARGET_MARKER_WORDS, true)) {
        return false;
    }
    $dir = ($ctx['state'] ?? BACKUP_DATA_DIR . '/state') . "/target-$id";
    if (is_link($dir) || (!is_dir($dir) && !@mkdir($dir, 0700, true))) {
        return false;
    }
    $name = strlen($name) <= 200 && !preg_match('/[\x00-\x1f\x7f]/', $name) ? $name : '';
    $was = targetMarkerWord($id, $ctx);
    $adopted ??= $whose === 'mine' && $was !== null && $was['whose'] === 'mine' ? $was['adopted'] : null;
    try {
        writeAtomic("$dir/marker.json", jsonEncode(['v' => 1, 'id' => $id, 'whose' => $whose, 'server_id' => $sid, 'name' => $name, 'time' => time()]
            + ($adopted !== null ? ['adopted' => $adopted] : [])), 0600, 0, 0);
    } catch (Throwable) {
        return false;
    }
    return true;
}

/**
 * This server's own target whose marker names another server (a new USB stick here, or taken over), by the last real reading of it
 * under this server's id: that server's name ('' the marker names none). null: not so, or not read since this server's id is this one.
 */
function targetOtherMark(string $id, array $ctx = []): ?string
{
    $w = targetMarkerWord($id, $ctx);
    return $w !== null && $w['whose'] === 'other_server' && $w['server_id'] === targetServerId($ctx) ? $w['name'] : null;
}

/**
 * lsblk's JSON of the block devices: $ctx['lsblk'] (the text), $ctx['lsblk_file'] (a file, read at every call), the
 * tests' OFFICE_LSBLK for a whole run (a file; none there: no disks - a test server's own disks are never seen by a
 * test), else the host's lsblk. null: it did not answer.
 */
function targetLsblk(array $ctx = []): ?string
{
    if (isset($ctx['lsblk'])) {
        return (string) $ctx['lsblk'];
    }
    $env = getenv('OFFICE_LSBLK');
    $file = $ctx['lsblk_file'] ?? (is_string($env) && $env !== '' ? $env : null);
    if ($file !== null) {
        return is_file($file) && !is_link($file) ? (string) @file_get_contents($file, false, null, 0, 1 << 20) : '{"blockdevices":[]}';
    }
    [$exit, $raw] = run(['lsblk', '-J', '-b', '-o', 'NAME,PATH,TYPE,TRAN,SIZE,RM,VENDOR,MODEL,SERIAL,FSTYPE,LABEL,UUID,MOUNTPOINT,PTTYPE'], 20);
    return $exit === 0 ? $raw : null;
}

/**
 * The USB disks a target could live on, as the kernel names them now (lsblk — never devs.ini, which isn't rewritten at
 * a plug-in, never HOTPLUG): TRAN = usb, a whole disk, with a medium (size > 0: a card reader's empty slots are out),
 * not the boot stick (a partition mounted at /boot, or labelled UNRAID), nothing Unraid has assigned (disks.ini).
 * No disk is read for it. `fits`: big enough (TARGET_MIN_BYTES) and not removable media (a stick). `id` (by-id) and
 * `serial` are hints for the page only — never identity. `held`: something sits on it or on a partition (a child that
 * isn't a partition: dm-crypt, LVM, md - opened elsewhere). What lsblk says of a filesystem comes from udev's memory:
 * the «empty» verdict asks the disk itself (targetDiskVerdict()).
 *
 * @return list<array{dev: string, name: string, size: int, vendor: string, model: string, serial: string, removable: bool, fits: bool,
 *                    pttype: string, held: bool,
 *                    parts: list<array{dev: string, name: string, part: bool, size: int, fstype: string, label: string, uuid: string, mount: ?string}>}>
 */
function targetUsbDisks(array $ctx = []): array
{
    $raw = targetLsblk($ctx);
    if ($raw === null) {
        return [];
    }
    $assigned = [];
    foreach (@parse_ini_file(targetHostFile($ctx, 'disks_ini', '/var/local/emhttp/disks.ini'), true, INI_SCANNER_RAW) ?: [] as $d) {
        $dev = trim((string) ($d['device'] ?? ''), " \"'");
        if ($dev !== '') {
            $assigned[$dev] = true;
        }
    }
    $str = fn ($v) => is_string($v) ? trim((string) preg_replace('/[\x00-\x1f\x7f]/', '', $v)) : '';
    $out = [];
    foreach ((array) (json_decode($raw, true)['blockdevices'] ?? []) as $b) {
        if (!is_array($b) || ($b['type'] ?? '') !== 'disk' || ($b['tran'] ?? '') !== 'usb' || !preg_match('/^[a-z][a-z0-9]{1,15}$/D', (string) ($b['name'] ?? ''))) {
            continue;
        }
        $size = (int) ($b['size'] ?? 0);
        $parts = [];
        $boot = $held = false;
        foreach (array_merge([$b], (array) ($b['children'] ?? [])) as $i => $p) {
            if (!is_array($p)) {
                continue;
            }
            $mount = is_string($p['mountpoint'] ?? null) && $p['mountpoint'] !== '' ? $p['mountpoint'] : null;
            $boot = $boot || $mount === '/boot' || $str($p['label'] ?? null) === 'UNRAID';
            $held = $held || ($i > 0 && (($p['type'] ?? '') !== 'part' || !empty($p['children'])));
            if ($i > 0 || $str($p['fstype'] ?? null) !== '') {
                $parts[] = ['dev' => $str($p['path'] ?? null) ?: '/dev/' . $str($p['name'] ?? null), 'name' => $str($p['name'] ?? null), 'part' => $i > 0 && ($p['type'] ?? '') === 'part',
                            'size' => (int) ($p['size'] ?? 0), 'fstype' => $str($p['fstype'] ?? null),
                            'label' => $str($p['label'] ?? null), 'uuid' => $str($p['uuid'] ?? null), 'mount' => $mount];
            }
        }
        if ($size <= 0 || $boot || isset($assigned[$b['name']])) {
            continue;
        }
        $removable = in_array($b['rm'] ?? false, [true, 1, '1'], true);
        $out[] = ['dev' => $str($b['path'] ?? null) ?: '/dev/' . $b['name'], 'name' => $b['name'], 'size' => $size, 'vendor' => $str($b['vendor'] ?? null), 'model' => $str($b['model'] ?? null),
                  'serial' => $str($b['serial'] ?? null), 'removable' => $removable, 'fits' => $size >= TARGET_MIN_BYTES && !$removable,
                  'pttype' => $str($b['pttype'] ?? null), 'held' => $held, 'parts' => $parts];
    }
    return $out;
}

// ===================================================================== a new disk: who may be offered, what is on it
//
// Release 2.0.0 piece 4 (concept §5). Before a USB disk becomes a backup target the office formats it itself - and it
// formats only what is EMPTY by a rule a person can follow: no partition table and no signature and nothing but zeros
// at its start and end, or a partition table without a partition. A disk that carries the office's own mark is
// offered (bring back from it, take it over, or wipe it and start anew - the page names the server and the last copy
// first). Anything else is named and refused: the user empties it on a PC or in Unassigned Devices. Read only, all of
// it: lsblk for the shape, `wipefs -n` and `blkid -p` on the disk and on every partition (lsblk's own filesystem
// column is udev's memory, not the disk), the first and the last MiB read through a handle. No foreign filesystem is
// ever mounted for a look - only an XFS with the office's label, read-only and without a log replay.

/** A partition table's signatures as libblkid names them (wipefs lists them beside the filesystems') */
const TARGET_PT_TYPES = ['dos', 'gpt', 'PMBR', 'atari', 'bsd', 'mac', 'sgi', 'sun', 'aix', 'solaris_x86', 'unixware', 'minix', 'ultrix'];
/** The table types whose partitions `partx` can count: only for these «a table without a partition» is ever said */
const TARGET_PT_COUNTED = ['dos', 'gpt', 'PMBR'];
/** What is read at a disk's start and at its end for «nothing but zeros» - the start well past where a first partition begins */
const TARGET_ZERO_HEAD = 16 << 20;
const TARGET_ZERO_BYTES = 1 << 20;
/** ... and so many pieces spread evenly over everything between (a disk whose first 100 MB were overwritten still holds its data behind them) */
const TARGET_ZERO_SPOTS = 256;
const TARGET_ZERO_SPOT  = 1 << 16;
/**
 * Where a first partition usually begins (bytes): LBA 63 (the old DOS start), 64 (Unraid's), 2048 (every current
 * tool) - on 512-byte and on 4K sectors. A disk whose table is gone still has its filesystem THERE, untouched, and
 * one run of a rescue tool brings it back: «no table, no signature at the start» alone is never «empty».
 */
const TARGET_OLD_STARTS = [32256, 32768, 1048576, 258048, 262144, 8388608];
/** The states of a disk the office may format (leftover and uso only on the user's own word for exactly that) */
const TARGET_FORMAT_STATES = ['empty', 'unfinished', 'leftover', 'uso'];

/** The tests' run (OFFICE_LSBLK names their disks): the host's own files and tools are never asked by default */
function targetTestRun(): bool
{
    $env = getenv('OFFICE_LSBLK');
    return is_string($env) && $env !== '';
}

/** A file of the host's a look reads: $ctx[$key], else the host's own - in the tests' run none */
function targetHostFile(array $ctx, string $key, string $default): string
{
    return isset($ctx[$key]) ? (string) $ctx[$key] : (targetTestRun() ? '/nonexistent/office-tests' : $default);
}

/** /dev/disk (the device links): $ctx['dev_disk'], the tests' OFFICE_DEV_DISK, the host's */
function targetDevDisk(array $ctx = []): string
{
    $env = getenv('OFFICE_DEV_DISK');
    return rtrim((string) ($ctx['dev_disk'] ?? (is_string($env) && $env !== '' ? $env : '/dev/disk')), '/');
}

/** A block device's node by its kernel name (sde, sde1) - $ctx['dev_root']: the tests' own /dev */
function targetDevNode(string $name, array $ctx = []): string
{
    return rtrim((string) ($ctx['dev_root'] ?? '/dev'), '/') . "/$name";
}

/**
 * A disk's name under /dev/disk/by-id (the link the formatting opens - once): the bridge's usb- name first, then the
 * drive's own (ata-, scsi-), never a wwn. null: udev made none - such a disk is not formatted.
 */
function targetDiskById(string $name, array $ctx = []): ?string
{
    $dir = targetDevDisk($ctx) . '/by-id';
    $node = @realpath(targetDevNode($name, $ctx));
    $best = null;
    $rank = 9;
    foreach ($node === false ? [] : (@scandir($dir) ?: []) as $l) {
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._:+@-]{0,199}$/D', $l) || str_starts_with($l, 'wwn-') || !is_link("$dir/$l") || @realpath("$dir/$l") !== $node) {
            continue;
        }
        $r = str_starts_with($l, 'usb-') ? 0 : 1;
        if ($r < $rank || ($r === $rank && strcmp($l, (string) $best) < 0)) {
            [$best, $rank] = [$l, $r];
        }
    }
    return $best;
}

/** A USB disk's vendor:product and bus/device numbers from sysfs (what a VM's USB passthrough names) */
function targetDiskUsbIds(string $name, array $ctx = []): array
{
    $p = @realpath(($ctx['sys_block'] ?? '/sys/class/block') . "/$name");
    for ($i = 0; $i < 16 && is_string($p) && strlen($p) > 1; $i++, $p = dirname($p)) {
        if (is_file("$p/idVendor") && is_file("$p/idProduct")) {
            $hex = fn (string $f) => str_pad(strtolower(preg_replace('/[^0-9A-Fa-f]/', '', (string) @file_get_contents("$p/$f", false, null, 0, 16))), 4, '0', STR_PAD_LEFT);
            $num = fn (string $f) => (int) trim((string) @file_get_contents("$p/$f", false, null, 0, 16));
            return [$hex('idVendor') . ':' . $hex('idProduct'), $num('busnum') . '/' . $num('devnum')];
        }
    }
    return [];
}

/**
 * The disks of VMs, read from libvirt's own files (no command): every defined VM's disk sources by path
 * (/etc/libvirt/qemu/<vm>.xml - also of a VM that is off: its disk stays its disk) and, of the running ones
 * (/run/libvirt/qemu/<vm>.xml, with what was plugged in live), the disk sources and the USB devices passed through.
 *
 * @return array{devs: array<string, string>, usb: array<string, string>, blind: bool}  kernel or by-id name => VM; "vvvv:pppp" or "bus/dev" => VM;
 *                `blind`: a VM's file was there and could not be read
 */
function targetVmDisks(array $ctx = []): array
{
    $devs = $usb = [];
    $blind = false;
    foreach ([[targetHostFile($ctx, 'libvirt_etc', '/etc/libvirt/qemu'), false], [targetHostFile($ctx, 'libvirt_run', '/run/libvirt/qemu'), true]] as [$dir, $running]) {
        $files = @glob("$dir/*.xml") ?: [];           // no folder: no VM service - nothing to read is not «not readable»
        $blind = $blind || count($files) > 200;
        foreach (array_slice($files, 0, 200) as $file) {
            if (is_link($file) || (int) @filesize($file) > (2 << 20) || !is_string($xml = @file_get_contents($file))) {
                $blind = true;                         // a VM's file that is there and cannot be read: its disks are not known
                continue;
            }
            $vm = preg_match('#<name>([^<]{1,200})</name>#', $xml, $m) ? html_entity_decode($m[1], ENT_QUOTES | ENT_XML1) : basename($file, '.xml');
            preg_match_all('#<disk\b.*?</disk>#s', $xml, $disks);
            foreach ($disks[0] as $d) {
                if (preg_match('#<source\b[^>]*\b(?:dev|file)=([\'"])(/[^\'"]{1,400})\1#', $d, $m)) {     // file=: a device given as a «file» (hand-written XML)
                    $path = html_entity_decode($m[2], ENT_QUOTES | ENT_XML1);
                    $real = @realpath($path);
                    $devs[basename($path)] = $vm;                  // its by-id name, or sdX as written
                    if (is_string($real)) {
                        $devs[basename($real)] = $vm;              // what it is now
                    }
                }
            }
            if (!$running) {
                continue;
            }
            preg_match_all('#<hostdev\b[^>]*\btype=([\'"])usb\1.*?</hostdev>#s', $xml, $hosts);
            foreach ($hosts[0] as $h) {
                if (preg_match('#<vendor\b[^>]*\bid=([\'"])(?:0x)?([0-9A-Fa-f]{1,4})\1#', $h, $v) && preg_match('#<product\b[^>]*\bid=([\'"])(?:0x)?([0-9A-Fa-f]{1,4})\1#', $h, $p)) {
                    $usb[str_pad(strtolower($v[2]), 4, '0', STR_PAD_LEFT) . ':' . str_pad(strtolower($p[2]), 4, '0', STR_PAD_LEFT)] = $vm;
                }
                if (preg_match('#<source\b.*?<address\b([^>]*)>#s', $h, $a) && preg_match('#\bbus=([\'"])(\d{1,4})\1#', $a[1], $b) && preg_match('#\bdevice=([\'"])(\d{1,4})\1#', $a[1], $dv)) {
                    $usb[(int) $b[2] . '/' . (int) $dv[2]] = $vm;
                }
            }
        }
    }
    return ['devs' => $devs, 'usb' => $usb, 'blind' => $blind];
}

/**
 * Who has block devices open right now, from /proc/<pid>/fd alone (no disk is read): kernel name => the process's
 * name. A running preclear, dd, badblocks or a qemu that was given the disk as a plain file hold it open without any
 * lock and without a holder in sysfs - formatting under them is never right. This process itself is left out (the
 * formatting holds the disk's handle). null: /proc could not be read.
 *
 * @return array<string, string>|null
 */
function targetDevOpen(array $ctx = []): ?array
{
    $proc = isset($ctx['proc_root']) ? (string) $ctx['proc_root'] : (targetTestRun() ? null : '/proc');
    if ($proc === null) {
        return [];
    }
    $dev = rtrim((string) ($ctx['dev_root'] ?? '/dev'), '/') . '/';
    $pids = @scandir($proc);
    if ($pids === false) {
        return null;
    }
    $open = [];
    foreach ($pids as $pid) {
        if (!ctype_digit($pid) || (int) $pid === getmypid()) {
            continue;
        }
        foreach (@scandir("$proc/$pid/fd") ?: [] as $fd) {               // gone meanwhile, or a kernel thread: nothing
            $to = ctype_digit($fd) ? @readlink("$proc/$pid/fd/$fd") : false;
            if (is_string($to) && str_starts_with($to, $dev)) {
                $name = substr(preg_replace('/ \(deleted\)$/D', '', $to), strlen($dev));
                if (preg_match('/^[a-z][a-z0-9]{1,20}$/D', $name)) {
                    $open[$name] ??= trim((string) @file_get_contents("$proc/$pid/comm", false, null, 0, 64)) ?: "pid $pid";
                }
            }
        }
    }
    return $open;
}

/**
 * What the server does with its block devices right now - asked once for a whole list of disks: what is mounted
 * (/proc/mounts, /proc/swaps), the members of imported ZFS pools (`zpool status -P -L`), the VMs' disks, who has a
 * device open (targetDevOpen()), what Unraid notes of the disks outside array and pools (devs.ini - a hint: it isn't
 * rewritten at a plug-in), this server's targets.
 * `blind`: the sources that could NOT be read (Unraid's disks.ini, the mounts, the swaps, ZFS not answering although
 * it is loaded, a VM's file, /proc) - then no disk is offered at all (targetDiskExcluded(): no_facts). A second net
 * exists for each (the verdict refuses a pool's member, wipefs a mounted device), but «could not ask» is never «no».
 */
function targetDiskFacts(array $ctx = []): array
{
    $blind = [];
    $real = !targetTestRun();
    $ini = targetHostFile($ctx, 'disks_ini', '/var/local/emhttp/disks.ini');
    if (($real || isset($ctx['disks_ini'])) && (!is_file($ini) || @parse_ini_file($ini, true, INI_SCANNER_RAW) === false)) {
        $blind[] = 'disks.ini';
    }
    $mounted = [];
    foreach ([[$ctx['mounts'] ?? '/proc/mounts', true, 'mounts'], [targetHostFile($ctx, 'swaps', '/proc/swaps'), $real || isset($ctx['swaps']), 'swaps']] as [$file, $must, $what]) {
        $lines = @file($file, FILE_IGNORE_NEW_LINES);
        if ($lines === false && $must) {
            $blind[] = $what;
        }
        foreach ($lines ?: [] as $line) {
            $f = preg_split('/\s+/', $line) ?: [];
            if (str_starts_with((string) ($f[0] ?? ''), '/')) {
                $real0 = @realpath($f[0]);
                $mounted[basename(is_string($real0) ? $real0 : $f[0])] = isset($f[1]) && str_starts_with($f[1], '/') ? str_replace('\040', ' ', $f[1]) : 'swap';
            }
        }
    }
    $pools = [];
    if (array_key_exists('zpool_status', $ctx)) {
        $z = is_string($ctx['zpool_status']) ? $ctx['zpool_status'] : null;         // the tests: false = it did not answer
    } elseif (!$real) {
        $z = '';
    } else {
        [$exit, $z] = run(['zpool', 'status', '-P', '-L'], 30);
        $z = $exit === 0 ? $z : (file_exists('/dev/zfs') ? null : '');               // ZFS not loaded: no pool can be imported
    }
    if ($z === null) {
        $blind[] = 'zpool';
    }
    $pool = '';
    foreach (explode("\n", (string) $z) as $line) {
        if (preg_match('/^\s*pool:\s*(\S+)/', $line, $m)) {
            $pool = $m[1];
        } elseif (preg_match('#^\s+(/\S+)\s#', $line, $m)) {
            $pools[basename($m[1])] = $pool;
        }
    }
    $devs = [];
    foreach (readCfg(targetHostFile($ctx, 'devs_ini', '/var/local/emhttp/devs.ini'), true) as $d) {
        if (preg_match('/^[a-z][a-z0-9]{1,15}$/D', (string) ($d['device'] ?? ''))) {
            $devs[$d['device']] = $d;
        }
    }
    $vm = targetVmDisks($ctx);
    if ($vm['blind']) {
        $blind[] = 'vm';
    }
    $open = targetDevOpen($ctx);
    if ($open === null) {
        $blind[] = 'proc';
    }
    return ['mounted' => $mounted, 'pools' => $pools, 'vm' => $vm, 'devs' => $devs, 'open' => $open ?? [], 'blind' => $blind,
            'targets' => backupReadTargets($ctx['targets_file'] ?? null)];
}

/**
 * Why a USB disk is not offered as a new target - null: it may be looked at. Never offered (concept §5): a stick or
 * a card (removable media - also when Unraid's devs.ini says so: removable and on USB, the rule the heat sources
 * use for a stick, kept here in the core's own words), under 32 GB, a disk that is a
 * backup target of this server already, anything mounted (swap too), anything something sits on (holders: dm-crypt,
 * LVM, md) or another process has open (preclear, dd - `by` names it), a member of an imported ZFS pool, a VM's disk
 * - by a disk source or, of a running VM, by USB passthrough -, a disk udev gave no by-id name, a disk a formatting's
 * tool was left behind on ($ctx['held'], by by-id name - until that process is gone, whatever the disk is used for else); and EVERY disk while
 * one of the server's own lists could not be read (no_facts - targetDiskFacts()'s `blind`). (The boot stick, a card reader's empty slot and what Unraid has assigned are not
 * even listed: targetUsbDisks().)
 *
 * @return array{why: string, params: array<string, string>}|null
 */
function targetDiskExcluded(array $d, array $facts, array $ctx = []): ?array
{
    $names = array_merge([$d['name']], array_values(array_filter(array_column($d['parts'], 'name'), fn ($n) => $n !== '' && $n !== $d['name'])));
    $no = fn (string $why, array $params = []) => ['why' => $why, 'params' => $params];
    foreach ($d['parts'] as $p) {
        foreach ($facts['targets'] as $id => $t) {
            if ($p['uuid'] !== '' && ($t['kind'] ?? '') === 'usb' && strcasecmp((string) ($t['fs_uuid'] ?? ''), $p['uuid']) === 0) {
                return $no('is_target', ['name' => (string) $t['name'], 'id' => (string) $id]);
            }
        }
    }
    $ini = $facts['devs'][$d['name']] ?? [];
    if ($d['removable'] || (($ini['removable'] ?? '0') === '1' && strtolower(trim((string) ($ini['transport'] ?? ''))) === 'usb')) {
        return $no('stick');
    }
    if ($d['size'] < TARGET_MIN_BYTES) {
        return $no('small');
    }
    if ($facts['blind']) {
        return $no('no_facts', ['what' => implode(', ', $facts['blind'])]);
    }
    foreach ($d['parts'] as $p) {
        if ($p['mount'] !== null) {
            return $no('mounted', ['path' => $p['mount']]);
        }
    }
    foreach ($names as $n) {
        if (isset($facts['mounted'][$n])) {
            return $no('mounted', ['path' => $facts['mounted'][$n]]);
        }
    }
    $sys = $ctx['sys_block'] ?? '/sys/class/block';
    foreach ($names as $n) {
        $holders = @scandir("$sys/$n/holders");
        if ($holders === false) {
            return $no('no_facts', ['what' => 'sysfs']);             // the kernel's own word on who sits on it: not readable
        }
        if ($d['held'] || count($holders) > 2) {
            return $no('in_use');
        }
    }
    foreach ($names as $n) {
        if (isset($facts['open'][$n])) {
            return $no('in_use', ['by' => $facts['open'][$n]]);
        }
    }
    foreach ($names as $n) {
        if (isset($facts['pools'][$n])) {
            return $no('in_pool', ['pool' => $facts['pools'][$n]]);
        }
    }
    $byId = targetDiskById($d['name'], $ctx);
    if ($byId !== null && isset($ctx['held'][$byId])) {
        return $no('in_use', ['by' => (string) $ctx['held'][$byId]]);
    }
    foreach (array_merge($names, $byId !== null ? [$byId] : []) as $n) {
        if (isset($facts['vm']['devs'][$n])) {
            return $no('vm_disk', ['vm' => $facts['vm']['devs'][$n]]);
        }
    }
    foreach (targetDiskUsbIds($d['name'], $ctx) as $u) {
        if (isset($facts['vm']['usb'][$u])) {
            return $no('vm_disk', ['vm' => $facts['vm']['usb'][$u]]);
        }
    }
    return $byId === null ? $no('no_id') : null;
}

/**
 * The signatures on one block device, read only: `wipefs -n` lists every one (also a backup superblock's, a partition
 * table's), `blkid -p` asks the device a second time (its answer «more than one, can't decide» is a signature too).
 * null: a tool did not answer - then nothing is said about the device, least of all «empty».
 *
 * @return array{sigs: list<array{type: string, uuid: string, label: string, offset: string}>, entry: string, start: int}|null
 */
function targetDiskProbe(string $node, array $ctx = []): ?array
{
    $clean = fn ($v, int $max = 64) => is_string($v) ? substr(trim((string) preg_replace('/[\x00-\x1f\x7f]/', '', $v)), 0, $max) : '';
    [$exit, $out] = run([targetBin('wipefs', $ctx), '-n', '-J', $node], 60);
    if ($exit !== 0) {
        return null;
    }
    $j = trim($out) === '' ? ['signatures' => []] : json_decode($out, true);
    if (!is_array($j) || !is_array($j['signatures'] ?? null)) {
        return null;
    }
    $sigs = [];
    foreach ($j['signatures'] as $s) {
        if (!is_array($s) || $clean($s['type'] ?? null) === '') {
            return null;                                 // a row that names no type: something is there and it is not known what
        }
        $sigs[] = ['type' => $clean($s['type']), 'uuid' => $clean($s['uuid'] ?? null), 'label' => $clean($s['label'] ?? null), 'offset' => $clean($s['offset'] ?? null, 24)];
    }
    // blkid answers 2 for «nothing found» AND for a device it could not open: 2 alone would prove nothing - wipefs
    // above had to read the same device (exit 0) first, and «empty» also needs both ends read through the handle
    [$exit, $out] = run([targetBin('blkid', $ctx), '-p', '-o', 'export', $node], 60);
    if (!in_array($exit, [0, 2, 8], true)) {         // 2: nothing found; 8: more than one, ambivalent
        return null;
    }
    $kv = [];
    foreach (explode("\n", $out) as $line) {
        if (preg_match('/^([A-Z_]+)=(.*)$/D', $line, $m)) {
            $kv[$m[1]] = $m[2];
        }
    }
    $types = array_column($sigs, 'type');
    foreach (['TYPE', 'PTTYPE'] as $k) {
        if ($clean($kv[$k] ?? null) !== '' && !in_array($clean($kv[$k]), $types, true)) {
            $sigs[] = ['type' => $clean($kv[$k]), 'uuid' => $k === 'TYPE' ? $clean($kv['UUID'] ?? null) : '', 'label' => $k === 'TYPE' ? $clean($kv['LABEL'] ?? null) : '', 'offset' => ''];
        }
    }
    if ($exit === 8) {
        $sigs[] = ['type' => 'ambivalent', 'uuid' => '', 'label' => '', 'offset' => ''];
    }
    return ['sigs' => $sigs, 'entry' => $clean($kv['PART_ENTRY_NAME'] ?? null), 'start' => ctype_digit($kv['PART_ENTRY_OFFSET'] ?? '') ? (int) $kv['PART_ENTRY_OFFSET'] : -1];
}

/** How many partitions the table on a disk names, read from the disk (partx - not the kernel's memory); null: not readable */
function targetDiskTableParts(string $node, array $ctx = []): ?int
{
    [$exit, $out] = run([targetBin('partx', $ctx), '-g', '-o', 'NR', $node], 60);
    return $exit === 0 ? count(array_filter(array_map('trim', explode("\n", $out)), fn ($l) => $l !== '')) : null;
}

/**
 * What lies where a first partition usually begins (TARGET_OLD_STARTS) on a disk that shows no partition: `blkid -p
 * -O <offset>` at each - a filesystem (or anything else libblkid knows) found there is the content of a partition
 * whose table is gone. Read only. null: blkid did not answer - then nothing is said about the disk.
 *
 * @return list<array{type: string, uuid: string, label: string, offset: string}>|null
 */
function targetDiskOldStarts(string $node, int $size, array $ctx = []): ?array
{
    $clean = fn ($v, int $max = 64) => is_string($v) ? substr(trim((string) preg_replace('/[\x00-\x1f\x7f]/', '', $v)), 0, $max) : '';
    $hits = [];
    foreach (TARGET_OLD_STARTS as $at) {
        if ($at + (1 << 20) > $size) {
            continue;
        }
        [$exit, $out] = run([targetBin('blkid', $ctx), '-p', '-o', 'export', '-O', (string) $at, $node], 60);
        if ($exit === 2) {
            continue;                                    // nothing there (the device itself was read before: targetDiskProbe())
        }
        if (!in_array($exit, [0, 8], true)) {
            return null;
        }
        $kv = [];
        foreach (explode("\n", $out) as $line) {
            if (preg_match('/^([A-Z_]+)=(.*)$/D', $line, $m)) {
                $kv[$m[1]] = $m[2];
            }
        }
        $type = $clean($kv['TYPE'] ?? null) ?: $clean($kv['PTTYPE'] ?? null);
        $hits[] = ['type' => $exit === 8 || $type === '' ? 'ambivalent' : $type, 'uuid' => $clean($kv['UUID'] ?? null), 'label' => $clean($kv['LABEL'] ?? null), 'offset' => (string) $at];
    }
    return $hits;
}

/**
 * A disk's (or a partition's) size and whether its start (from byte $from to TARGET_ZERO_HEAD), TARGET_ZERO_SPOTS pieces
 * spread over what follows and - $tail - its last MiB hold nothing but zeros, read through one handle (the formatting's own, held and locked; a look opens one for the moment).
 * `hash`: of what was read when it is NOT all zeros - the disk's content, for its key (two disks behind the same
 * bridge name and serial are told apart by it); null when zeros. null: not readable.
 *
 * @param resource|null $h
 * @return array{size: int, zero: bool, hash: ?string}|null
 */
function targetDiskZero(string $node, mixed $h = null, int $from = 0, bool $tail = true): ?array
{
    $own = !is_resource($h);
    $h = $own ? @fopen($node, 'rb') : $h;
    if (!is_resource($h)) {
        return null;
    }
    try {
        if (fseek($h, 0, SEEK_END) !== 0 || !is_int($size = ftell($h)) || $size <= 0) {
            return null;
        }
        $spans = [[min($from, $size), min(TARGET_ZERO_HEAD, $size)]];
        $last = $size - TARGET_ZERO_BYTES - TARGET_ZERO_SPOT;                    // the last MiB is $tail's (a table's backup lies there)
        for ($i = 1; $last > TARGET_ZERO_HEAD && $i <= TARGET_ZERO_SPOTS; $i++) {
            $at = TARGET_ZERO_HEAD + intdiv(intdiv($last - TARGET_ZERO_HEAD, TARGET_ZERO_SPOTS) * $i, 4096) * 4096;
            $spans[] = [$at, $at + TARGET_ZERO_SPOT];
        }
        if ($tail && $size > TARGET_ZERO_HEAD) {
            $spans[] = [max(TARGET_ZERO_HEAD, $size - TARGET_ZERO_BYTES), $size];
        }
        $hash = null;
        $n = 0;
        foreach ($spans as [$at, $end]) {
            if ($at < $end && fseek($h, $at) !== 0) {
                return null;
            }
            for (; $at < $end; $at += strlen($buf), $n++) {
                $want = min(1 << 20, $end - $at);
                runApartBeat(TARGET_MOUNT_WAIT);
                for ($buf = ''; strlen($buf) < $want && !feof($h);) {
                    $chunk = fread($h, $want - strlen($buf));
                    if ($chunk === false || $chunk === '') {
                        break;
                    }
                    $buf .= $chunk;
                }
                if (strlen($buf) !== $want) {
                    return null;
                }
                if ($hash === null && strspn($buf, "\0") !== $want) {
                    $hash = hash_init('sha256');
                    hash_update($hash, "uso-disk-content:$n;");          // the zero pieces before it, by their count
                }
                if ($hash !== null) {
                    hash_update($hash, $buf);
                }
            }
        }
        return ['size' => $size, 'zero' => $hash === null, 'hash' => $hash === null ? null : hash_final($hash)];
    } finally {
        if ($own) {
            fclose($h);
        }
    }
}

/**
 * A filesystem mkfs never finished: its superblock still says «in progress» (sb_inprogress, set by its first write,
 * cleared by its last). No kernel mounts such a filesystem - nobody can have put a file on it since. Read from the
 * partition itself; anything else, or not readable: false.
 */
function targetXfsInProgress(string $node): bool
{
    $b = @file_get_contents($node, false, null, 0, 512);
    return is_string($b) && strlen($b) === 512 && str_starts_with($b, 'XFSB') && $b[126] === "\x01";
}

/**
 * Is an XFS's log clean (`xfs_logprint -t`: «state: <CLEAN>»)? The look mounts without a log replay, so on a disk that was
 * pulled while mounted a file can exist that only the log knows - a top seen to be empty then proves nothing. Not
 * answered, not understood, no such tool: not clean.
 */
function targetXfsLogClean(string $node, array $ctx = []): bool
{
    [$exit, $out] = run([targetBin('xfs_logprint', $ctx), '-t', $node], 60);
    return $exit === 0 && preg_match_all('/\bstate:\s*<([A-Z]+)>/', $out, $m) === 1 && $m[1][0] === 'CLEAN';
}

/** What a signature is, for the page's sentence: a filesystem (its name), or what makes a disk part of something */
function targetSigKind(string $type): string
{
    return match (true) {
        $type === 'crypto_LUKS' => 'luks',
        $type === 'BitLocker' => 'bitlocker',
        $type === 'zfs_member' => 'zfs',
        in_array($type, ['LVM2_member', 'LVM1_member'], true) => 'lvm',
        str_ends_with($type, '_raid_member') || in_array($type, ['bcache', 'drbd', 'mdraid'], true) => 'raid',
        in_array($type, TARGET_PT_TYPES, true) => 'table',
        $type === 'ambivalent' => 'data',
        default => 'fs',
    };
}

/**
 * The verdict on one USB disk (concept §5's table), read only. $d: one of targetUsbDisks(), not excluded
 * (targetDiskExcluded() - nothing of it is mounted). $h: the formatting's handle (the race guard reads through it).
 *
 * The one rule over all of it: «empty» means looked at and SEEN to be empty. A look that failed, ran into its limit or
 * could not be mounted is never `empty` and never `unfinished` (the two states that are formatted without a further
 * word) - it is `unreadable`, or a state that asks. The table of all verdicts: docs/DEVELOPMENT.md.
 *
 *   empty       why blank: no partition table, no signature, the first 16 MiB, 256 pieces over the whole disk and the
 *               last MiB nothing but zeros
 *               why table_empty: a partition table (MBR, GPT) without a partition, no other signature, nothing but
 *               zeros from the first MiB's end to 16 MiB and in those pieces
 *               - and for both: nothing libblkid knows where a first partition usually begins (TARGET_OLD_STARTS)
 *   uso         the office's own: ONE partition, XFS, label USO-xxxx, the marker on it (read through a read-only
 *               mount without log replay) - `uso` says whose (targetMarkerWhose()), the server's name, since when,
 *               when it was last written to. Formatted only on the user's word for exactly that.
 *   unfinished  a formatting of this server's that did not end (its journal, $ctx['journals']: this disk by its by-id
 *               name and size, wiped, never written to targets.ini) and the disk as it left it: one partition named
 *               and placed as the office makes it, and in it
 *               - no signature and nothing but zeros (start, pieces, end); or
 *               - the office's XFS that mkfs never finished (targetXfsInProgress()); or
 *               - the office's XFS, looked at, its log clean, `bare`: nothing at the top but that formatting's own
 *                 marker without a repository and its empty folders.
 *   leftover    no partition - or only such an unfinished one -, no signature anywhere looked at, but not zeros: what
 *               `wipefs -a` leaves of a partition table, a precleared disk, or data nothing recognises (an encrypted
 *               volume without a header looks the same). Never «empty»; formatted only on the user's own word for exactly that, and the key
 *               binds what was read (`mark`: the content's hash).
 *   foreign     anything else - `found` names it: a filesystem (also an empty one), a partition with or without a
 *               signature, LUKS, BitLocker, a RAID or LVM member, a ZFS member, the filesystem of a partition whose
 *               table is gone (old_fs), a partition table of a kind nobody can count (table). Never formatted.
 *   unreadable  a tool did not answer, the kernel and the disk disagree, or an XFS with the office's label could not be
 *               looked at: nothing is said, nothing formatted.
 *
 * `mark`: everything the verdict rests on, for the disk's key (targetDiskKey()) - a change of any of it between the
 * look and the formatting refuses the formatting.
 */
function targetDiskVerdict(array $d, array $ctx = [], mixed $h = null): array
{
    $node = targetDevNode($d['name'], $ctx);
    $out = ['state' => 'unreadable', 'why' => null, 'found' => [], 'uso' => null, 'unfinished' => null, 'mark' => []];
    $disk = targetDiskProbe($node, $ctx);
    if ($disk === null) {
        return $out;
    }
    $parts = array_values(array_filter($d['parts'], fn ($p) => $p['part']));
    // the kernel's own list of partitions (sysfs) must be lsblk's: a table read anew in between is a changed disk
    $sys = ($ctx['sys_block'] ?? '/sys/class/block') . '/' . $d['name'];
    if (is_dir($sys)) {
        $kernel = array_values(array_filter(@scandir($sys) ?: [], fn ($e) => $e[0] !== '.' && is_file("$sys/$e/partition")));
        if (array_diff($kernel, array_column($parts, 'name')) || array_diff(array_column($parts, 'name'), $kernel)) {
            return $out;
        }
    }
    $found = [];
    $mark = [];
    $add = function (int $part, array $sig, int $size) use (&$found, &$mark): void {
        $kind = targetSigKind($sig['type']);
        $mark[] = [$part, $sig['type'], $sig['uuid'], $sig['label'], $sig['offset']];
        $row = ['kind' => $kind, 'type' => $kind === 'data' ? '' : $sig['type'], 'label' => $sig['label'], 'part' => $part, 'size' => $size];
        if ($kind !== 'table' && !in_array($row, $found, true)) {          // a second copy of the same mark (LUKS2, ZFS labels) is said once
            $found[] = $row;
        }
    };
    foreach ($disk['sigs'] as $s) {
        $add(0, $s, $d['size']);
    }
    $table = (bool) array_filter($disk['sigs'], fn ($s) => targetSigKind($s['type']) === 'table');
    $probes = [];
    foreach ($parts as $i => $p) {
        $probe = preg_match('/^[a-z][a-z0-9]{1,20}$/D', $p['name']) ? targetDiskProbe(targetDevNode($p['name'], $ctx), $ctx) : null;
        if ($probe === null) {
            return $out;
        }
        $probes[] = $probe;
        $mark[] = [$i + 1, 'part', $p['size'], $probe['entry'], $probe['start']];
        foreach ($probe['sigs'] as $s) {
            $add($i + 1, $s, $p['size']);
        }
        if (!$probe['sigs']) {
            $found[] = ['kind' => 'part_blank', 'type' => '', 'label' => '', 'part' => $i + 1, 'size' => $p['size']];
        }
    }
    sort($mark);
    $out['mark'] = $mark;
    if (!$parts) {
        if ($found) {
            return ['state' => 'foreign', 'found' => $found] + $out;         // a filesystem, a member's mark on the whole disk
        }
        if ($table) {
            foreach ($disk['sigs'] as $t) {
                // a table of a kind partx cannot count (aix: a magic only; atari: found in random data): never «empty»
                if (targetSigKind($t['type']) === 'table' && !in_array($t['type'], TARGET_PT_COUNTED, true)) {
                    return ['state' => 'foreign', 'found' => [['kind' => 'table', 'type' => $t['type'], 'label' => '', 'part' => 0, 'size' => $d['size']]]] + $out;
                }
            }
            $n = targetDiskTableParts($node, $ctx);
            if ($n === null) {
                return $out;
            }
            if ($n !== 0) {
                // the table on the disk names partitions the kernel does not show: not empty, whatever the kernel thinks
                return ['state' => 'foreign', 'found' => [['kind' => 'part_blank', 'type' => '', 'label' => '', 'part' => 1, 'size' => 0]]] + $out;
            }
        }
        // no partition is shown - but is one's content still there? (the table removed, zapped, deleted in a tool)
        $old = targetDiskOldStarts($node, $d['size'], $ctx);
        if ($old === null) {
            return $out;
        }
        if ($old) {
            foreach ($old as $o) {
                $out['mark'][] = ['old', $o['type'], $o['uuid'], $o['label'], $o['offset']];
            }
            return ['state' => 'foreign', 'found' => array_values(array_unique(array_map(
                fn ($o) => ['kind' => 'old_fs', 'type' => $o['type'] === 'ambivalent' ? '' : $o['type'], 'label' => $o['label'], 'part' => 0, 'size' => 0], $old), SORT_REGULAR))] + $out;
        }
        // with a table: its own sectors are not zeros (and its backup at the end) - everything behind the first MiB must be
        $z = $table ? targetDiskZero($node, $h, TARGET_ZERO_BYTES, false) : targetDiskZero($node, $h);
        if ($z === null || $z['size'] !== $d['size']) {
            return $out;
        }
        $out['mark'][] = ['zero', $z['zero'], $z['hash']];
        return $z['zero'] ? ['state' => 'empty', 'why' => $table ? 'table_empty' : 'blank'] + $out
            : ['state' => 'leftover', 'found' => [['kind' => 'data', 'type' => '', 'label' => '', 'part' => 0, 'size' => $d['size']]]] + $out;
    }
    // one partition, and on the whole disk nothing but its table: the office's own shape - is it the office's?
    $one = count($parts) === 1 && count($found) === 1 && $found[0]['part'] === 1 ? $probes[0] : null;
    if ($one !== null) {
        $x = count($one['sigs']) === 1 && $one['sigs'][0]['type'] === 'xfs' && preg_match('/^USO-[0-9a-f]{4}$/D', $one['sigs'][0]['label'])
            && preg_match('/^[0-9A-Fa-f-]{4,64}$/D', $one['sigs'][0]['uuid']) ? $one['sigs'][0] : null;
        $at = targetDevNode($parts[0]['name'], $ctx);
        // a formatting of this server's that did not end: the partition as the office names and places it, and its journal
        $left = null;
        foreach (array_filter((array) ($ctx['journals'] ?? []), 'is_array') as $j) {
            $label = 'USO-' . substr((string) ($j['id'] ?? ''), 0, 4);
            if (preg_match(TARGET_ID_RE, (string) ($j['id'] ?? '')) && ($j['wiped'] ?? null) === true && ($j['result'] ?? '') !== 'done' && ($j['in_targets'] ?? null) !== true
                && ($j['disk']['by_id'] ?? null) === targetDiskById($d['name'], $ctx) && ($j['disk']['size'] ?? null) === $d['size']
                && $one['entry'] === $label && $one['start'] === 2048 && (!$one['sigs'] || ($x !== null && $x['label'] === $label))) {
                $left = (string) $j['id'];
                break;
            }
        }
        $unfinished = ['state' => 'unfinished', 'found' => [], 'unfinished' => $left] + $out;
        if ($left !== null && !$one['sigs']) {
            // no filesystem in it - and what there is, is read: zeros, or it asks like any disk that isn't blank
            $z = targetDiskZero($at);
            if ($z === null || $z['size'] !== $parts[0]['size']) {
                return $out;
            }
            $out['mark'][] = ['zero', $z['zero'], $z['hash']];
            return $z['zero'] ? ['mark' => $out['mark']] + $unfinished
                : ['state' => 'leftover', 'found' => [['kind' => 'data', 'type' => '', 'label' => '', 'part' => 1, 'size' => $parts[0]['size']]]] + $out;
        }
        if ($left !== null && targetXfsInProgress($at)) {
            return $unfinished;
        }
        $look = $x === null ? null : (isset($ctx['markers']) ? targetLookContent((string) ($ctx['markers'][$x['uuid']] ?? '/nonexistent')) : targetLookFacts($at, $x['uuid'], $ctx));
        if ($look !== null && !$look['seen']) {
            return $out;                                     // the office's label, and nobody saw what is on it
        }
        $marker = $look['marker'] ?? null;
        if ($left !== null && $look !== null && $look['bare'] && ($marker === null || $marker['id'] === $left) && targetXfsLogClean($at, $ctx)) {
            return $unfinished;
        }
        if ($x !== null && $marker !== null && $x['label'] === 'USO-' . substr($marker['id'], 0, 4)) {
            $out['mark'][] = ['marker', $marker['id'], $marker['server_id'], $marker['mode']];
            return ['state' => 'uso', 'found' => [], 'uso' => ['id' => $marker['id'], 'mode' => $marker['mode'], 'whose' => targetMarkerWhose($marker, $marker['id'], $ctx),
                'server_name' => $marker['server_name'], 'created' => $marker['created'], 'repo' => $marker['repo'] !== null, 'label' => $x['label'], 'fs_uuid' => $x['uuid'],
                'last_write' => $look['last_write'] ?? null]] + $out;
        }
    }
    return ['state' => 'foreign', 'found' => array_slice($found, 0, 16)] + $out;
}

/**
 * A disk's key for the page: what it is (its by-id name, the USB port it is plugged into, size, model, serial) and
 * everything its verdict rests on - of a disk that is not zeros also the hash of what was read (many enclosures and
 * docks report the bridge's serial, not the drive's: two drives must never share a key).
 * The page sends it back with «format»; the formatting asks the disk again - on its own, locked handle - and goes on
 * only when the key is the same. Never a typed serial.
 */
function targetDiskKey(array $d, ?string $byId, array $verdict, string $port = ''): string
{
    return substr(hash('sha256', jsonEncode(['uso-disk', $byId, $port, $d['size'], $d['vendor'], $d['model'], $d['serial'], $verdict['state'], $verdict['why'], $verdict['mark']])), 0, 32);
}

/** Where a USB disk is plugged in: the kernel's path of its USB device (bus and port, e.g. …/usb2/2-1/2-1.4) - '' when sysfs does not say */
function targetDiskUsbPort(string $name, array $ctx = []): string
{
    $p = @realpath(($ctx['sys_block'] ?? '/sys/class/block') . "/$name");
    for ($i = 0; $i < 16 && is_string($p) && strlen($p) > 1; $i++, $p = dirname($p)) {
        if (is_file("$p/idVendor") && is_file("$p/idProduct")) {
            return $p;
        }
    }
    return '';
}

/**
 * The USB disks for «a new backup target»: each with why it is not offered, or with its verdict. A disk Unraid calls
 * spun down is not read without the user's word - `asleep`, no verdict. $wake: true = every one, a hint = that one
 * disk only (the others stay asleep). `hint`: a stable id for the page
 * (the hash of its by-id name - never shown, never identity). `serial_tail`: the serial's last four characters.
 *
 * @return list<array<string, mixed>>
 */
function targetDiskCandidates(bool|string $wake = false, array $ctx = []): array
{
    $facts = targetDiskFacts($ctx);
    $out = [];
    foreach (targetUsbDisks($ctx) as $d) {
        $byId = targetDiskById($d['name'], $ctx);
        $row = ['key' => null, 'hint' => $byId === null ? null : targetDiskHint($byId), 'dev' => $d['name'], 'vendor' => $d['vendor'], 'model' => $d['model'], 'size' => $d['size'],
                'serial' => $d['serial'], 'serial_tail' => substr($d['serial'], -4), 'offered' => false, 'why' => null, 'why_params' => [], 'asleep' => false, 'verdict' => null,
                'parts' => array_map(fn ($p) => ['fstype' => $p['fstype'], 'label' => $p['label'], 'size' => $p['size']], array_values(array_filter($d['parts'], fn ($p) => $p['part'])))];
        $no = targetDiskExcluded($d, $facts, $ctx);
        if ($no !== null) {
            $out[] = ['why' => $no['why'], 'why_params' => $no['params']] + $row;
            continue;
        }
        if ($wake !== true && $wake !== $row['hint'] && ($facts['devs'][$d['name']]['spundown'] ?? '0') === '1') {
            $out[] = ['asleep' => true] + $row;
            continue;
        }
        try {
            $v = runApart(fn () => targetDiskVerdict($d, $ctx), TARGET_MOUNT_WAIT);             // a disk that does not answer keeps nobody waiting
        } catch (ApartLost $e) {
            logLine("A USB disk ({$d['name']}) could not be looked at: " . $e->getMessage());
            $v = ['state' => 'unreadable', 'why' => null, 'found' => [], 'uso' => null, 'unfinished' => null, 'mark' => []];
        }
        // the office's disk that is a target here already, whatever udev remembered of its UUID
        foreach ($v['state'] === 'uso' ? $facts['targets'] : [] as $id => $t) {
            if (($t['kind'] ?? '') === 'usb' && strcasecmp((string) ($t['fs_uuid'] ?? ''), $v['uso']['fs_uuid']) === 0) {
                $out[] = ['why' => 'is_target', 'why_params' => ['name' => (string) $t['name'], 'id' => (string) $id]] + $row;
                continue 2;
            }
        }
        $out[] = ['key' => targetDiskKey($d, $byId, $v, targetDiskUsbPort($d['name'], $ctx)), 'offered' => true, 'verdict' => array_diff_key($v, ['mark' => 1]), 'by_id' => $byId, 'disk' => $d] + $row;
    }
    return $out;
}

/** A disk's hint for the page and the «seen» list: 12 hex of its by-id name's hash */
function targetDiskHint(string $byId): string
{
    return 'usb-' . substr(hash('sha256', "uso-disk:$byId"), 0, 12);
}

/**
 * The USB disks plugged in, from sysfs and the device links alone (no process, no disk read - fit for the tick):
 * whole disks whose device sits on a USB bus, with a medium, by hint. A stick (removable) and anything under 32 GB
 * is left out, the boot stick with them.
 *
 * @return array<string, array{dev: string, model: string, size: int}>  hint => …
 */
function targetUsbPlugged(array $ctx = []): array
{
    $sys = $ctx['sys_block'] ?? '/sys/class/block';
    $out = [];
    $dir = targetDevDisk($ctx) . '/by-id';
    foreach (@scandir($dir) ?: [] as $l) {
        if (!str_starts_with($l, 'usb-') || preg_match('/-part\d+$/D', $l) || !is_link("$dir/$l") || !is_string($node = @realpath("$dir/$l"))) {
            continue;
        }
        $name = basename($node);
        $where = @realpath("$sys/$name");
        if (!preg_match('/^[a-z][a-z0-9]{1,15}$/D', $name) || !is_string($where) || !str_contains($where, '/usb') || is_file("$sys/$name/partition")) {
            continue;
        }
        $size = 512 * (int) trim((string) @file_get_contents("$sys/$name/size", false, null, 0, 32));
        if ($size < TARGET_MIN_BYTES || trim((string) @file_get_contents("$sys/$name/removable", false, null, 0, 8)) === '1') {
            continue;
        }
        $text = fn (string $f) => trim((string) preg_replace('/[\x00-\x1f\x7f]/', '', (string) @file_get_contents("$sys/$name/device/$f", false, null, 0, 64)));
        $out[targetDiskHint($l)] = ['dev' => $name, 'model' => trim($text('vendor') . ' ' . $text('model')), 'size' => $size];
    }
    return $out;
}
