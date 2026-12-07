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
/** What is read at a disk's start and at its end for «nothing but zeros» */
const TARGET_ZERO_BYTES = 1 << 20;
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
 * @return array{devs: array<string, string>, usb: array<string, string>}  kernel or by-id name => VM; "vvvv:pppp" or "bus/dev" => VM
 */
function targetVmDisks(array $ctx = []): array
{
    $devs = $usb = [];
    foreach ([[targetHostFile($ctx, 'libvirt_etc', '/etc/libvirt/qemu'), false], [targetHostFile($ctx, 'libvirt_run', '/run/libvirt/qemu'), true]] as [$dir, $running]) {
        foreach (array_slice(@glob("$dir/*.xml") ?: [], 0, 200) as $file) {
            if (is_link($file) || (int) @filesize($file) > (2 << 20) || !is_string($xml = @file_get_contents($file))) {
                continue;
            }
            $vm = preg_match('#<name>([^<]{1,200})</name>#', $xml, $m) ? html_entity_decode($m[1], ENT_QUOTES | ENT_XML1) : basename($file, '.xml');
            preg_match_all('#<disk\b.*?</disk>#s', $xml, $disks);
            foreach ($disks[0] as $d) {
                if (preg_match('#<source\b[^>]*\bdev=([\'"])(/[^\'"]{1,400})\1#', $d, $m)) {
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
    return ['devs' => $devs, 'usb' => $usb];
}

/**
 * What the server does with its block devices right now - asked once for a whole list of disks: what is mounted
 * (/proc/mounts, /proc/swaps), the members of imported ZFS pools (`zpool status -P -L`; it not answering changes
 * nothing: a member carries its zfs_member signature and is refused by the verdict anyway), the VMs' disks, what
 * Unraid notes of the disks outside array and pools (devs.ini - a hint: it isn't rewritten at a plug-in), this
 * server's targets.
 */
function targetDiskFacts(array $ctx = []): array
{
    $mounted = [];
    foreach ([$ctx['mounts'] ?? '/proc/mounts', targetHostFile($ctx, 'swaps', '/proc/swaps')] as $file) {
        foreach (@file($file, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            $f = preg_split('/\s+/', $line) ?: [];
            if (str_starts_with((string) ($f[0] ?? ''), '/')) {
                $real = @realpath($f[0]);
                $mounted[basename(is_string($real) ? $real : $f[0])] = isset($f[1]) && str_starts_with($f[1], '/') ? str_replace('\040', ' ', $f[1]) : 'swap';
            }
        }
    }
    $pools = [];
    if (isset($ctx['zpool_status'])) {
        $z = (string) $ctx['zpool_status'];
    } elseif (targetTestRun()) {
        $z = '';
    } else {
        [$exit, $z] = run(['zpool', 'status', '-P', '-L'], 30);
        $z = $exit === 0 ? $z : '';
    }
    $pool = '';
    foreach (explode("\n", $z) as $line) {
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
    return ['mounted' => $mounted, 'pools' => $pools, 'vm' => targetVmDisks($ctx), 'devs' => $devs,
            'targets' => backupReadTargets($ctx['targets_file'] ?? null)];
}

/**
 * Why a USB disk is not offered as a new target - null: it may be looked at. Never offered (concept §5): a stick or
 * a card (removable media - also when Unraid's devs.ini says so: removable and on USB, the rule the heat sources
 * use for a stick, kept here in the core's own words), under 32 GB, a disk that is a
 * backup target of this server already, anything mounted (swap too), anything something sits on (holders: dm-crypt,
 * LVM, md), a member of an imported ZFS pool, a VM's disk - by a disk source or, of a running VM, by USB passthrough -,
 * a disk udev gave no by-id name. (The boot stick, a card reader's empty slot and what Unraid has assigned are not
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
        if ($d['held'] || count(@scandir("$sys/$n/holders") ?: []) > 2) {
            return $no('in_use');
        }
    }
    foreach ($names as $n) {
        if (isset($facts['pools'][$n])) {
            return $no('in_pool', ['pool' => $facts['pools'][$n]]);
        }
    }
    $byId = targetDiskById($d['name'], $ctx);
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
        if (is_array($s) && $clean($s['type'] ?? null) !== '') {
            $sigs[] = ['type' => $clean($s['type']), 'uuid' => $clean($s['uuid'] ?? null), 'label' => $clean($s['label'] ?? null), 'offset' => $clean($s['offset'] ?? null, 24)];
        }
    }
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
 * A disk's size and whether its first and its last MiB hold nothing but zeros, read through one handle (the
 * formatting's own, held and locked; a look opens one for the moment). null: not readable.
 *
 * @param resource|null $h
 * @return array{size: int, zero: bool}|null
 */
function targetDiskZero(string $node, mixed $h = null): ?array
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
        $zero = true;
        foreach (array_unique([0, max(0, $size - TARGET_ZERO_BYTES)]) as $at) {
            $want = min(TARGET_ZERO_BYTES, $size - $at);
            if (fseek($h, $at) !== 0) {
                return null;
            }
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
            $zero = $zero && trim($buf, "\0") === '';
        }
        return ['size' => $size, 'zero' => $zero];
    } finally {
        if ($own) {
            fclose($h);
        }
    }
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
 *   empty       why blank: no partition table, no signature, the first and the last MiB nothing but zeros
 *               why table_empty: a partition table without a partition, no other signature
 *   uso         the office's own: ONE partition, XFS, label USO-xxxx, the marker on it (read through a read-only
 *               mount without log replay) - `uso` says whose (targetMarkerWhose()), the server's name, since when,
 *               when it was last written to. Formatted only on the user's word for exactly that.
 *   unfinished  a formatting of this server's that did not end (its journal, $ctx['journals']: this disk by its by-id
 *               name and size, wiped) and the disk as it left it: one partition named and placed as the office
 *               makes it, with no signature, or with the office's XFS without a marker (or that formatting's own)
 *   leftover    no partition, no signature - but not zeros: what `wipefs -a` leaves of a partition table, a
 *               precleared disk, or data nothing recognises (an encrypted volume without a header looks the same).
 *               Formatted only on the user's own word for exactly that.
 *   foreign     anything else - `found` names it: a filesystem (also an empty one), a partition with or without a
 *               signature, LUKS, BitLocker, a RAID or LVM member, a ZFS member. Never formatted.
 *   unreadable  a tool did not answer, or the kernel and the disk disagree: nothing is said, nothing formatted.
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
            $n = targetDiskTableParts($node, $ctx);
            if ($n === null) {
                return $out;
            }
            // the table on the disk names partitions the kernel does not show: not empty, whatever the kernel thinks
            return $n === 0 ? ['state' => 'empty', 'why' => 'table_empty'] + $out
                : ['state' => 'foreign', 'found' => [['kind' => 'part_blank', 'type' => '', 'label' => '', 'part' => 1, 'size' => 0]]] + $out;
        }
        $z = targetDiskZero($node, $h);
        if ($z === null || $z['size'] !== $d['size']) {
            return $out;
        }
        $out['mark'][] = ['zero', $z['zero']];
        return $z['zero'] ? ['state' => 'empty', 'why' => 'blank'] + $out
            : ['state' => 'leftover', 'found' => [['kind' => 'data', 'type' => '', 'label' => '', 'part' => 0, 'size' => $d['size']]]] + $out;
    }
    // one partition, and on the whole disk nothing but its table: the office's own shape - is it the office's?
    $one = count($parts) === 1 && count($found) === 1 && $found[0]['part'] === 1 ? $probes[0] : null;
    if ($one !== null) {
        $x = count($one['sigs']) === 1 && $one['sigs'][0]['type'] === 'xfs' && preg_match('/^USO-[0-9a-f]{4}$/D', $one['sigs'][0]['label'])
            && preg_match('/^[0-9A-Fa-f-]{4,64}$/D', $one['sigs'][0]['uuid']) ? $one['sigs'][0] : null;
        $look = $x === null ? null : (isset($ctx['markers'])
            ? ['marker' => isset($ctx['markers'][$x['uuid']]) ? targetMarkerRead((string) $ctx['markers'][$x['uuid']]) : null, 'last_write' => null]
            : targetLookFacts(targetDevNode($parts[0]['name'], $ctx), $x['uuid'], $ctx));
        $marker = $look['marker'] ?? null;
        // a formatting of this server's that did not end: the partition as the office names and places it, and its journal
        foreach (array_filter((array) ($ctx['journals'] ?? []), 'is_array') as $j) {
            $label = 'USO-' . substr((string) ($j['id'] ?? ''), 0, 4);
            if (preg_match(TARGET_ID_RE, (string) ($j['id'] ?? '')) && ($j['wiped'] ?? null) === true && ($j['result'] ?? '') !== 'done' && ($j['disk']['by_id'] ?? null) === targetDiskById($d['name'], $ctx)
                && ($j['disk']['size'] ?? null) === $d['size'] && $one['entry'] === $label && $one['start'] === 2048
                && ((!$one['sigs']) || ($x !== null && $x['label'] === $label && ($marker === null || $marker['id'] === $j['id'])))) {
                return ['state' => 'unfinished', 'found' => [], 'unfinished' => (string) $j['id']] + $out;
            }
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
 * A disk's key for the page: what it is (its by-id name, size, model, serial) and everything its verdict rests on.
 * The page sends it back with «format»; the formatting asks the disk again - on its own, locked handle - and goes on
 * only when the key is the same. Never a typed serial.
 */
function targetDiskKey(array $d, ?string $byId, array $verdict): string
{
    return substr(hash('sha256', jsonEncode(['uso-disk', $byId, $d['size'], $d['vendor'], $d['model'], $d['serial'], $verdict['state'], $verdict['why'], $verdict['mark']])), 0, 32);
}

/**
 * The USB disks for «a new backup target»: each with why it is not offered, or with its verdict. A disk Unraid calls
 * spun down is not read without the user's word ($wake) - `asleep`, no verdict. `hint`: a stable id for the page
 * (the hash of its by-id name - never shown, never identity). `serial_tail`: the serial's last four characters.
 *
 * @return list<array<string, mixed>>
 */
function targetDiskCandidates(bool $wake = false, array $ctx = []): array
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
        if (!$wake && ($facts['devs'][$d['name']]['spundown'] ?? '0') === '1') {
            $out[] = ['asleep' => true] + $row;
            continue;
        }
        $v = targetDiskVerdict($d, $ctx);
        // the office's disk that is a target here already, whatever udev remembered of its UUID
        foreach ($v['state'] === 'uso' ? $facts['targets'] : [] as $id => $t) {
            if (($t['kind'] ?? '') === 'usb' && strcasecmp((string) ($t['fs_uuid'] ?? ''), $v['uso']['fs_uuid']) === 0) {
                $out[] = ['why' => 'is_target', 'why_params' => ['name' => (string) $t['name'], 'id' => (string) $id]] + $row;
                continue 2;
            }
        }
        $out[] = ['key' => targetDiskKey($d, $byId, $v), 'offered' => true, 'verdict' => array_diff_key($v, ['mark' => 1]), 'by_id' => $byId, 'disk' => $d] + $row;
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
