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
 *   the marker  <mount>/.uso-target.json {v: 1, id, mode, server_id, server_name, created, repo?} - no secret.
 *               server_id = sha256("uso-target:" + upper(GUID))[0:16] with the GUID the licence is registered to,
 *               else the flash's (reportGuid()) - computed each time, NEVER kept in a file: a restored data folder or
 *               flash must not make a new server look like the old one.
 *   the RAM guard  before a repository is created there and before anything is written: the marker with this id is
 *               seen from INSIDE the container (targetSeenInside()) - else Kopia would look at, and write into, the
 *               RAM folder underneath the mount.
 *
 * $ctx (the tests' own places): root, uuid_dir, mounts, var_ini, state, lsblk (its JSON), disks_ini.
 */

const TARGET_ROOT     = '/mnt/addons/' . BACKUP_OFFICE_SHARE . '/targets';
const TARGET_INSIDE   = '/uso-targets';
const TARGET_MARKER   = '.uso-target.json';
const TARGET_REPO_DIR = 'kopia';
const TARGET_ID_RE    = '/^[0-9a-f]{8}$/D';
/** A mount, an unmount may take so long (s) — then it is left (a disk pulled, a bridge that hangs) */
const TARGET_MOUNT_WAIT = 60;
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
 * The marker on a mounted target disk, in exactly the office's shape — null without one (or a link, or another shape)
 *
 * @return array{v: int, id: string, mode: string, server_id: string, server_name: string, created: string, repo: ?string}|null
 */
function targetMarkerRead(string $mount): ?array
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
    $text = fn ($v) => is_string($v) && strlen($v) <= 200 && !preg_match('/[\x00-\x1f\x7f]/', $v) ? $v : '';
    $repo = is_string($j['repo'] ?? null) && preg_match('/^[0-9a-f]{16,128}$/D', $j['repo']) ? $j['repo'] : null;
    return ['v' => 1, 'id' => $j['id'], 'mode' => $j['mode'], 'server_id' => $j['server_id'], 'server_name' => $text($j['server_name'] ?? null),
            'created' => $text($j['created'] ?? null), 'repo' => $repo];
}

/**
 * Writes this server's marker onto a mounted target disk (a new file + rename, root's, readable by all — no secret in
 * it). Only onto a real mount point: never into the RAM folder underneath. $repo: the Kopia repository's id, once known.
 */
function targetMarkerWrite(string $id, string $mount, ?string $repo = null, array $ctx = []): array
{
    $sid = targetServerId($ctx);
    if ($sid === null) {
        throw new Problem('target_no_server_id');
    }
    if (!preg_match(TARGET_ID_RE, $id) || targetMountSource($mount, $ctx) === null || is_link($mount)) {
        throw new Problem('target_not_mounted');
    }
    $old = targetMarkerRead($mount);
    $m = ['v' => 1, 'id' => $id, 'mode' => 'kopia', 'server_id' => $sid, 'server_name' => hostname(),
          'created' => $old !== null && $old['id'] === $id && $old['created'] !== '' ? $old['created'] : date('Y-m-d\TH:i')];
    if ($repo !== null && preg_match('/^[0-9a-f]{16,128}$/D', $repo)) {
        $m['repo'] = $repo;
    }
    writeAtomic("$mount/" . TARGET_MARKER, json_encode($m, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n", 0644, 0, 0);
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
 * (Problem): not plugged in (target_absent), mounted elsewhere (target_mounted_elsewhere: path), something else at its
 * mount point (target_mount_failed), files in the RAM folder underneath (target_ram_files: never mounted over, never
 * deleted from here). Already mounted from that partition: left as it is. Returns the mount point.
 */
function targetMount(string $id, string $fsUuid, bool $readOnly = false, array $ctx = []): string
{
    $mount = targetMountPoint($id, $ctx);
    $dev = targetPartition($fsUuid, $ctx) ?? throw new Problem('target_absent');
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
    [$exit, , $err] = run([targetBin('mount', $ctx), '-t', 'xfs', '-o', 'noatime,nodev,nosuid,noexec' . ($readOnly ? ',ro' : ''), $dev, $mount], TARGET_MOUNT_WAIT);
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
    $env = getenv('OFFICE_DEV_DISK');
    $root = $ctx['dev_disk'] ?? (is_string($env) && $env !== '' ? $env : '/dev/disk');
    $sys = $ctx['sys_block'] ?? '/sys/class/block';
    $devs = [];
    foreach (@scandir("$root/by-label") ?: [] as $label) {
        if (preg_match('/^USO-[0-9a-f]{4}$/D', $label) && is_string($dev = @realpath("$root/by-label/$label"))) {
            $devs[$dev] = true;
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
            $out[$uuid] = true;
        }
    }
    return $out;
}

/**
 * Unmounts a target's disk: synced and unmounted, each with its limit; busy or over the limit: detached lazily, never
 * waited for. true = unmounted for real («may be unplugged»), false = only detached, or still there. The caller's
 * Kopia calls have ended (they are synchronous) - a disk is never detached under a Kopia still writing there, it
 * would make its folders anew in the RAM folder underneath. After a detach the mount folder stays (the engine's
 * target_unmount: the same rule).
 */
function targetUnmount(string $id, array $ctx = []): bool
{
    $mount = targetMountPoint($id, $ctx);
    if (targetMountSource($mount, $ctx) === null) {
        @rmdir($mount);
        return true;
    }
    if (!targetMountIsReadOnly($mount, $ctx)) {
        run([targetBin('sync', $ctx), '-f', $mount], TARGET_MOUNT_WAIT);        // nothing to sync on a read-only mount (a reader's)
    }
    [$exit] = run([targetBin('umount', $ctx), $mount], TARGET_MOUNT_WAIT);
    if ($exit !== 0) {
        run([targetBin('umount', $ctx), '-l', $mount], 20);
        logLine("Target $id: its disk was busy - detached lazily ($mount)");
        return false;
    }
    @rmdir($mount);
    return true;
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

/**
 * The USB disks a target could live on, as the kernel names them now (lsblk — never devs.ini, which isn't rewritten at
 * a plug-in, never HOTPLUG): TRAN = usb, a whole disk, with a medium (size > 0: a card reader's empty slots are out),
 * not the boot stick (a partition mounted at /boot, or labelled UNRAID), nothing Unraid has assigned (disks.ini).
 * No disk is read for it. `fits`: big enough (TARGET_MIN_BYTES) and not removable media (a stick). `id` (by-id) and
 * `serial` are hints for the page only — never identity.
 *
 * @return list<array{dev: string, name: string, size: int, model: string, serial: string, removable: bool, fits: bool,
 *                    parts: list<array{dev: string, fstype: string, label: string, uuid: string, mount: ?string}>}>
 */
function targetUsbDisks(array $ctx = []): array
{
    if (isset($ctx['lsblk'])) {
        $raw = (string) $ctx['lsblk'];
    } else {
        [$exit, $raw] = run(['lsblk', '-J', '-b', '-o', 'NAME,PATH,TYPE,TRAN,SIZE,RM,MODEL,SERIAL,FSTYPE,LABEL,UUID,MOUNTPOINT'], 20);
        if ($exit !== 0) {
            return [];
        }
    }
    $assigned = [];
    foreach (@parse_ini_file($ctx['disks_ini'] ?? '/var/local/emhttp/disks.ini', true, INI_SCANNER_RAW) ?: [] as $d) {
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
        $boot = false;
        foreach (array_merge([$b], (array) ($b['children'] ?? [])) as $i => $p) {
            if (!is_array($p)) {
                continue;
            }
            $mount = is_string($p['mountpoint'] ?? null) && $p['mountpoint'] !== '' ? $p['mountpoint'] : null;
            $boot = $boot || $mount === '/boot' || $str($p['label'] ?? null) === 'UNRAID';
            if ($i > 0 || $str($p['fstype'] ?? null) !== '') {
                $parts[] = ['dev' => $str($p['path'] ?? null) ?: '/dev/' . $str($p['name'] ?? null), 'fstype' => $str($p['fstype'] ?? null),
                            'label' => $str($p['label'] ?? null), 'uuid' => $str($p['uuid'] ?? null), 'mount' => $mount];
            }
        }
        if ($size <= 0 || $boot || isset($assigned[$b['name']])) {
            continue;
        }
        $removable = in_array($b['rm'] ?? false, [true, 1, '1'], true);
        $out[] = ['dev' => $str($b['path'] ?? null) ?: '/dev/' . $b['name'], 'name' => $b['name'], 'size' => $size, 'model' => $str($b['model'] ?? null),
                  'serial' => $str($b['serial'] ?? null), 'removable' => $removable, 'fits' => $size >= TARGET_MIN_BYTES && !$removable, 'parts' => $parts];
    }
    return $out;
}
