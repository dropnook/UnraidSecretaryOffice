<?php
declare(strict_types=1);

/*
 * Mr. Restori reads a USB disk of plain files (release 2.0.0, USB piece F4; the writer: backup/lib/files.sh) — functions
 * only, loaded by restore.php.
 *
 *   A disk is a stranger's. It may be lent, found, edited by hand or made to attack the server: every name, link, device
 *   file, JSON and size on it counts for nothing until it was checked here. So:
 *     - it is only ever mounted by the office, read-only, with TARGET_MOUNT_OPTS (nosymfollow: no link on it leads
 *       anywhere), and believed only while the mounts file says exactly that of exactly its partition (rsfOpenChecks());
 *     - the marker is the office's shape and names the id, the folder and the server that are recorded here;
 *     - names come from listing folders, never from a JSON; only real folders on the disk's own device; a state is a
 *       dated folder AND its record (a plain file of at most 1 MiB, in exactly the engine's shape, of the recorded server);
 *     - what goes onto the server from it goes as another server's word (rsForeignPath(): no device nodes, no set-uid
 *       bits, no file capabilities, a VM's XML and compose files as from a partner), and every copy looks for links on its
 *       way once more;
 *     - it may stop answering. A page's request reads it apart, with a limit (rsfRead()); a copy that could not read
 *       everything asks the disk itself first, past the cache (rsfAnswers()): gone is «failed», not «a few files».
 *
 *   No Kopia, no container, no password. The same lock as every reader of a target (rstOpen(): the engine's busy lock
 *   shared), the same «kept open between clicks» and the same letting go: at the job's end, by the agent's tick, at
 *   the array stop (plugin/scripts/agent.sh targets_release: nobody holds it then), at a let-go and the remove (the
 *   agent ends, its hold with it).
 *
 *   Never woken by a look: a disk Unraid calls spun down (devs.ini) is said to sleep; only a restore the user started
 *   (the job's own step) or a request with `wake` reads it. Not plugged in: said («plug in the USB disk»).
 *
 *   States as moments. What is on a disk is known with nothing mounted: this server's own target by the engine's
 *   state/target-<id>/states.json, a disk connected for restore by his own list (data/restore/files-ro-<id>.json, written
 *   when it was connected or read anew). Those lists only SHOW. What counts is the folder and its record on the disk,
 *   read again when a state is picked (rsfStateOpen()), and once more by the job before its first copy (rsfDoOpen()).
 *
 *   This server's files targets stand in targets.ini; a disk connected for restore only in his own
 *   data/restore/files-targets.json (never targets.ini: no backup run sees it, nothing is written to the disk).
 */

const RSF_STATE_RE   = '/^[0-9]{4}-[0-9]{2}-[0-9]{2}_[0-9]{4}$/D';
const RSF_KINDS      = ['Shares' => 'share', 'Apps' => 'app', 'VMs' => 'vm', 'Flash' => 'flash'];
const RSF_RECORD_MAX = 1048576;      // bytes a state's record may have (the engine's own limit)
const RSF_LIST_MAX   = 8 << 20;      // bytes of a list of states read from the server
const RSF_UNITS_MAX  = 2000;         // units listed of one disk
const RSF_STATES_MAX = 400;          // states listed of one unit
const RSF_LOOK_ALL   = 60000;        // entries listed on a disk for one look, at most
const RSF_WALK_MAX   = 200000;       // entries walked to measure a folder of a state
const RSF_WALK_SECONDS = 8.0;
const RSF_FIT_TEMPLATES = '/^my-[A-Za-z0-9_.-]+\.xml$/D';                   // an app's templates in its package
const RSF_FIT_COMPOSE   = '/^[A-Za-z0-9_.-]+(\.ya?ml)$|^\.env$/D';         // a stack's compose files in its package
const RSF_COMPOSE_TAKEN = '/^(?![A-Za-z0-9_.-]*\.original$)[A-Za-z0-9_.-]+$/D';   // every file of compose/ a stack's project gets read (rspFitComposeDir)

// ===================================================================== which disks

/** His note of the disks of plain files connected for restore: {v: 1, connections: {<id>: {…}}} — root only, his alone */
function rsfFile(): string
{
    return rsData() . '/files-targets.json';
}

/** @return array<string, array{id: string, fs_uuid: string, folder: string, server_id: string, server_name: string, label: string, created: string, connected: int}> */
function rsfConnections(): array
{
    $file = rsfFile();
    $j = is_link($file) ? null : readJson($file);
    $out = [];
    if ($j === null || ($j['v'] ?? null) !== 1) {
        return $out;
    }
    $text = fn ($v) => is_string($v) && strlen($v) <= 200 && !preg_match('/[\x00-\x1f\x7f]/', $v) ? $v : '';
    foreach ((array) ($j['connections'] ?? []) as $id => $c) {
        $id = (string) $id;
        if (is_array($c) && preg_match(TARGET_ID_RE, $id) && ($c['id'] ?? null) === $id
            && is_string($c['fs_uuid'] ?? null) && preg_match('/^[0-9A-Fa-f-]{4,64}$/D', $c['fs_uuid'])
            && is_string($c['folder'] ?? null) && preg_match(TARGET_FOLDER_RE, $c['folder'])
            && is_string($c['server_id'] ?? null) && preg_match('/^[0-9a-f]{16}$/D', $c['server_id'])) {
            $out[$id] = ['id' => $id, 'fs_uuid' => $c['fs_uuid'], 'folder' => $c['folder'], 'server_id' => $c['server_id'], 'server_name' => $text($c['server_name'] ?? null),
                         'label' => $text($c['label'] ?? null), 'created' => $text($c['created'] ?? null), 'connected' => (int) ($c['connected'] ?? 0)];
        }
    }
    return $out;
}

/** His note changed as one step, under the lock of his targets' note (rstChange()'s) */
function rsfChange(callable $fn): void
{
    $dir = rsData();
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }
    $h = is_link("$dir/targets.lock") ? false : @fopen("$dir/targets.lock", 'ce');
    if ($h !== false) {
        flock($h, LOCK_EX);
    }
    try {
        $c = rsfConnections();
        $fn($c);
        writeAtomic(rsfFile(), jsonEncode(['v' => 1, 'connections' => $c ?: new stdClass()]), 0600, 0, 0);
    } finally {
        if ($h !== false) {
            flock($h, LOCK_UN);
            fclose($h);
        }
    }
}

/** This server's own targets of plain files (targets.ini, whole ones only): id => its keys */
function rsfOwn(): array
{
    return array_filter(backupReadTargets($GLOBALS['rs']['targets_file'] ?? null),
        fn ($t) => $t['ok'] && ($t['kind'] ?? '') === 'usb' && ($t['mode'] ?? '') === 'files');
}

/** Where the targets are mounted (the tests' own place) */
function rsfMountRoot(): string
{
    return rtrim((string) ($GLOBALS['rs']['target_ctx']['root'] ?? TARGET_ROOT), '/');
}

/**
 * A path on a target's disk as the office mounts it: [id, the path below the mount] — null for any other path. No look at
 * anything: the shape alone.
 *
 * @return array{0: string, 1: string}|null
 */
function rsfUnder(string $path): ?array
{
    $root = rsfMountRoot() . '/';
    if (!str_starts_with($path, $root) || !preg_match('#^([0-9a-f]{8})(?:/(.*))?$#sD', substr($path, strlen($root)), $m)) {
        return null;
    }
    return [$m[1], $m[2] ?? ''];
}

/**
 * Whom a `target` of plain files names: this server's (its id) or a disk connected for restore (ro-<id>) — what is
 * recorded of it here, which the disk must repeat word for word before anything on it is read. No disk is touched.
 *
 * @return array{target: string, tid: string, ro: bool, mode: string, name: string, kind: string, usb: string, folder: string, server_id: ?string, wake: bool}
 */
function rsfCtx(string $key, bool $wake = false): array
{
    if (!preg_match('/^(ro-)?([0-9a-f]{8})$/D', $key, $m)) {
        throw new Problem('target_unknown');
    }
    $id = $m[2];
    if ($m[1] !== '') {
        $c = rsfConnections()[$id] ?? throw new Problem('target_unknown');
        $t = ['name' => $c['label'] !== '' ? $c['label'] : "USO-" . substr($id, 0, 4), 'fs_uuid' => $c['fs_uuid'], 'folder' => $c['folder'], 'server_id' => $c['server_id']];
    } else {
        $o = rsfOwn()[$id] ?? throw new Problem('target_unknown');
        // this server's id is computed each time, never kept: a data folder restored onto other hardware makes no disk «ours»
        $t = ['name' => (string) $o['name'], 'fs_uuid' => (string) $o['fs_uuid'], 'folder' => (string) $o['folder'], 'server_id' => targetServerId($GLOBALS['rs']['target_ctx'] ?? [])];
    }
    return ['target' => $key, 'tid' => $id, 'ro' => $m[1] !== '', 'mode' => 'files', 'name' => $t['name'], 'kind' => 'usb', 'usb' => $t['fs_uuid'],
            'folder' => $t['folder'], 'server_id' => $t['server_id'], 'wake' => $wake];
}

/** Every target of plain files he knows: key => its context (rsfCtx()) */
function rsfKeys(): array
{
    $out = [];
    foreach (array_keys(rsfOwn()) as $id) {
        $out[(string) $id] = rsfCtx((string) $id);
    }
    foreach (array_keys(rsfConnections()) as $id) {
        if (!isset($out[(string) $id])) {              // one id is one mount point and one lock: never two disks under it
            $out["ro-$id"] = rsfCtx("ro-$id");
        }
    }
    return $out;
}

/**
 * Does Unraid call the disk of this filesystem spun down? devs.ini alone (a state file) — no look at the disk. Unknown
 * (not plugged in, no line for it): not asleep.
 */
function rsfAsleep(string $fsUuid, array $ctx = []): bool
{
    $dev = targetPartition($fsUuid, $ctx);
    if ($dev === null) {
        return false;
    }
    $at = @realpath(($ctx['sys_block'] ?? '/sys/class/block') . '/' . basename($dev));
    $disk = is_string($at) && basename(dirname($at)) !== 'block' ? basename(dirname($at)) : (string) preg_replace('/p?[0-9]+$/D', '', basename($dev));
    foreach (readCfg(targetHostFile($ctx, 'devs_ini', '/var/local/emhttp/devs.ini'), true) as $d) {
        if (($d['device'] ?? null) === $disk) {
            return ($d['spundown'] ?? '0') === '1';
        }
    }
    return false;
}

// ===================================================================== opening one

/**
 * rstOpen()'s part for a disk of plain files, with the target's lock held shared: the checks before anything on it is
 * read (concept §5). Asleep and not woken, not plugged in, mounted by somebody else or without the office's options,
 * another marker than the recorded one, a server's folder that is no real folder of this disk: each its own Problem,
 * nothing read.
 */
function rsfOpenChecks(array $k, mixed $lock, array $ctx): void
{
    $id = (string) $k['tid'];
    $name = ['name' => (string) $k['name']];
    $uuid = (string) $k['usb'];
    $dev = targetPartition($uuid, $ctx) ?? throw new Problem('restore_files_absent', $name);
    $mount = targetMountPoint($id, $ctx);
    // a disk that sleeps is never woken by a look - mounted already (kept open, a job reading it): it is awake
    if (empty($k['wake']) && targetMountSource($mount, $ctx) !== $dev && rsfAsleep($uuid, $ctx)) {
        throw new Problem('restore_files_asleep', $name);
    }
    // a disk that does not answer is said so (round 6, review 5 K1), never «in use»
    $mount = targetMountForRead($id, $uuid, $lock, $ctx, $why) ?? throw new Problem($why === 'hangs' ? 'restore_files_silent' : 'restore_target_busy', $name);
    if (targetMountSource($mount, $ctx) !== $dev || !targetMountSafe($mount, true, $ctx)) {
        logLine("Mr. Restori: target $id - what is mounted at $mount is not its disk read-only with the office's options - not read");
        throw new Problem('restore_files_unsafe', $name);
    }
    // round 4 (review Z1): a disk that does not answer in time says nothing of its marker - the note for both desks stays as it was
    $marker = targetApart($mount, fn () => targetMarkerHere($mount), false);
    if ($marker === false) {
        logLine("Mr. Restori: target $id - its disk did not answer in time - not read");
        throw new Problem('restore_files_silent', $name);
    }
    $same = $marker !== null && $marker['id'] === $id && $marker['mode'] === 'files' && $marker['folder'] === $k['folder'] && is_string($k['server_id']);
    // review M1: this server's own target (targets.ini), its marker naming another server - this server got a new USB stick (its id
    // is the flash's GUID), or another server took the disk over: which, only the user knows. Read as that server's disk, read-only
    // (the states of the servers its marker names), never written, never taken over by itself (rsfAdopt(): the user's word)
    $other = $same && !$k['ro'] && $marker['server_id'] !== $k['server_id'];
    if (!$k['ro']) {
        // what this reading said of this server's own target, noted for both desks until the marker is read again (review F4)
        targetMarkerWordWrite($id, $marker === null ? 'no_marker' : (!$same ? 'wrong_disk' : ($other ? 'other_server' : 'mine')), $other ? $marker['server_name'] : '', $ctx);
    }
    if (!$same || ($marker['server_id'] !== $k['server_id'] && !$other)) {
        logLine("Mr. Restori: target $id - the marker on its disk is not the recorded one (id, mode, folder or server) - not read");
        throw new Problem('restore_files_marker', $name);
    }
    if ($other) {
        logLine("Mr. Restori: target $id - its marker names another server ('" . ($marker['server_name'] !== '' ? $marker['server_name'] : '?')
            . "') - read as that server's disk, read-only; nothing is written to it until it is taken over");
    }
    // the servers its server replaced: their states are its own (rsfServers()) - for another server's marker that server's too
    $GLOBALS['rs']['files_heirs'][$id] = $other ? array_merge([$marker['server_id']], $marker['heir_of']) : $marker['heir_of'];
    $GLOBALS['rs']['files_other'][$id] = $other ? $marker['server_name'] : null;
    $ok = targetApart($mount, function () use ($mount, $k): bool {
        $root = "$mount/{$k['folder']}";
        clearstatcache();
        $top = @lstat($mount);
        $st = @lstat($root);
        // never made yet (a disk formatted and not written): nothing on it, no fault
        return $st === false ? !file_exists($root) : $top !== false && ($st['mode'] & 0170000) === 0040000 && $st['dev'] === $top['dev'];
    }, false);
    if (!$ok) {
        logLine("Mr. Restori: target $id - the server's folder on its disk is no folder of that disk (a link, a mount, or no answer) - not read");
        throw new Problem('restore_files_marker', $name);
    }
}

/**
 * The servers whose records count on an open disk: the recorded one, and those it replaced by the marker's word (`heir_of`,
 * written by a take-over as «replacement» - the engine's FL_IDS). All of them within the one folder the marker names.
 *
 * @return list<string>
 */
function rsfServers(array $k): array
{
    return array_values(array_unique(array_merge([(string) $k['server_id']], (array) ($GLOBALS['rs']['files_heirs'][(string) $k['tid']] ?? []))));
}

/**
 * A disk of plain files held open for this request (a job: until its end): ready to be read — [mount, the server's folder
 * there]. Counted like every reader of a target; rsfReleaseAll() lets all of them go (in the agent they stay open for
 * RST_KEEP seconds more, for the next click).
 *
 * @return array{0: string, 1: string}
 */
function rsfHold(string $key, bool $wake = false): array
{
    $k = rsfCtx($key, $wake);
    if (!isset($GLOBALS['rs']['files_held'][$key])) {
        rstOpen($k);
        $GLOBALS['rs']['files_held'][$key] = $k;
    }
    $mount = targetMountPoint((string) $k['tid'], $GLOBALS['rs']['target_ctx'] ?? []);
    return [$mount, "$mount/{$k['folder']}"];
}

/** Is it open right now, for this request or kept from the last one (then a look costs no mount)? */
function rsfIsOpen(string $key): bool
{
    $held = $GLOBALS['rs']['target_open'][substr($key, -8)] ?? null;
    return is_array($held) && $held['key'] === $key;
}

/** Every disk of plain files this request (or job) holds: let go */
function rsfReleaseAll(): void
{
    foreach ((array) ($GLOBALS['rs']['files_held'] ?? []) as $key => $k) {
        unset($GLOBALS['rs']['files_held'][$key]);
        try {
            rstClose($k);
        } catch (Throwable $e) {
            logLine("Mr. Restori: target {$k['tid']} - letting its disk go: " . $e->getMessage());
        }
    }
    unset($GLOBALS['rs']['files_seen'], $GLOBALS['rs']['files_upper'], $GLOBALS['rs']['files_req']);
}

/**
 * Does the disk these sources lie on still answer? One read the server's cache can't give (O_DIRECT): the disk's marker -
 * known good, or it would never have been opened. A bridge that hangs or went offline leaves the mount standing and every
 * folder in the cache: what is left of a copy then looks like one bad file after the other. No answer within the limit:
 * the disk is gone. Sources on no target's disk: true.
 *
 * @param list<string> $sources
 */
function rsfAnswers(array $sources): bool
{
    $ids = array_unique(array_filter(array_map(fn ($x) => rsfUnder((string) $x)[0] ?? null, $sources)));
    foreach ($ids as $id) {
        $mount = targetMountPoint($id, $GLOBALS['rs']['target_ctx'] ?? []);
        $read = ['dd', "if=$mount/" . TARGET_MARKER, 'of=/dev/null', 'bs=4096', 'count=1', 'iflag=direct'];
        if (!targetApart($mount, fn (): bool => run($read, (int) ($GLOBALS['targetApartWait'] ?? TARGET_MOUNT_WAIT))[0] === 0, false)) {
            logLine("Mr. Restori: target $id - its disk does not answer any more");
            return false;
        }
    }
    return true;
}

/**
 * A read on a disk of plain files for a page's request, done apart with a limit (targetApart()): one that hangs - no error,
 * no answer - never holds the agent. No answer: its Problem. What $f measured on the disk (rsfSizeOf()) comes along. A path
 * on no such disk: read right here, as ever.
 */
function rsfRead(string $path, callable $f): mixed
{
    $at = rsfUnder($path);
    if ($at === null) {
        return $f();
    }
    $r = targetApart(targetMountPoint($at[0], $GLOBALS['rs']['target_ctx'] ?? []),
        fn (): array => ['r' => $f(), 'req' => $GLOBALS['rs']['files_req'] ?? null, 'upper' => $GLOBALS['rs']['files_upper'] ?? null], null);
    if ($r === null) {
        $k = array_values(array_filter(rsfKeys(), fn ($k) => $k['tid'] === $at[0]))[0] ?? null;
        throw new Problem('restore_files_silent', ['name' => (string) ($k['name'] ?? $at[0])]);
    }
    $GLOBALS['rs']['files_req'] = $r['req'];
    $GLOBALS['rs']['files_upper'] = $r['upper'];
    return $r['r'];
}

// ===================================================================== what a record is worth

/** A name as the engine's judge takes it: text without control characters, not empty, under 5000 bytes */
function rsfCleanName(mixed $v): bool
{
    return is_string($v) && $v !== '' && strlen($v) < 5000 && !preg_match('/[\x00-\x1f\x7f]/', $v) && mb_check_encoding($v, 'UTF-8');
}

/** A relative path of clean parts: no leading slash, no empty part, no . or .. */
function rsfRel(mixed $v): bool
{
    return rsfCleanName($v) && $v[0] !== '/' && !array_filter(explode('/', $v), fn ($p) => $p === '' || $p === '.' || $p === '..');
}

function rsfWhole(mixed $v): bool
{
    return (is_int($v) || (is_float($v) && $v === floor($v))) && $v >= 0 && $v < 1e15;
}

/** A state's name: a date and time of the engine's shape that exists */
function rsfStateName(mixed $v): bool
{
    return is_string($v) && preg_match(RSF_STATE_RE, $v) && checkdate((int) substr($v, 5, 2), (int) substr($v, 8, 2), (int) substr($v, 0, 4))
        && (int) substr($v, 11, 2) < 24 && (int) substr($v, 13, 2) < 60;
}

/** One name of a folder on the disk as he takes it for a unit: clean, one part, a name a share or package may have */
function rsfUnitName(string $n): bool
{
    return rsfCleanName($n) && strlen($n) <= 255 && $n !== '.' && $n !== '..' && !str_contains($n, '/');
}

/**
 * A state's record (the text of <unit>/.uso/<state>.json) in exactly the engine's shape for this unit folder and this
 * state — the engine's own judge (backup/lib/files.sh UB_FILES_JUDGE `good`), and of one of $servers. Anything else: null.
 * Every string in it is checked here; nothing of it is used before.
 *
 * @param list<string> $servers  the server ids whose states these are
 */
function rsfRecord(string $json, string $dir, string $state, array $servers): ?array
{
    if (strlen($json) > RSF_RECORD_MAX) {
        return null;
    }
    $j = json_decode($json, true, 12);
    $kind = RSF_KINDS[explode('/', $dir)[0]] ?? null;
    $lists = fn (string $k): bool => is_array($j[$k] ?? null) && array_is_list($j[$k]) && count($j[$k]) <= 100000 && !array_filter($j[$k], fn ($x) => !rsfRel($x));
    if (!is_array($j) || $kind === null || ($j['v'] ?? null) !== 1 || ($j['complete'] ?? null) !== true || ($j['state'] ?? null) !== $state || !rsfStateName($state)
        || !rsfWhole($j['seq'] ?? null) || $j['seq'] < 1 || $j['seq'] >= 1e12 || !rsfCleanName($j['run'] ?? null)
        || !is_array($j['unit'] ?? null) || ($j['unit']['kind'] ?? null) !== $kind || !rsfCleanName($j['unit']['name'] ?? null)
        || !is_string($j['server_id'] ?? null) || !preg_match('/^[0-9a-f]{16}$/D', $j['server_id']) || !in_array($j['server_id'], $servers, true)
        || array_filter(['started', 'copy_from', 'finished', 'files', 'bytes'], fn ($f) => !rsfWhole($j[$f] ?? null))
        || !$lists('parts') || !$lists('empty') || !$lists('live')
        || !is_array($j['bases'] ?? null) || array_filter($j['bases'], fn ($x) => !rsfCleanName($x))
        || !is_array($j['missed'] ?? null) || !array_is_list($j['missed']) || count($j['missed']) > 10000
        || array_filter($j['missed'], fn ($x) => !is_array($x) || !rsfRel($x['path'] ?? null) || !(($x['from'] ?? null) === null || rsfStateName($x['from'])))
        || !(($j['suspect'] ?? null) === null || is_array($j['suspect'])) || !(($j['confirmed'] ?? null) === null || rsfWhole($j['confirmed']))) {
        return null;
    }
    // a share's unit is its folder's name; an app's or VM's folder is its package's (the name may be another)
    if ($kind === 'share' && $j['unit']['name'] !== substr($dir, strlen('Shares/'))) {
        return null;
    }
    return ['state' => $state, 'seq' => (int) $j['seq'], 'run' => (string) $j['run'], 'kind' => $kind, 'name' => (string) $j['unit']['name'], 'place' => ($j['unit']['place'] ?? null) === true,
            'server_id' => $j['server_id'], 'finished' => (int) $j['finished'], 'source_time' => rsfWhole($j['source_time'] ?? null) ? (int) $j['source_time'] : 0,
            'files' => (int) $j['files'], 'bytes' => (int) $j['bytes'], 'parts' => array_values($j['parts']), 'live' => array_values($j['live']),
            'missed' => array_values(array_map(fn ($x) => ['path' => (string) $x['path'], 'from' => $x['from'] ?? null, 'dir' => ($x['dir'] ?? null) === true], $j['missed'])),
            'suspect' => ($j['suspect'] ?? null) !== null, 'confirmed' => (int) ($j['confirmed'] ?? 0)];
}

/** A real folder (no link) on the device $dev, by lstat alone */
function rsfRealDir(string $path, int $dev): bool
{
    clearstatcache(true, $path);
    $st = @lstat($path);
    return $st !== false && ($st['mode'] & 0170000) === 0040000 && $st['dev'] === $dev;
}

/** A plain file's text when it is one (no link, at most RSF_RECORD_MAX bytes, on the device $dev) — else null */
function rsfPlainText(string $file, int $dev): ?string
{
    clearstatcache(true, $file);
    $st = @lstat($file);
    if ($st === false || ($st['mode'] & 0170000) !== 0100000 || $st['dev'] !== $dev || $st['size'] > RSF_RECORD_MAX) {
        return null;
    }
    $text = @file_get_contents($file, false, null, 0, RSF_RECORD_MAX + 1);
    return is_string($text) && strlen($text) <= RSF_RECORD_MAX ? $text : null;
}

/**
 * One state looked at on the disk right now: the unit's folder, the dated folder and its record, each a real thing of this
 * disk and the record valid for exactly them. The disk is held open (rsfHold()) for the rest of the request.
 *
 * @return array{path: string, record: array}  the state's folder under the mount, its record (rsfRecord())
 */
function rsfStateOpen(string $key, string $dir, string $state, bool $wake = false): array
{
    $say = ['unit' => $dir, 'state' => $state];
    $parts = explode('/', $dir);
    if (!isset(RSF_KINDS[$parts[0]]) || count($parts) !== ($parts[0] === 'Flash' ? 1 : 2) || (isset($parts[1]) && !rsfUnitName($parts[1])) || !rsfStateName($state)) {
        throw new Problem('restore_files_state', $say);
    }
    [$mount, $root] = rsfHold($key, $wake);
    $k = $GLOBALS['rs']['files_held'][$key];
    $rec = targetApart($mount, function () use ($mount, $root, $dir, $state, $parts, $k): ?array {
        $top = @lstat($mount);
        if ($top === false) {
            return null;
        }
        $dev = (int) $top['dev'];
        foreach ([$root, "$root/$parts[0]", "$root/$dir", "$root/$dir/$state", "$root/$dir/.uso"] as $d) {
            if (!rsfRealDir($d, $dev)) {
                return null;
            }
        }
        $text = rsfPlainText("$root/$dir/.uso/$state.json", $dev);
        return $text === null ? null : rsfRecord($text, $dir, $state, rsfServers($k));
    }, null);
    if ($rec === null) {
        throw new Problem('restore_files_state', $say);
    }
    $GLOBALS['rs']['files_seen']["$key|$dir|$state"] = $rec;
    return ['path' => "$root/$dir/$state", 'record' => $rec];
}

// ===================================================================== what is on a disk: looked at, and listed without a look

/**
 * Everything on a mounted disk of plain files, listed: units and their states (the engine's _fl_scan and judge, for
 * reading only). Folders are listed, records read, nothing else opened, no link followed, never more than RSF_LOOK_ALL
 * entries. `odd`: what nobody here made (a link, a unit on another device, a name he can't take). A dated folder without
 * a valid record of $servers is `unclear`: never offered. `.uso/neu`: a copy that did not end (`unfinished`). Each unit says
 * that it goes on (runApartBeat()): a slow disk with many states is read to its end, only one that falls silent is given up.
 */
function rsfScan(string $mount, string $folder, array $servers): array
{
    $root = "$mount/$folder";
    $out = ['units' => [], 'odd' => 0, 'cut' => false];
    $top = @lstat($mount);
    if ($top === false || !rsfRealDir($root, (int) $top['dev'])) {
        return $out;
    }
    $dev = (int) $top['dev'];
    $budget = RSF_LOOK_ALL;
    $list = function (string $dir) use (&$budget, &$out): array {
        $h = @opendir($dir);
        $names = [];
        while ($h !== false && ($e = readdir($h)) !== false) {
            if ($e === '.' || $e === '..') {
                continue;
            }
            if ($budget-- <= 0) {
                $out['cut'] = true;
                break;
            }
            $names[] = $e;
        }
        $h !== false && closedir($h);
        sort($names, SORT_STRING);
        return $names;
    };
    foreach (RSF_KINDS as $k => $kind) {
        clearstatcache(true, "$root/$k");
        if (@lstat("$root/$k") === false) {
            continue;
        }
        if (!rsfRealDir("$root/$k", $dev)) {
            $out['odd']++;
            continue;
        }
        foreach ($k === 'Flash' ? ['Flash'] : array_map(fn ($n) => "$k/$n", $list("$root/$k")) as $dir) {
            $u = "$root/$dir";
            if (($k !== 'Flash' && !rsfUnitName(substr($dir, strlen($k) + 1))) || !rsfRealDir($u, $dev)) {
                $out['odd']++;
                continue;
            }
            if (count($out['units']) >= RSF_UNITS_MAX) {
                $out['cut'] = true;
                break 2;
            }
            runApartBeat((int) ($GLOBALS['targetApartWait'] ?? TARGET_MOUNT_WAIT));
            $dated = [];
            foreach ($list($u) as $n) {
                if (rsfStateName($n)) {
                    rsfRealDir("$u/$n", $dev) ? $dated[] = $n : $out['odd']++;
                }
            }
            $uso = "$u/.uso";
            $isUso = rsfRealDir($uso, $dev);
            if (!$isUso && @lstat($uso) !== false) {
                $out['odd']++;
            }
            $states = $unclear = [];
            rsort($dated, SORT_STRING);
            foreach ($dated as $n) {
                $text = $isUso ? rsfPlainText("$uso/$n.json", $dev) : null;
                $rec = $text === null ? null : rsfRecord($text, $dir, $n, $servers);
                if ($rec === null || count($states) >= RSF_STATES_MAX) {
                    $unclear[] = $n;
                    continue;
                }
                $states[] = $rec;
            }
            usort($states, fn ($a, $b) => [$b['seq'], $b['state']] <=> [$a['seq'], $a['state']]);          // by the running number, never the name
            $conf = max([0, ...array_column($states, 'confirmed')]);
            $out['units'][] = ['dir' => $dir, 'kind' => $kind, 'name' => $states[0]['name'] ?? ($k === 'Flash' ? 'Flash' : substr($dir, strlen($k) + 1)),
                'place' => (bool) ($states[0]['place'] ?? false), 'current' => null, 'unfinished' => $isUso && rsfRealDir("$uso/neu", $dev), 'unclear' => array_slice($unclear, 0, 50),
                'parts' => array_slice($states[0]['parts'] ?? [], 0, 200),
                'states' => array_map(fn ($s) => ['state' => $s['state'], 'seq' => $s['seq'], 'time' => $s['source_time'] ?: $s['finished'], 'finished' => $s['finished'], 'files' => $s['files'],
                    'bytes' => $s['bytes'], 'missed' => count($s['missed']), 'live' => (bool) $s['live'], 'suspect' => $s['suspect'] && $s['seq'] > $conf, 'run' => $s['run']], $states)];
        }
    }
    return $out;
}

/** Where his own list of a disk connected for restore lies (root only) */
function rsfListFile(string $key): string
{
    if (!preg_match('/^(ro-)?[0-9a-f]{8}$/D', $key)) {
        throw new Problem('target_unknown');
    }
    return rsData() . "/files-$key.json";
}

/**
 * A list of units and states in his one shape, from a file on the server — the engine's states.json or his own look's:
 * only what has exactly that shape, every text checked, bounded. Shown only; never the ground for a copy.
 *
 * @return list<array{dir: string, kind: string, name: string, place: bool, current: ?bool, unfinished: bool, unclear: list<string>, parts: list<string>, states: list<array>}>
 */
function rsfListUnits(mixed $units): array
{
    $out = [];
    foreach (is_array($units) ? $units : [] as $u) {
        $dir = is_array($u) ? ($u['dir'] ?? null) : null;
        $p = is_string($dir) ? explode('/', $dir) : [];
        if (!$p || !isset(RSF_KINDS[$p[0]]) || count($p) !== ($p[0] === 'Flash' ? 1 : 2) || (isset($p[1]) && !rsfUnitName($p[1])) || count($out) >= RSF_UNITS_MAX) {
            continue;
        }
        $states = [];
        foreach (is_array($u['states'] ?? null) ? $u['states'] : [] as $s) {
            if (!is_array($s) || !rsfStateName($s['state'] ?? null) || !rsfWhole($s['seq'] ?? null) || count($states) >= RSF_STATES_MAX) {
                continue;
            }
            $int = fn (string $f): int => rsfWhole($s[$f] ?? null) ? (int) $s[$f] : 0;
            $states[] = ['state' => $s['state'], 'seq' => (int) $s['seq'], 'time' => $int('time') ?: ($int('source_time') ?: $int('finished')), 'finished' => $int('finished'),
                         'files' => $int('files'), 'bytes' => $int('bytes'), 'missed' => is_array($s['missed'] ?? null) ? count($s['missed']) : $int('missed'),
                         'live' => is_array($s['live'] ?? null) ? $s['live'] !== [] : ($s['live'] ?? null) === true,
                         // the engine: `open` = a loss nobody confirmed; his own look: said so already
                         'suspect' => array_key_exists('open', $s) ? $s['open'] === true : ($s['suspect'] ?? null) === true, 'doubt' => ($s['doubt'] ?? null) === true,
                         'run' => rsfCleanName($s['run'] ?? null) ? (string) $s['run'] : ''];
        }
        $out[] = ['dir' => $dir, 'kind' => RSF_KINDS[$p[0]], 'name' => rsfCleanName($u['name'] ?? null) ? mb_strcut((string) $u['name'], 0, 255) : ($p[1] ?? 'Flash'),
                  'place' => ($u['place'] ?? null) === true, 'current' => is_bool($u['current'] ?? null) ? $u['current'] : null,
                  'unfinished' => !empty($u['unfinished']), 'unclear' => array_slice(array_values(array_filter((array) ($u['unclear'] ?? []), 'rsfStateName')), 0, 50),
                  'parts' => array_slice(array_values(array_filter((array) ($u['parts'] ?? []), 'rsfRel')), 0, 200), 'states' => $states];
    }
    return $out;
}

/**
 * What is known of a disk with nothing mounted: {time, source: run|look, size, free, odd, cut, units}; null: nothing yet.
 * This server's own target: the engine's states.json when it speaks of this very disk and folder — or his own look, when
 * that is newer; a disk connected for restore: his own look. Which states are in doubt the disk itself can't say: rsfDoubt().
 */
function rsfList(array $k): ?array
{
    $read = fn (string $file): ?array => rsfListRead($k, $file);
    $shape = fn (array $j, string $source): array => ['time' => rsfWhole($j['time'] ?? null) ? (int) $j['time'] : 0, 'source' => $source,
        'size' => rsfWhole($j['size'] ?? null) ? (int) $j['size'] : null, 'free' => rsfWhole($j['free'] ?? null) ? (int) $j['free'] : null,
        'odd' => rsfWhole($j['odd'] ?? null) ? (int) $j['odd'] : 0, 'cut' => ($j['cut'] ?? null) === true, 'units' => rsfListUnits($j['units'] ?? null)];
    $look = $read(rsfListFile((string) $k['target']));
    $look = $look !== null && ($look['server_id'] ?? null) === $k['server_id'] ? $shape($look, 'look') : null;
    if ($k['ro']) {
        return $look === null ? null : rsfDoubt($k, $look, null);
    }
    $ctx = $GLOBALS['rs']['target_ctx'] ?? [];
    $run = $read(($ctx['state'] ?? BACKUP_DATA_DIR . '/state') . "/target-{$k['tid']}/states.json");
    $run = $run === null ? null : $shape($run, 'run');
    return $run !== null && ($look === null || $run['time'] >= $look['time']) ? rsfDoubt($k, $run, null) : ($look === null ? null : rsfDoubt($k, $look, $run));
}

/** A list of states (the engine's states.json or his own look) of exactly this disk and folder - as it is in the file, or null */
function rsfListRead(array $k, string $file): ?array
{
    clearstatcache(true, $file);
    if (is_link($file) || !is_file($file) || (int) @filesize($file) > RSF_LIST_MAX) {
        return null;
    }
    $j = json_decode((string) @file_get_contents($file, false, null, 0, RSF_LIST_MAX), true, 16);
    return is_array($j) && ($j['v'] ?? null) === 1 && ($j['id'] ?? null) === $k['tid'] && is_string($j['fs_uuid'] ?? null) && strcasecmp($j['fs_uuid'], (string) $k['usb']) === 0
        && ($j['folder'] ?? null) === $k['folder'] ? $j : null;
}

/**
 * Review M1: the disk of this server's own target carries another server's marker - that server's name ('' when not known), or
 * null: not that anybody saw. What was read of its marker last counts (targetOtherMark(): the engine's step or his own reading -
 * a step that never got to the marker leaves it, review F4). No look at the disk. A disk connected for restore: null. Before that
 * note was kept (an engine and agent before 2.99.6's): his own look at the disk (rsfLook(): `other`), or the engine's last step there
 * (state/target-<id>/result.json, `why` other_server).
 */
function rsfOther(array $k): ?string
{
    if ($k['ro']) {
        return null;
    }
    $ctx = $GLOBALS['rs']['target_ctx'] ?? [];
    if (targetMarkerWord((string) $k['tid'], $ctx) !== null) {
        return targetOtherMark((string) $k['tid'], $ctx);
    }
    $look = rsfListRead($k, rsfListFile((string) $k['target']));
    $look = $look !== null && ($look['server_id'] ?? null) === $k['server_id'] ? $look : null;          // a look under this server's id now
    $named = is_string($look['other'] ?? null) && strlen($look['other']) <= 200 && !preg_match('/[\x00-\x1f\x7f]/', $look['other']) ? $look['other'] : null;
    $file = ($GLOBALS['rs']['target_ctx']['state'] ?? BACKUP_DATA_DIR . '/state') . "/target-{$k['tid']}/result.json";
    clearstatcache(true, $file);
    $res = is_link($file) ? null : readJson($file);
    $res = is_array($res) && ($res['v'] ?? null) === 1 && ($res['id'] ?? null) === $k['tid'] ? $res : null;
    $ran = $res === null ? 0 : (rsfWhole($res['finished'] ?? null) && $res['finished'] > 0 ? (int) $res['finished'] : (int) @filemtime($file));
    // the engine's later word counts where it read the marker: «another server's», or a copy made there; a step that never got to the
    // marker (not plugged in, busy, …) says nothing of it
    if ($res !== null && $ran > (int) ($look['time'] ?? 0)) {
        if (($res['why'] ?? null) === 'other_server') {
            return $named ?? '';
        }
        if (($res['why'] ?? null) === null && in_array($res['result'] ?? null, ['ok', 'warnings'], true)) {
            return null;
        }
    }
    return $look === null ? null : $named;
}

/**
 * The states of this server's own target whose run did not end cleanly (the disk may have lost something it confirmed): what
 * the engine's last list says of the very same state ($run: that list, when $list is his own newer look), and what its
 * session.json knows since - the runs it keeps as unclean, and one never closed while no backup runs (the server died). Of a
 * disk only connected this server knows nothing more. `run` stays here: the list is for the page.
 */
function rsfDoubt(array $k, array $list, ?array $run): array
{
    $file = ($GLOBALS['rs']['target_ctx']['state'] ?? BACKUP_DATA_DIR . '/state') . "/target-{$k['tid']}/session.json";
    $s = $k['ro'] || is_link($file) ? null : readJson($file);
    $runs = [];
    if ($s !== null && ($s['v'] ?? null) === 1 && is_string($s['fs_uuid'] ?? null) && strcasecmp($s['fs_uuid'], (string) $k['usb']) === 0) {
        $idle = !(($GLOBALS['rs']['target_backup_runs'] ?? null) ?? backupLockHolder() !== null);
        foreach (array_merge([$s], array_values(is_array($s['disks'] ?? null) ? $s['disks'] : [])) as $d) {       // each disk of the target (a clone has its own)
            // rounds 4, 5 (review K4): of its runs in doubt only for want of notes, those whose clean end is noted on the disk (`trusted`, engine 2.99.6 round 5):
            // compared by the next backup all the same, never called «in doubt» here
            $trusted = is_array($d) ? array_filter((array) ($d['trusted'] ?? []), 'is_string') : [];
            foreach (is_array($d) ? array_merge(array_diff(array_filter((array) ($d['unclean'] ?? []), 'is_string'), $trusted), $idle && ($d['open'] ?? null) !== false ? [$d['run'] ?? null] : []) : [] as $r) {
                if (is_string($r) && $r !== '') {
                    $runs[$r] = true;
                }
            }
        }
    }
    $said = [];
    foreach ($run['units'] ?? [] as $u) {
        foreach ($u['states'] as $x) {
            if ($x['doubt']) {
                $said["{$u['dir']}|{$x['state']}|{$x['seq']}"] = true;
            }
        }
    }
    foreach ($list['units'] as &$u) {
        foreach ($u['states'] as &$x) {
            $x['doubt'] = $x['doubt'] || isset($runs[$x['run']]) || isset($said["{$u['dir']}|{$x['state']}|{$x['seq']}"]);
            unset($x['run']);
        }
        unset($x);
    }
    unset($u);
    return $list;
}

/**
 * «Read the states anew» (a click, or the connecting): the disk opened, everything on it listed and judged, his own list
 * written (the server's side only: his data folder). Returns rsfList()'s shape.
 */
function rsfLook(string $key, bool $wake = false): array
{
    [$mount] = rsfHold($key, $wake);
    $k = $GLOBALS['rs']['files_held'][$key];
    $pulse = hrtime(true);
    $scan = targetApart($mount, fn () => rsfScan($mount, (string) $k['folder'], rsfServers($k)), null, function () use (&$pulse): void {
        if (hrtime(true) - $pulse >= 20e9) {            // minutes on a slow disk with many states: the agent is at work all the while
            $pulse = hrtime(true);
            houseDockerPulse();
        }
    });
    if ($scan === null) {
        throw new Problem('restore_files_silent', ['name' => (string) $k['name']]);
    }
    // `other`: this server's own target whose marker named another server at this look (that server's name) - rsfOther()
    $list = ['v' => 1, 'id' => $k['tid'], 'fs_uuid' => $k['usb'], 'folder' => $k['folder'], 'server_id' => $k['server_id'], 'time' => time(),
             'other' => $k['ro'] ? null : ($GLOBALS['rs']['files_other'][$k['tid']] ?? null)] + $scan;
    rsPrivateDir(rsData());
    writeAtomic(rsfListFile($key), jsonEncode($list), 0600, 0, 0);
    logLine("Mr. Restori: target {$k['tid']} - its disk read: " . count($scan['units']) . ' unit(s), ' . array_sum(array_map(fn ($u) => count($u['states']), $scan['units']))
        . ' state(s)' . ($scan['odd'] ? ", {$scan['odd']} thing(s) nobody here made" : '') . ($scan['cut'] ? ' - more on it than he lists' : ''));
    return rsfList($k) ?? throw new Problem('restore_files_silent', ['name' => (string) $k['name']]);
}

/** A list in short, for his state: how many units and states, how many shares (the backup place apart), apps and VMs have one, the newest state and the unit whose newest one is the oldest */
function rsfListShort(?array $list): ?array
{
    if ($list === null) {
        return null;
    }
    $newest = 0;
    $oldest = null;
    $states = $open = $unfinished = 0;
    $kinds = ['share' => 0, 'app' => 0, 'vm' => 0];
    foreach ($list['units'] as $u) {
        if ($u['states'] && !$u['place'] && isset($kinds[$u['kind']])) {
            $kinds[$u['kind']]++;
        }
        $states += count($u['states']);
        $unfinished += $u['unfinished'] ? 1 : 0;
        $open += count(array_filter($u['states'], fn ($s) => $s['suspect']));
        $t = (int) ($u['states'][0]['time'] ?? 0);
        $newest = max($newest, $t);
        // review K5: how far back the disk goes - the oldest state of any unit on it (the states of the servers this one replaced with them)
        $first = (int) (end($u['states'])['time'] ?? 0);
        if ($u['states'] && !$u['place'] && ($oldest === null || $first < $oldest['time'])) {
            $oldest = ['unit' => $u['dir'], 'time' => $first];
        }
    }
    return ['time' => $list['time'] ?: null, 'source' => $list['source'], 'units' => count($list['units']), 'kinds' => $kinds, 'states' => $states, 'newest' => $newest ?: null, 'oldest' => $oldest,
            'suspect' => $open, 'unfinished' => $unfinished, 'odd' => $list['odd'], 'cut' => $list['cut']];
}

/**
 * The targets of plain files for his page (rstState()'s rows of them) — state files and device links only, no look at
 * a disk: plugged in, asleep (devs.ini), being read, and what is known of its states with nothing mounted.
 *
 * @return list<array<string, mixed>>
 */
function rsfRows(): array
{
    $ctx = $GLOBALS['rs']['target_ctx'] ?? [];
    $conn = rsfConnections();
    $rows = [];
    foreach (rsfKeys() as $key => $k) {
        $key = (string) $key;
        $present = targetPartition((string) $k['usb'], $ctx) !== null;
        $c = $k['ro'] ? $conn[$k['tid']] : null;
        $rows[] = ['key' => $key, 'id' => $k['tid'], 'name' => $k['name'], 'kind' => 'usb', 'mode' => 'files', 'own' => !$k['ro'], 'ok' => true, 'present' => $present,
                   'asleep' => $present && rsfAsleep((string) $k['usb'], $ctx), 'server' => $c['server_name'] ?? null, 'connected' => $c['connected'] ?? null,
                   'last' => $k['ro'] ? null : rstLastCopy((string) $k['tid'], $ctx), 'newest' => null, 'label' => $c['label'] ?? 'USO-' . substr((string) $k['tid'], 0, 4),
                   'fs_uuid' => $k['usb'], 'reading' => targetReadMounted((string) $k['tid'], $ctx), 'list' => rsfListShort(rsfList($k)), 'other' => rsfOther($k)];
    }
    return $rows;
}

/**
 * «States…» (a click): the units and states of one disk as they are known with nothing mounted — or, with `read`, after
 * a look at the disk itself (it must be plugged in and awake, or `wake`).
 */
function rsfStates(array $r): array
{
    $key = textField($r, 'target');
    $k = rsfCtx($key);
    $ctx = $GLOBALS['rs']['target_ctx'] ?? [];
    try {
        $list = optBool($r, 'read') ? rsfLook($key, optBool($r, 'wake')) : rsfList($k);
    } finally {
        rsfReleaseAll();
    }
    $present = targetPartition((string) $k['usb'], $ctx) !== null;
    return ['ok' => true, 'target' => $key, 'name' => $k['name'], 'own' => !$k['ro'], 'present' => $present, 'asleep' => $present && rsfAsleep((string) $k['usb'], $ctx),
            'other' => rsfOther($k), 'fs_uuid' => $k['usb'],
            'list' => $list === null ? null : ['units' => array_slice($list['units'], 0, 500), 'more' => max(0, count($list['units']) - 500)] + $list];
}

// ===================================================================== connecting a disk this server doesn't know

/**
 * «Connect for restore…» for a disk of plain files: no password, no Kopia. The disk is mounted read-only, its marker
 * taken as what the disk says of itself (id, folder, server), everything on it listed once, and both noted in HIS data
 * folder. Nothing on the disk changes, nothing reaches targets.ini. Refused: this server's own target (it is listed),
 * a disk whose id another disk here carries already (one id is one mount point and one lock).
 */
function rsfConnect(array $r): array
{
    $ctx = $GLOBALS['rs']['target_ctx'] ?? [];
    $uuid = textField($r, 'disk');
    $disk = array_values(array_filter(targetLookDisks($ctx), fn ($d) => $d['fs_uuid'] === $uuid))[0] ?? throw new Problem('target_absent');
    $marker = $disk['marker'] ?? throw new Problem('restore_target_no_marker');
    if ($marker['mode'] !== 'files' || $marker['folder'] === null) {
        throw new Problem('restore_target_mode');
    }
    $id = (string) $marker['id'];
    $own = backupReadTargets($GLOBALS['rs']['targets_file'] ?? null)[$id] ?? null;
    if ($own !== null) {
        if (strcasecmp((string) ($own['fs_uuid'] ?? ''), $uuid) !== 0) {
            throw new Problem('restore_files_twin', ['name' => $disk['label']]);
        }
        // this server's very disk: its own - or its marker names another server since (a new USB stick here, or taken over); taken over
        // beside, into a folder of its own (review F3): that server's, not read through this target any more
        throw new Problem(rsfTakenKey($disk, $marker, $own), ['name' => $disk['label'], 'server' => (string) $marker['server_name'] ?: '?']);
    }
    if (isset(rsfConnections()[$id]) || isset(rstRead()['connections'][$id])) {
        throw new Problem('restore_target_connected', ['name' => $disk['label']]);
    }
    rstDrop($id);
    $conn = ['id' => $id, 'fs_uuid' => $uuid, 'folder' => (string) $marker['folder'], 'server_id' => (string) $marker['server_id'], 'server_name' => (string) $marker['server_name'],
             'label' => (string) $disk['label'], 'created' => (string) $marker['created'], 'connected' => time()];
    rsfChange(function (array &$c) use ($id, $conn): void {
        $c[$id] = $conn;
    });
    try {
        rsfLook("ro-$id", true);          // the click is the word: the disk was just looked at
    } catch (Throwable $e) {
        rsfChange(function (array &$c) use ($id): void {
            unset($c[$id]);
        });
        @unlink(rsfListFile("ro-$id"));
        throw $e;
    } finally {
        rsfReleaseAll();
    }
    logLine("Mr. Restori: target $id (the disk {$disk['label']}, plain files of «{$conn['server_name']}») - connected for restore, read-only");
    return ['ok' => true, 'target' => "ro-$id"];
}

/** «Disconnect» of a disk of plain files: his note and his list of it gone; the disk untouched */
function rsfDisconnect(string $key): array
{
    if (!preg_match('/^ro-([0-9a-f]{8})$/D', $key, $m) || !isset(rsfConnections()[$m[1]])) {
        throw new Problem('target_unknown');
    }
    $id = $m[1];
    $label = rsfConnections()[$id]['label'];
    rstDrop($id);
    if (isset($GLOBALS['rs']['target_open'][$id]) || (rsRunningJob() !== null && rstJobUses($key))) {
        throw new Problem('restore_target_busy', ['name' => $label]);
    }
    rsfChange(function (array &$c) use ($id): void {
        unset($c[$id]);
    });
    $file = rsfListFile($key);
    if (is_file($file) && !is_link($file)) {
        @unlink($file);
    }
    logLine("Mr. Restori: target $id - the disk of plain files is no longer connected for restore");
    return ['ok' => true];
}

// ===================================================================== states as moments

/** @return array{string, string}|null the unit an app's or a VM's own states lie in: [kind, name] */
function rsfOwnUnit(?array $owner): ?array
{
    return $owner !== null && in_array($owner['kind'], ['app', 'vm'], true) ? [(string) $owner['kind'], (string) $owner['name']] : null;
}

/** Where in a state of the unit $u the folder $share/$rel lies ('' = the state itself), or null: not a unit of it */
function rsfInUnit(array $u, string $share, string $rel, ?array $own): ?string
{
    $in = $rel === '' ? '' : "/$rel";
    return $u['dir'] === "Shares/$share" ? $in : ($own === [$u['kind'], $u['name']] ? "/$share$in" : null);
}

/**
 * His state with what his USB disks of plain files have of each share and of each folder of an app or VM (`usb`: how many
 * states, the newest, on which disks) — what rsFilesStates() would offer for it, from the lists alone: each disk's list
 * read once, nothing mounted. Without it a share that has no snapshot here had no way back on its own row (2026-12-16).
 */
function rsfMark(array $state): array
{
    $lists = [];
    foreach (rsfKeys() as $k) {
        $units = rsfList($k)['units'] ?? [];
        if ($units) {
            $lists[] = ['name' => (string) $k['name'], 'present' => targetPartition((string) $k['usb'], $GLOBALS['rs']['target_ctx'] ?? []) !== null, 'units' => $units];
        }
    }
    $has = function (string $path, ?array $owner) use ($lists): ?array {
        $p = explode('/', $path, 5);
        if (!str_starts_with($path, '/mnt/user/') || ($p[3] ?? '') === '') {
            return null;
        }
        $out = ['n' => 0, 'newest' => null, 'disks' => [], 'present' => false];
        foreach ($lists as $l) {
            $n = 0;
            foreach ($l['units'] as $u) {
                $in = rsfInUnit($u, $p[3], $p[4] ?? '', rsfOwnUnit($owner));
                // an app's or VM's own unit holds only its parts: a share it binds, too, isn't one of them
                $held = $u['kind'] === 'share' || !$u['parts'] || array_filter($u['parts'], fn ($x) => under(implode('/', array_slice($p, 3)), $x));
                if ($in !== null && $held) {
                    $n += count($u['states']);
                    $out['newest'] = max((int) $out['newest'], (int) ($u['states'][0]['time'] ?? 0)) ?: null;
                }
            }
            if ($n) {
                $out = ['n' => $out['n'] + $n, 'disks' => [...$out['disks'], $l['name']], 'present' => $out['present'] || $l['present']] + $out;
            }
        }
        return $out['n'] ? $out : null;
    };
    foreach (['apps' => 'app', 'vms' => 'vm'] as $list => $kind) {
        foreach ($state[$list] as $i => $x) {
            foreach (['folders', 'shares'] as $part) {
                foreach ((array) ($x[$part] ?? []) as $n => $f) {
                    $state[$list][$i][$part][$n]['usb'] = $has((string) $f['path'], ['kind' => $kind, 'name' => $x['name']]);
                }
            }
        }
    }
    foreach ($state['shares_back'] as $i => $s) {
        $state['shares_back'][$i]['usb'] = $has((string) $s['path'], null);
    }
    // … and of each share of the server that is gone, also one that isn't here yet («Onto a new server»)
    foreach ((array) ($state['server']['set']['shares'] ?? []) as $i => $s) {
        $state['server']['set']['shares'][$i]['usb'] = $has("/mnt/user/{$s['name']}", null);
    }
    return $state;
}

/**
 * The states on his disks of plain files that can hold $path (/mnt/user/<share>[/…]), as moments «brought back elsewhere»
 * (rspRestored()'s shape, rsMoments()'s second list) — from the lists alone, nothing mounted: the share's own unit
 * (Shares/<share>/<state>/…) and, for an app's or VM's folder, the unit whose states carry its name (Apps/<folder>/<state>/
 * <share>/…; the engine names the folder, of two names that come out the same not as their packages are). Whether a
 * state really holds the folder is seen when it is picked (the disk plugged in): `path` exists only while the disk is open.
 *
 * @return list<array<string, mixed>>
 */
function rsFilesStates(string $path, ?array $owner, array $ctx): array
{
    $sp = rsSharePath($path, $ctx);
    if (!$sp || $sp[2] !== null || !str_starts_with($path, '/mnt/user/')) {
        return [];
    }
    [$share, $rel] = $sp;
    $own = rsfOwnUnit($owner);
    $tctx = $GLOBALS['rs']['target_ctx'] ?? [];
    $out = [];
    foreach (rsfKeys() as $key => $k) {
        $key = (string) $key;
        $list = rsfList($k);
        $root = targetMountPoint((string) $k['tid'], $tctx) . "/{$k['folder']}";
        $present = targetPartition((string) $k['usb'], $tctx) !== null;
        foreach ($list['units'] ?? [] as $u) {
            $in = rsfInUnit($u, $share, $rel, $own);
            if ($in === null) {
                continue;
            }
            foreach (array_slice($u['states'], 0, RS_MOMENTS_MAX) as $s) {
                $top = "$root/{$u['dir']}/{$s['state']}";
                $out[] = ['id' => "usb:$key:" . $u['kind'][0] . ":{$s['state']}", 'name' => $k['name'], 'time' => (int) $s['time'], 'path' => $top . $in,
                          'ours' => false, 'kopia' => true, 'top' => $top,
                          'usb' => ['target' => $key, 'name' => $k['name'], 'unit' => $u['dir'], 'state' => $s['state'], 'seq' => $s['seq'], 'sub' => ltrim($in, '/'),
                                    'present' => $present, 'bytes' => $s['bytes'], 'missed' => $s['missed'], 'live' => $s['live'], 'suspect' => $s['suspect'], 'doubt' => $s['doubt']]];
            }
        }
    }
    return $out;
}

/**
 * rsMomentHolds() for a state on a disk: looked into only while the disk is open already (held for this request, or kept
 * from the last click) — never mounted to answer a list. Null: not looked into.
 *
 * @return list<string>|null
 */
function rsfMomentHolds(array $moment, bool $whole): ?array
{
    if (!rsfIsOpen((string) $moment['usb']['target'])) {
        return null;
    }
    $p = (string) $moment['parts']['kopia']['path'];
    return rsfRead($p, function () use ($p, $moment, $whole): array {
        clearstatcache(true, $p);
        return rsLinkBelow((string) $moment['parts']['kopia']['top'], $p) || !($whole ? rsDirHasEntries($p) : rsThere($p)) ? [] : ['kopia'];
    });
}

/**
 * A state on a disk was picked for a plan or a look: the disk opened (plugged in? awake, or `wake`?), the state's folder
 * and record read again and compared with what the list showed (its running number), and what the record says about this
 * folder — files that could not be read that night, parts copied while they ran, a loss nobody confirmed. The blocker,
 * or null with the notes for the plan in $notes.
 *
 * @param-out list<array{key: string, params: array, warn?: bool}> $notes
 */
function rsfMomentOpen(array $moment, bool $wake, ?array &$notes = null): ?array
{
    $u = $moment['usb'];
    $notes = [];
    try {
        $st = rsfStateOpen((string) $u['target'], (string) $u['unit'], (string) $u['state'], $wake);
    } catch (Problem $p) {
        return ['key' => $p->key, 'params' => $p->params + ['name' => (string) $u['name']]];
    }
    $rec = $st['record'];
    if ($rec['seq'] !== (int) $u['seq']) {
        return ['key' => 'restore_files_state', 'params' => ['unit' => (string) $u['unit'], 'state' => (string) $u['state']]];
    }
    $sub = (string) $u['sub'];
    $notes = rsfRecordNotes($rec, (string) $u['name'], fn (string $p): bool => $sub === '' || under($p, $sub) || under($sub, $p), !empty($u['suspect']), !empty($u['doubt']));
    return null;
}

/**
 * What a state's record says to whoever brings something back from it, as notes for the plan: where it comes from, the files
 * the backup could not read that night (those $below: in or above what comes back; all of them here from an earlier state:
 * said so), parts copied while they ran, a loss nobody confirmed, a run that did not end cleanly.
 *
 * @return list<array{key: string, params: array, warn?: bool}>
 */
function rsfRecordNotes(array $rec, string $name, callable $below, bool $suspect, bool $doubt): array
{
    $notes = [['key' => 'note.usb_from', 'params' => ['name' => $name, 'when' => $rec['source_time'] ?: $rec['finished']]]];
    $missed = array_values(array_filter($rec['missed'], fn ($m) => $below($m['path'])));
    if ($missed) {
        $old = array_values(array_filter($missed, fn ($m) => $m['from'] !== null));
        $names = array_map(fn ($m) => rsNameShown($m['path']) . ($m['dir'] ? '/' : ''), $missed);
        $notes[] = ['key' => count($old) === count($missed) ? 'note.usb_missed_old' : 'note.usb_missed', 'warn' => true,
                    'params' => ['n' => count($missed), 'names' => rsNamesSome($names)]];
    }
    $live = array_values(array_filter($rec['live'], $below));
    if ($live) {
        $notes[] = ['key' => $rec['kind'] === 'vm' ? 'note.usb_live_vm' : 'note.usb_live', 'warn' => true, 'params' => ['names' => rsNamesSome(array_map('rsNameShown', $live))]];
    }
    if ($suspect) {
        $notes[] = ['key' => 'note.usb_suspect', 'warn' => true, 'params' => []];
    }
    if ($doubt) {
        $notes[] = ['key' => 'note.usb_doubt', 'warn' => true, 'params' => []];
    }
    // not silently less than a local restore: said in every plan from such a disk (rsfForeignOpts())
    $notes[] = ['key' => 'note.usb_plain', 'params' => []];
    return $notes;
}

/**
 * How rsync copies from a path that is another server's word: from a target's disk of plain files (every one of them, this
 * server's own too - it may have been lent or edited since, and its marker and records prove nothing about who wrote a
 * file) no device nodes, FIFOs or sockets, no set-uid bit and no set-gid bit of a FILE; the set-gid bit of FOLDERS stays
 * (a share's folders carry it on purpose, and on a folder it gives nobody anything). From a partner's copy no s bit at all.
 * From either never a file's capabilities (security.capability: a set-uid bit by another name) - with a filter for attributes
 * rsync no longer leaves system.* out by itself (rsAclArgs()). What is left out is said: in the plan (`note.usb_plain`) and
 * in the restore's log.
 *
 * @param list<string> $sources
 * @return list<string>
 */
function rsfForeignOpts(array $sources): array
{
    $disk = $sources && !array_filter($sources, fn ($x) => rsfUnder((string) $x) === null);
    return ['--no-D', $disk ? '--chmod=u-s,Fg-s' : '--chmod=ug-s', '--filter=-x security.capability', '--filter=-x system.*'];
}

/** … and its line in the restore's log, once per copy from such a disk */
function rsfForeignSay(array $j, array $sources): void
{
    if ($sources && !array_filter($sources, fn ($x) => rsfUnder((string) $x) === null)) {
        rsLog((string) $j['id'], '  from a USB disk of plain files: device files, FIFOs and sockets are not copied; set-uid and set-gid bits and capabilities of files are dropped (a folder keeps its set-gid bit)');
    }
}

// ===================================================================== sizes: never a du on the disk

/**
 * How much a path on a disk of plain files holds — rsSizeOf()'s answer, or null for any other path (and for one no state
 * looked at in this request holds). A state's whole folder: what its record counted. A folder inside: walked here while the
 * disk is open (lstat only; RSF_WALK_MAX entries and RSF_WALK_SECONDS for all walks of one request). Beyond that nothing is
 * measured one by one: the whole state's size counts once for all that is left of it (`upper`: an upper bound, said in the
 * plan, never shown as an entry's own size). Never a background du there.
 *
 * @return array{bytes: int, apparent: int, upper?: bool}|null
 */
function rsfSizeOf(string $path): ?array
{
    return rsfUnder($path) === null ? null : $GLOBALS['rs']['files_req']['sizes'][$path] ?? rsfRead($path, fn (): ?array => rsfMeasure($path));
}

/** ... looked at on the disk */
function rsfMeasure(string $path): ?array
{
    $req = &$GLOBALS['rs']['files_req'];             // this request's answers and its walking time (rsfReleaseAll() ends it)
    $req ??= ['sizes' => [], 'until' => null, 'seen' => 0, 'upper' => []];
    if (isset($req['sizes'][$path])) {
        return $req['sizes'][$path];
    }
    $whole = $top = null;
    foreach ((array) ($GLOBALS['rs']['files_seen'] ?? []) as $name => $rec) {
        [$key, $dir, $state] = explode('|', (string) $name, 3);
        $k = $GLOBALS['rs']['files_held'][$key] ?? null;
        $t = $k === null ? null : rsfMountRoot() . "/{$k['tid']}/{$k['folder']}/$dir/$state";
        if ($t !== null && under($path, $t)) {
            [$whole, $top] = [(int) $rec['bytes'], $t];
        }
    }
    if ($whole === null) {
        return null;
    }
    if ($path === $top) {
        return $req['sizes'][$path] = ['bytes' => $whole, 'apparent' => $whole];
    }
    $over = function () use (&$req, $path, $top, $whole): array {
        $first = !isset($req['upper'][$top]);
        $req['upper'][$top] = true;
        $GLOBALS['rs']['files_upper'] = true;
        return $req['sizes'][$path] = ['bytes' => $first ? $whole : 0, 'apparent' => $first ? $whole : 0, 'upper' => true];
    };
    $req['until'] ??= hrtime(true) + (int) (RSF_WALK_SECONDS * 1e9);
    if (isset($req['upper'][$top]) || hrtime(true) > $req['until']) {
        return $over();
    }
    clearstatcache(true, $path);
    $st = @lstat($path);
    if ($st !== false && ($st['mode'] & 0170000) !== 0040000) {
        return $req['sizes'][$path] = ['bytes' => max(0, (int) $st['blocks']) * 512, 'apparent' => (int) $st['size']];
    }
    $sum = $blocks = 0;
    $stack = $st === false ? [] : [$path];
    while ($stack) {
        $d = array_pop($stack);
        $h = @opendir($d);
        while ($h !== false && ($e = readdir($h)) !== false) {
            if ($e === '.' || $e === '..') {
                continue;
            }
            if (++$req['seen'] > RSF_WALK_MAX || hrtime(true) > $req['until']) {
                closedir($h);
                return $over();
            }
            $f = @lstat("$d/$e");
            if ($f === false) {
                continue;
            }
            if (($f['mode'] & 0170000) === 0040000) {
                $stack[] = "$d/$e";
            } elseif (($f['mode'] & 0170000) === 0100000) {
                $sum += (int) $f['size'];
                $blocks += max(0, (int) $f['blocks']) * 512;
            }
        }
        $h !== false && closedir($h);
    }
    return $req['sizes'][$path] = ['bytes' => $blocks, 'apparent' => $sum];
}

// ===================================================================== a plan and its job

/**
 * What a share's state leaves out (the engine, _fl_unit_shares): the folders of apps and VMs that lie on the disk with their own
 * unit. Those in what comes back ($below: share or share/folder …) and not in this state are said in the plan - and what of
 * them this server has today and goes aside with the folder around it ($asides: share/folder => where that goes), with its
 * place there. Nothing is fetched or put back by itself. Both stay in the plan's `after`: said with the result too.
 */
function rsfUnitsNote(array &$plan, array $usb, array $below, string $user, array $asides = []): void
{
    $k = rsfKeys()[(string) $usb['target']] ?? null;
    if ($k === null || !str_starts_with((string) $usb['unit'], 'Shares/')) {
        return;                                             // an app's or VM's own unit holds its folders whole
    }
    $share = substr((string) $usb['unit'], strlen('Shares/'));
    // review M3: a share's state holds what the backup's rules let through - folders left out by a rule, new ones nobody decided on yet
    // are not in it (unlike a local snapshot). What of them is here today goes aside with the folder it lies in: said, with that place
    if ($asides) {
        $paths = rsNamesSome(array_map(fn ($to) => rsNameShown((string) $to), array_values(array_unique(array_map('strval', $asides)))));
        $plan['notes'][] = ['key' => 'note.usb_rules_aside', 'warn' => true, 'params' => ['n' => count(array_unique($asides)), 'paths' => $paths]];
        $plan['after'][] = ['key' => 'after.usb_rules_aside', 'params' => ['n' => count(array_unique($asides)), 'paths' => $paths]];
    }
    $parts = [];
    foreach (rsfList($k)['units'] ?? [] as $u) {
        foreach (in_array($u['kind'], ['app', 'vm'], true) ? $u['parts'] : [] as $p) {
            if (str_starts_with($p, "$share/") && array_filter($below, fn ($b) => under($p, $b))) {
                $parts[$p][] = $u['name'];
            }
        }
    }
    $top = rsfMountRoot() . "/{$k['tid']}/{$k['folder']}/{$usb['unit']}/{$usb['state']}";
    // an older state may still hold them: from before the app had its own unit
    $parts = $parts === [] ? [] : rsfRead($top, fn (): array => array_filter($parts, fn ($p) => !rsThere($top . substr((string) $p, strlen($share))), ARRAY_FILTER_USE_KEY));
    if (!$parts) {
        return;
    }
    ksort($parts, SORT_STRING);
    $names = rsNamesSome(array_map(fn ($p, $of) => rsNameShown((string) $p) . ' (' . implode(', ', array_unique($of)) . ')', array_keys($parts), $parts));
    $plan['notes'][] = ['key' => 'note.usb_units', 'warn' => true, 'params' => ['n' => count($parts), 'names' => $names]];
    $plan['after'][] = ['key' => 'after.usb_units', 'params' => ['n' => count($parts), 'names' => $names]];
    $aside = [];
    foreach (array_map('strval', array_keys($parts)) as $p) {
        foreach ($asides as $at => $to) {
            clearstatcache(true, "$user/$p");
            if (under($p, (string) $at) && rsThere("$user/$p")) {
                $aside[] = rsNameShown($to . substr($p, strlen((string) $at)));
            }
        }
    }
    if ($aside) {
        $plan['notes'][] = ['key' => 'note.usb_units_aside', 'warn' => true, 'params' => ['n' => count($aside), 'paths' => rsNamesSome($aside)]];
        $plan['after'][] = ['key' => 'after.usb_units_aside', 'params' => ['n' => count($aside), 'paths' => rsNamesSome($aside)]];
    }
}

/**
 * A plan whose steps read a disk of plain files (a source below a target's mount): those steps are marked as a target's
 * (`target` = its key: rsync's exit 23 names the files it could not read, the page says «being read») and as another
 * server's word (`foreign`), and the plan gets the disk's own two steps around all others — `files_open` first (the disk
 * held, every state the copies read looked at once more: still that very one) and `files_close` last. A state none of this
 * request's looks proved is looked at now; not provable: a blocker.
 */
function rsfPlanWrap(array $plan): array
{
    $use = [];
    foreach ((array) ($plan['steps'] ?? []) as $i => $s) {
        if (!is_array($s) || in_array($s['do'] ?? '', ['files_open', 'files_close'], true)) {
            unset($plan['steps'][$i]);
            continue;
        }
        foreach ((array) ($s['sources'] ?? (isset($s['from']) && is_string($s['from']) ? [$s['from']] : [])) as $src) {
            $at = is_string($src) ? rsfUnder($src) : null;
            if ($at === null) {
                continue;
            }
            $key = null;
            foreach (rsfKeys() as $kk => $k) {
                $key ??= $k['tid'] === $at[0] ? (string) $kk : null;
            }
            // <server's folder>/<Shares|Apps|VMs>/<unit>/<state>/… or <server's folder>/Flash/<state>/…
            $p = explode('/', $at[1]);
            $flash = ($p[1] ?? '') === 'Flash';
            $dir = $flash ? 'Flash' : ($p[1] ?? '') . '/' . ($p[2] ?? '');
            $state = (string) ($p[$flash ? 2 : 3] ?? '');
            if ($key === null) {
                $plan['blockers'][] = ['key' => 'target_unknown', 'params' => []];
                continue;
            }
            $use[$key][$dir . '|' . $state] = [$dir, $state];
            $plan['steps'][$i]['target'] = $key;
            $plan['steps'][$i]['foreign'] = true;
        }
    }
    $plan['steps'] = array_values($plan['steps'] ?? []);
    if (!$use) {
        return $plan;
    }
    $open = [];
    foreach ($use as $key => $states) {
        $key = (string) $key;
        $k = rsfCtx($key);
        $list = [];
        foreach ($states as [$dir, $state]) {
            try {
                $rec = $GLOBALS['rs']['files_seen']["$key|$dir|$state"] ?? rsfStateOpen($key, $dir, $state, !empty($plan['target']['wake']))['record'];
                $list[] = ['unit' => $dir, 'state' => $state, 'seq' => $rec['seq']];
            } catch (Problem $p) {
                $b = ['key' => $p->key, 'params' => $p->params + ['name' => (string) $k['name']]];
                in_array($b, $plan['blockers'], true) || $plan['blockers'][] = $b;
            }
        }
        $open[] = ['do' => 'files_open', 'target' => $key, 'target_name' => (string) $k['name'], 'states' => $list];
        $plan['steps'][] = ['do' => 'files_close', 'target' => $key, 'target_name' => (string) $k['name']];
    }
    $plan['steps'] = array_merge($open, $plan['steps']);
    if (!empty($GLOBALS['rs']['files_upper'])) {
        $plan['notes'][] = ['key' => 'note.usb_size_upper', 'params' => []];
    }
    return $plan;
}

/**
 * The job's first step for a disk of plain files: held for all steps that follow (the user started this restore: a disk
 * that fell asleep since is read), and every state the plan named looked at again — the folder, its record, the same
 * running number. Anything else: failed before anything on the server was touched.
 */
function rsfDoOpen(array &$j, array $s): array
{
    $key = is_string($s['target'] ?? null) ? $s['target'] : '';
    $name = (string) ($s['target_name'] ?? $key);
    $wait = $GLOBALS['rs']['target_wait'] ?? null;
    try {
        // the job's own step: a disk the agent lets go right now is waited for a few seconds (round 4, review A1 - rsJob() says it for every step)
        $GLOBALS['rs']['target_wait'] = $wait ?? RST_JOB_WAIT;
        rsfHold($key, true);
        $GLOBALS['rs']['target_wait'] = $wait;
        foreach ((array) ($s['states'] ?? []) as $st) {
            $rec = rsfStateOpen($key, (string) ($st['unit'] ?? ''), (string) ($st['state'] ?? ''), true)['record'];
            if ($rec['seq'] !== ($st['seq'] ?? null)) {
                return rsFail('files_state_changed', ['name' => $name, 'state' => (string) ($st['state'] ?? '')]);
            }
        }
    } catch (Problem $p) {
        return rsFail('target_not_ready', ['name' => $name], $p->key);
    } finally {
        $GLOBALS['rs']['target_wait'] = $wait;
    }
    return ['state' => 'ok'];
}

/** ... and its last one: let go (a job that ends earlier lets go all the same: rsJob()'s end, rsfReleaseAll()) */
function rsfDoClose(array &$j, array $s): array
{
    $key = is_string($s['target'] ?? null) ? $s['target'] : '';
    $k = $GLOBALS['rs']['files_held'][$key] ?? null;
    if ($k !== null) {
        unset($GLOBALS['rs']['files_held'][$key]);
        rstClose($k);
    }
    return ['state' => 'ok'];
}

// ===================================================================== from «States…»: any unit browsed, the backup place fetched, the disk taken over

/** What his list says of one state (suspicious, in doubt) - shown only; [suspect, doubt] */
function rsfListFlags(array $k, string $dir, string $state): array
{
    foreach (rsfList($k)['units'] ?? [] as $u) {
        foreach ($u['dir'] === $dir ? $u['states'] : [] as $s) {
            if ($s['state'] === $state) {
                return [$s['suspect'], $s['doubt']];
            }
        }
    }
    return [false, false];
}

/**
 * «Browse…» in one state of any unit on the disk (`usb` its key, `unit` its folder there, `ksnap` the state): a share this
 * server doesn't have, an app's or a VM's unit, the flash. One folder per request, in the shape of a kept moment's browse
 * (rsBrowseKept()); a link is shown, never followed. Not plugged in, asleep, not as listed: said in the list's place.
 */
function rsfBrowse(array $r, string $rel, string $q, int $offset, bool $wake): array
{
    $key = textField($r, 'usb');
    $dir = textField($r, 'unit');
    $state = textField($r, 'ksnap');
    $k = rsfCtx($key);
    $out = ['ok' => true, 'from' => 'kept', 'usb' => $key, 'partner' => $k['name'], 'unit' => $dir, 'ksnap' => $state, 'rel' => $rel, 'q' => $q, 'time' => null,
            'asleep' => [], 'woken' => [], 'here' => false, 'link' => false, 'usb_no' => null, 'usb_notes' => [],
            'entries' => [], 'total' => 0, 'offset' => 0, 'more' => 0, 'cut' => false, 'left' => []];
    try {
        try {
            $st = rsfStateOpen($key, $dir, $state, $wake);
        } catch (Problem $p) {
            $out['usb_no'] = ['key' => $p->key, 'params' => $p->params + ['name' => (string) $k['name']]];
            return $out;
        }
        $out['time'] = $st['record']['source_time'] ?: $st['record']['finished'];
        $path = $rel === '' ? $st['path'] : "{$st['path']}/$rel";
        try {
            return array_merge($out, rsfRead($path, function () use ($st, $path, $q, $offset): array {
                $link = rsLinkBelow($st['path'], $path);
                clearstatcache(true, $path);
                $here = !$link && is_dir($path);
                return ['link' => $link, 'here' => $here] + ($here ? rsBrowseList([['base' => 'usb', 'path' => $path]], $q, $offset) : []);
            }));
        } catch (Problem $p) {
            $out['usb_no'] = ['key' => $p->key, 'params' => $p->params];
            return $out;
        }
    } finally {
        rsfReleaseAll();
    }
}

/**
 * A pick out of a state browsed from «States…»: only into the restore folder of the office's share (like a pick out of a
 * partner's kept copy) - where it belongs on this server nobody here knows. The disk's own steps come with rsfPlanWrap().
 */
function rsfPlanPick(array $r, array $items, bool $wake, string $stamp, array &$ctx): array
{
    $key = textField($r, 'usb');
    $dir = textField($r, 'unit');
    $state = textField($r, 'ksnap');
    $k = rsfCtx($key);
    $plan = rsPlanBase('files', rsPickWhat($k['name'] . ' ' . $dir, $items),
        ['usb' => $key, 'unit' => $dir, 'ksnap' => $state, 'mode' => 'folder', 'wake' => $wake, 'owner' => 'usb', 'id' => $key, 'items' => $items, 'pick' => true]);
    $plan['pick'] = true;
    $plan['method'] = 'folder';
    $plan['options'] = ['way' => ['folder'], 'asleep' => [], 'woken' => [], 'nothing_live' => false, 'items' => [], 'folder' => null, 'partner' => $k['name']];
    try {
        $st = rsfStateOpen($key, $dir, $state, $wake);
    } catch (Problem $p) {
        $plan['blockers'][] = ['key' => $p->key, 'params' => $p->params + ['name' => (string) $k['name']]];
        $plan['options']['asleep'] = $p->key === 'restore_files_asleep' ? [(string) $k['name']] : [];
        return $plan;
    }
    $rec = $st['record'];
    $top = $st['path'];
    // round 4 (tester N4): the folder named by the time the page shows for the state (when its source was read), not by its folder's name (when the run began)
    $shown = (int) ($rec['source_time'] ?: $rec['finished']);
    $label = basename($dir) . '-' . ($shown > 0 ? date('Y-m-d_Hi', $shown) : $state);
    [$suspect, $doubt] = rsfListFlags($k, $dir, $state);
    $plan['moment'] = ['id' => "usb:$key:$dir:$state", 'name' => $state, 'time' => $rec['source_time'] ?: $rec['finished'], 'ours' => false, 'kopia' => true, 'aside' => null, 'partner' => null,
                       'usb' => ['target' => $key, 'name' => $k['name'], 'unit' => $dir, 'state' => $state, 'seq' => $rec['seq']], 'parts' => []];
    array_push($plan['notes'], ...rsfRecordNotes($rec, (string) $k['name'], fn (string $p): bool => (bool) array_filter($items, fn ($i) => under($p, $i) || under($i, $p)), $suspect, $doubt));
    $folder = rsPickFolder($label, $stamp, $ctx);
    $plan['options']['folder'] = $folder;
    $free = rsPickFolderCheck($plan, $ctx, $wake, $folder);
    $within = rtrim((string) ($ctx['user'] ?? '/mnt/user'), '/') . '/' . BACKUP_OFFICE_SHARE;
    $steps = [];
    $need = 0;
    $is = rsfRead($top, function () use ($top, $items): array {          // each item: a link on its way, not there, a file or a folder (and its size)
        $is = [];
        foreach ($items as $rel) {
            $p = "$top/$rel";
            clearstatcache(true, $p);
            $is[$rel] = rsLinkBelow($top, dirname($p)) ? 'link' : (is_link($p) ? 'file' : (!file_exists($p) ? 'none' : (is_dir($p) ? 'dir' : 'file')));
            if (in_array($is[$rel], ['file', 'dir'], true)) {
                rsfSizeOf($p);
            }
        }
        return $is;
    });
    foreach ($items as $rel) {
        $p = "$top/$rel";
        if ($is[$rel] === 'link') {
            $plan['blockers'][] = ['key' => 'restore_browse_link', 'params' => ['path' => $rel]];
            continue;
        }
        if ($is[$rel] === 'none') {
            $plan['blockers'][] = ['key' => 'restore_not_in_snapshot', 'params' => ['path' => $rel]];
            continue;
        }
        $file = $is[$rel] === 'file';
        $plan['options']['items'][] = ['rel' => $rel, 'kind' => $file ? 'file' : 'dir', 'there' => false, 'found' => true];
        $to = "$folder/$rel";
        if (!rsCleanPath($to)) {
            throw new Problem('unknown_target', ['target' => $to]);
        }
        clearstatcache(true, $to);
        if (file_exists($to) || is_link($to)) {
            $plan['blockers'][] = ['key' => 'restore_exists', 'params' => ['path' => $to]];
        }
        $steps[] = ['do' => 'copy', 'from' => $p, 'sources' => [$p], 'to' => $to, 'dataset' => null, 'tops' => [$top], 'like' => dirname($p), 'like_depth' => count(explode('/', $rel)) - 1,
                    'within' => $within, 'foreign' => true] + ($file ? ['file' => true] : []);
        $need += (int) (rsfSizeOf($p)['bytes'] ?? 0);
    }
    $plan['sizes'] = ['need' => $need, 'free' => $free, 'measuring' => false, 'what' => 'files'];
    if ($free !== null && $need > $free * 0.95) {
        $plan['blockers'][] = ['key' => 'restore_no_space', 'params' => ['need' => $need, 'free' => $free]];
    }
    $plan['notes'][] = ['key' => 'note.pick_folder', 'params' => ['path' => $folder]];
    $plan['after'][] = ['key' => 'after.pick_folder', 'params' => ['path' => $folder]];
    rsfUnitsNote($plan, $plan['moment']['usb'], array_map(fn ($i) => substr($dir, strlen('Shares/')) . "/$i", $items), '');
    $plan['steps'] = $steps;
    return $plan;
}

/**
 * «Fetch the backup place…» from a disk of plain files (kind `usb_place`; `usb` its key, `state` one of the place's - none:
 * the newest): the place's share as it lay in that state copied by one ordinary copy step into
 * <office's share>/restore/<id>-place-<time>, and noted like a place fetched from a Kopia target (rstPlaceNote(): `from` =
 * files@<the server's id>). From then on it is his backup place where this server has none (rsTargetPlaces()): the
 * packages of all apps and VMs, the old settings, «Onto a new server» - read as another server's word. Nothing is
 * written to the disk, nothing in targets.ini.
 */
function rsfPlanPlace(array $r, string $stamp): array
{
    $key = textField($r, 'usb');
    $wake = optBool($r, 'wake');
    $k = rsfCtx($key);
    $settings = $GLOBALS['rs']['settings'] ?? backupReadSettings(BACKUP_DATA_DIR . '/settings.ini');
    $ctx = $GLOBALS['rs']['ctx'] ?? rsContext($settings);
    $want = optText($r, 'state');
    $unit = null;
    foreach (rsfList($k)['units'] ?? [] as $u) {
        if ($u['place'] && $u['kind'] === 'share' && $u['states'] && ($want === '' || in_array($want, array_column($u['states'], 'state'), true))) {
            $unit ??= $u;
        }
    }
    $plan = rsPlanBase('usb_place', $k['name'], ['usb' => $key, 'state' => $want, 'wake' => $wake, 'place' => true, 'target' => $key, 'target_name' => (string) $k['name']]);
    $plan['method'] = 'folder';
    $plan['options'] = ['asleep' => [], 'woken' => []];
    if ($unit === null) {
        $plan['blockers'][] = ['key' => 'restore_files_no_place', 'params' => ['name' => (string) $k['name']]];
        return $plan;
    }
    $state = $want !== '' ? $want : (string) $unit['states'][0]['state'];
    try {
        $st = rsfStateOpen($key, (string) $unit['dir'], $state, $wake);
    } catch (Problem $p) {
        $plan['blockers'][] = ['key' => $p->key, 'params' => $p->params + ['name' => (string) $k['name']]];
        $plan['options']['asleep'] = $p->key === 'restore_files_asleep' ? [(string) $k['name']] : [];
        return $plan;
    }
    $rec = $st['record'];
    // what makes it a backup place: said by its record, and its packages' folder is there (never a link)
    $shape = rsfRead($st['path'], fn (): array => array_filter([BACKUP_DESK_DIR, 'unraid-backup'], fn ($sub) => !rsLinkBelow($st['path'], "{$st['path']}/$sub") && is_dir("{$st['path']}/$sub")));
    if (!$rec['place'] || !$shape) {
        $plan['blockers'][] = ['key' => 'restore_files_no_place', 'params' => ['name' => (string) $k['name']]];
        return $plan;
    }
    [$suspect, $doubt] = rsfListFlags($k, (string) $unit['dir'], $state);
    $time = $rec['source_time'] ?: $rec['finished'];
    $plan['target'] += ['from' => 'files@' . $k['server_id'], 'server' => $k['ro'] ? (string) (rsfConnections()[$k['tid']]['server_name'] ?? '') : hostname(), 'time' => $time];
    $plan['moment'] = ['id' => "usb:$key:s:$state", 'name' => $state, 'time' => $time, 'ours' => false, 'kopia' => true, 'aside' => null, 'partner' => null,
                       'usb' => ['target' => $key, 'name' => $k['name'], 'unit' => $unit['dir'], 'state' => $state, 'seq' => $rec['seq']], 'parts' => []];
    array_push($plan['notes'], ...rsfRecordNotes($rec, (string) $k['name'], fn (string $p): bool => true, $suspect, $doubt));
    $user = rtrim((string) ($ctx['user'] ?? '/mnt/user'), '/');
    $host = "$user/" . BACKUP_OFFICE_SHARE . "/restore/{$k['tid']}-place-$stamp";
    if (!rsCleanPath($host)) {
        throw new Problem('unknown_target', ['target' => $host]);
    }
    $plan['target']['host'] = $host;
    $free = rsPickFolderCheck($plan, $ctx, $wake, $host);
    clearstatcache(true, $host);
    if (file_exists($host) || is_link($host)) {
        $plan['blockers'][] = ['key' => 'restore_exists', 'params' => ['path' => $host]];
    }
    $need = (int) $rec['bytes'];
    $plan['sizes'] = ['need' => $need, 'free' => $free, 'measuring' => false, 'what' => 'files'];
    if ($free !== null && $need > $free * 0.95) {
        $plan['blockers'][] = ['key' => 'restore_no_space', 'params' => ['need' => $need, 'free' => $free]];
    }
    $plan['steps'] = [
        ['do' => 'copy', 'from' => $st['path'], 'sources' => [$st['path']], 'to' => $host, 'dataset' => null, 'tops' => [$st['path']], 'within' => "$user/" . BACKUP_OFFICE_SHARE, 'foreign' => true],
        ['do' => 'files_place', 'host' => $host],
    ];
    $plan['after'][] = ['key' => 'after.usb_place', 'params' => ['path' => $host]];
    rsfUnitsNote($plan, $plan['moment']['usb'], [substr((string) $unit['dir'], strlen('Shares/'))], $user);
    return $plan;
}

/** The place's copy ended (ok, or with files it names): noted as his backup place from this target - a copy that failed notes nothing */
function rsfDoPlace(array &$j, array $s): array
{
    $host = (string) ($s['host'] ?? '');
    $copied = array_filter((array) $j['steps'], fn ($x) => ($x['do'] ?? '') === 'copy' && ($x['to'] ?? null) === $host && in_array($x['state'] ?? '', ['ok', 'warning'], true));
    if (!$copied || ($j['target']['place'] ?? null) !== true || !is_dir($host) || is_link($host)) {
        return rsFail('gone', ['path' => $host]);
    }
    rstPlaceNote($j, ['host' => $host]);
    return ['state' => 'ok'];
}

/** Why this server's own target can't be connected or taken over (again): its own still, another server's mark on its folder, or another server's folder */
function rsfTakenKey(array $disk, array $marker, array $own): string
{
    if ($disk['whose'] !== 'other_server') {
        return 'restore_target_own';
    }
    return ($own['mode'] ?? '') === 'files' && $marker['folder'] === (string) ($own['folder'] ?? '') ? 'restore_files_taken' : 'restore_files_taken_beside';
}

/**
 * «Take this disk over…» for a disk of plain files, with its question answered (`how`; without an answer nothing is
 * written): `replace` - this server replaces the one that wrote it: its folder goes on, and the old server's id goes into
 * the marker as `heir_of` (only that makes its states this server's: counted, thinned out by the retention) -, or `beside` -
 * another server: a folder of its own beside the old one, whose states are never this server's and never deleted by its
 * runs (one that is there and not empty is somebody's: the name with this server's id; that one taken too: refused). Then
 * targets.ini (its bytes kept for the way back), then the marker rewritten with this server's id: the old server's runs refuse
 * the disk from then on. His read-only connection of it goes. Nothing is copied, nothing deleted.
 */
function rsfAdopt(array $r): array
{
    $ctx = $GLOBALS['rs']['target_ctx'] ?? [];
    $file = $GLOBALS['rs']['targets_file'] ?? null;
    if (!boolField($r, 'confirm')) {
        throw new Problem('restore_target_adopt_confirm');
    }
    $how = textField($r, 'how');
    if (!in_array($how, ['replace', 'beside'], true)) {
        throw new Problem('restore_files_adopt_how');
    }
    if (!backupFilesWriter()) {
        throw new Problem('restore_target_mode');
    }
    $uuid = textField($r, 'disk');
    $disk = array_values(array_filter(targetLookDisks($ctx), fn ($d) => $d['fs_uuid'] === $uuid))[0] ?? throw new Problem('target_absent');
    $marker = $disk['marker'] ?? throw new Problem('target_adopt_no_marker');
    if ($marker['mode'] !== 'files' || $marker['folder'] === null) {
        throw new Problem('restore_target_mode');
    }
    $id = (string) $marker['id'];
    $me = targetServerId($ctx) ?? throw new Problem('target_no_server_id');
    $targets = backupReadTargets($file);
    $have = $targets[$id] ?? null;
    $own = $have !== null;
    if ($own) {
        if (!$have['ok'] || strcasecmp((string) ($have['fs_uuid'] ?? ''), $uuid) !== 0) {
            throw new Problem('target_adopt_id_taken');
        }
        // review M1: this server's own target whose marker names another server (a new USB stick here, or another server took it over -
        // the user's answer): taken (back) only as this server's, the server named its heir - its folder goes on, its states are this
        // server's, targets.ini stays as it is. Its marker must name the very folder targets.ini records
        if ($disk['whose'] !== 'other_server' || ($have['mode'] ?? '') !== 'files' || $marker['folder'] !== (string) ($have['folder'] ?? '')) {
            throw new Problem(rsfTakenKey($disk, $marker, $have), ['name' => $disk['label'], 'server' => (string) $marker['server_name'] ?: '?']);
        }
        if ($how !== 'replace') {
            throw new Problem('restore_files_own_beside', ['name' => (string) $have['name']]);
        }
    } else {
        if (count($targets) >= BACKUP_TARGETS_MAX) {
            throw new Problem('target_adopt_too_many', ['n' => BACKUP_TARGETS_MAX]);
        }
        foreach ($targets as $t) {
            if (strcasecmp((string) ($t['fs_uuid'] ?? ''), $uuid) === 0) {
                throw new Problem('target_adopt_id_taken');            // the disk is another target's here already
            }
        }
    }
    $name = $own ? (string) $have['name'] : (trim(optText($r, 'name')) ?: 'USB ' . $disk['label']);
    if (!$own && (!preg_match('/^[^\x00-\x1f\x7f]{1,60}$/uD', $name) || preg_match('/\s[;#]|^\s|\s$|"/', $name))) {
        throw new Problem('target_adopt_name');
    }
    if (backupLockHolder() !== null) {
        throw new Problem('restore_target_backup_busy');
    }
    rstDrop($id);
    if (isset($GLOBALS['rs']['target_open'][$id]) || (rsRunningJob() !== null && (rstJobUses("ro-$id") || rstJobUses($id)))) {
        throw new Problem('restore_target_busy', ['name' => $disk['label']]);
    }
    $old = (string) $marker['folder'];
    $mine = targetFolderName(hostname());
    $lock = targetBusyTake($id, $ctx) ?? throw new Problem('target_adopt_busy');
    $mounted = false;
    try {
        $mp = targetMountPoint($id, $ctx);
        // a reader's mount nobody holds any more: read/write anew - never detached lazily (round 5, review K2): someone outside the lock
        // still standing on it keeps it, and the take-over waits
        targetAdoptUnheld($id, $name, $ctx);
        $was = targetMountSource($mp, $ctx) !== null;
        $mount = targetMount($id, $uuid, false, $ctx);
        $mounted = !$was;
        $now = targetMarkerRead($mount);
        if (!targetMountSafe($mount, false, $ctx) || $now === null || $now['id'] !== $id || $now['mode'] !== 'files' || $now['folder'] !== $old || $now['server_id'] !== $marker['server_id']) {
            throw new Problem('target_adopt_no_marker');        // not the disk that was looked at, or not mounted as the office mounts one
        }
        // replaced: the old server's folder, a real one (or not made yet). Beside: never into a folder that holds something - the
        // same name proves nothing (Unraid's default is Tower), not the old server's and not that of one before it
        $folder = targetApart($mount, function () use ($mount, $how, $old, $mine, $me): string {
            clearstatcache();
            $top = @lstat($mount);
            foreach ($how === 'replace' ? [$old] : [$mine, substr($mine, 0, 58) . '-' . substr($me, 0, 4)] as $name) {
                $st = @lstat("$mount/$name");
                $real = $st !== false && $top !== false && ($st['mode'] & 0170000) === 0040000 && $st['dev'] === $top['dev'];
                $free = $st === false || ($real && is_array($l = @scandir("$mount/$name")) && count($l) === 2);
                if ($how === 'replace' ? $real || $st === false : $free && $name !== $old) {
                    return $name;
                }
            }
            return '';
        }, fn () => throw new Problem('restore_files_silent', ['name' => $disk['label']]));
        if (!preg_match(TARGET_FOLDER_RE, $folder)) {
            throw new Problem($how === 'replace' ? 'restore_files_marker' : 'restore_files_beside_taken', ['name' => $disk['label'], 'folder' => $mine]);
        }
        $heirs = $how === 'replace' ? array_merge(array_diff($now['heir_of'], [$now['server_id']]), [$now['server_id']]) : [];          // the one replaced last: last
        $ini = $file ?? backupTargetsFile();
        clearstatcache(true, $ini);
        $before = is_file($ini) && !is_link($ini) ? @file_get_contents($ini) : null;      // targets.ini as it was: the way back
        // 2.0.4: its folder goes on - with the retention it had here, else no run deletes a state until the user says one (the next run
        // deletes before it copies: 30 days would have become the default's 7). N1: only on a disk that was this server's all along -
        // another server that wrote there meanwhile may have kept its states far longer. So too for a target that never left
        // targets.ini and that another server had taken over; one whose own server only got a new USB stick keeps its numbers, unasked
        $keep = !$own && $how === 'replace' ? backupTargetKeepWas($now, (string) $disk['whose'], $uuid, $ctx) : null;
        $ask = $how === 'replace' && ($own ? !backupTargetUntouched($now, $uuid, $ctx) : $keep === null);
        if (!$own || $ask) {
            try {
                backupTargetKeepAsked($id, $uuid, $ctx, $ask);
            } catch (RuntimeException $e) {
                logLine("Mr. Restori: target $id - " . $e->getMessage() . ' - nothing taken over');
                throw new Problem('target_adopt_write', ['path' => "state/target-$id"]);
            }
        }
        if (!$own && !backupTargetSet($id, ['kind' => 'usb', 'mode' => 'files', 'name' => $name, 'fs_uuid' => $uuid, 'folder' => $folder, 'created' => date('Y-m-d\TH:i')] + ($keep ?? []), $file)) {
            throw new Problem('target_adopt_write', ['path' => 'targets.ini']);
        }
        try {
            targetMarkerWrite($id, $mount, null, $ctx, $folder, $heirs, $name);
            // both desks: this server's from now on, also before the next look or run (review F5); taken over now - the engine's next step
            // finds another server's token on it and knows why (review M2)
            targetMarkerWordWrite($id, 'mine', '', $ctx, time());
        } catch (Throwable $e) {
            if (!$own) {
                is_string($before) ? writeAtomic($ini, $before, 0600) : @unlink($ini);      // made by this very call: gone again
            }
            logLine("Mr. Restori: target $id - the marker could not be rewritten (" . ($e instanceof Problem ? $e->key : $e->getMessage()) . ') - targets.ini put back, nothing taken over');
            throw $e instanceof Problem ? $e : new Problem('target_adopt_marker');
        }
        logLine("Mr. Restori: target $id (plain files) - taken over from '" . ($marker['server_name'] !== '' ? $marker['server_name'] : '?') . "' as "
            . ($how === 'replace' ? "its replacement - the folder $folder goes on, its states are this server's" : "another server - a folder of its own, $folder, beside $old (never touched)")
            . ($own ? ' (this server\'s own target, its marker named that server)' : ''));
    } finally {
        if ($mounted) {
            targetUnmount($id, $ctx);
        }
        targetBusyFree($lock);
    }
    {
        // what his page knows of the disk: looked at anew (read-only) - his last look still says «another server's», and a disk taken over
        // from another server is known at once, its states listed (review K1: never an empty «States…» right after the take-over)
        try {
            rsfLook($id, true);
        } catch (Throwable $e) {
            logLine("Mr. Restori: target $id - its disk read again after the take-over: " . ($e instanceof Problem ? $e->key : $e->getMessage()));
        } finally {
            rsfReleaseAll();
        }
    }
    if (isset(rsfConnections()[$id])) {
        rsfChange(function (array &$c) use ($id): void {
            unset($c[$id]);
        });
        $list = rsfListFile("ro-$id");
        is_file($list) && !is_link($list) && @unlink($list);
    }
    rstChange(function (array &$s) use ($uuid): void {
        $s['found'] = array_values(array_filter($s['found'], fn ($f) => $f['fs_uuid'] !== $uuid));
    });
    return ['ok' => true, 'target' => $id, 'name' => $name, 'from' => (string) $marker['server_name'], 'how' => $how, 'folder' => $folder,
            'keep_ask' => backupTargetKeepAsked($id, $uuid, $ctx)];
}

// ===================================================================== an app, a stack or a VM in one go (USB piece F5)

/**
 * «Start here…» of an app (a template or a Compose stack) or a VM from one of its states on a disk of plain files (kind
 * `target_start`; concept usb-files §7.4). Everything is looked at and every conflict named here, before anything runs:
 *   1. its package first onto the server — <office's share>/restore/<disk>-start-<time>/<package folder>/.uso-backup, the
 *      shape the partner code knows — and everything after works from there (fitted there; read there days later by
 *      «Create the stack now»; a VM's XML kept there as *.original);
 *   2. per folder of it in the state a copy into /mnt/user/<share>/<folder>, only where nothing is (absent or empty) — the
 *      share must be here (never made), its disks awake (or the user's «wake»);
 *   3. a VM's disks by a map made here, old path → new path, by the folder each lies in on the disk (never by file name:
 *      two vdisk1.img in two shares are two disks); every disk of its XML is in the map, an ISO drive, or named here as not
 *      coming — then the VM is not defined (one whose name is defined here: refused). With the VM service off the plan has
 *      that one blocker and nothing else (2026-12-16): its disks alone would lie in the way of the real «Start here…»;
 *   4. an app's templates fitted like compose files (a path on a pool that isn't here → /mnt/user/<share>, else named);
 *   5. `files_start`: the VM defined or the template/stack put in place from the local package (rspStartVm() with the
 *      map, rspStartApp()). Nothing is started: no container, no VM. Dumps are named, not played.
 * What the state's record says (missed files, copied while in use, a loss nobody confirmed) is said before anything is
 * copied. Undo: the steps' own (the folders aside, the definition, the template).
 */
function rsfPlanStart(array $r, string $stamp): array
{
    $key = textField($r, 'usb');
    $dir = textField($r, 'unit');
    $state = textField($r, 'state');
    $wake = optBool($r, 'wake');
    $k = rsfCtx($key);
    $p = explode('/', $dir);
    $kind = ['Apps' => 'app', 'VMs' => 'vm'][$p[0]] ?? null;
    if ($kind === null || count($p) !== 2 || !rsfUnitName($p[1]) || !rsfStateName($state)) {
        throw new Problem('unknown_target', ['target' => "$key $dir $state"]);
    }
    $pf = $p[1];
    $settings = $GLOBALS['rs']['settings'] ?? backupReadSettings(BACKUP_DATA_DIR . '/settings.ini');
    $ctx = $GLOBALS['rs']['ctx'] ?? rsContext($settings);
    $user = rtrim((string) ($ctx['user'] ?? '/mnt/user'), '/');
    $plan = rsPlanBase('target_start', "$pf ← {$k['name']}", ['usb' => $key, 'unit' => $dir, 'state' => $state, 'wake' => $wake, 'target' => $key,
        'target_name' => (string) $k['name'], $kind => $pf, 'name' => $pf]);
    $plan['method'] = 'folder';
    $plan['options'] = ['kind' => $kind, 'asleep' => [], 'woken' => [], 'parts' => [], 'disks' => [], 'templates' => []];
    $states = $kind !== 'vm' ? [] : (array_key_exists('vm_states', $GLOBALS['rs'] ?? []) ? $GLOBALS['rs']['vm_states'] : rsVmStates());
    if (!is_array($states)) {
        $plan['blockers'][] = ['key' => 'restore_vm_service_off', 'params' => []];
        return $plan;
    }
    try {
        $st = rsfStateOpen($key, $dir, $state, $wake);
    } catch (Problem $e) {
        $plan['blockers'][] = ['key' => $e->key, 'params' => $e->params + ['name' => (string) $k['name']]];
        $plan['options']['asleep'] = $e->key === 'restore_files_asleep' ? [(string) $k['name']] : [];
        return $plan;
    }
    $rec = $st['record'];
    $top = $st['path'];
    [$suspect, $doubt] = rsfListFlags($k, $dir, $state);
    $time = $rec['source_time'] ?: $rec['finished'];
    $plan['moment'] = ['id' => "usb:$key:$dir:$state", 'name' => $state, 'time' => $time, 'ours' => false, 'kopia' => true, 'aside' => null, 'partner' => null,
                       'usb' => ['target' => $key, 'name' => $k['name'], 'unit' => $dir, 'state' => $state, 'seq' => $rec['seq']], 'parts' => []];
    // what the record says of this state - a part copied while it ran, files it could not read: before anything is copied
    array_push($plan['notes'], ...rsfRecordNotes($rec, (string) $k['name'], fn (string $x): bool => true, $suspect, $doubt));
    // its package: the one part in the backup place's shape (the engine: <place>/<backup|unraid-backup>/<apps|vms>/<folder>). Its folder need not be called
    // like the unit's: of two names that come out the same («Win 11», «Win_11») the place and the disk each give the suffix to their own second one
    $pkgRe = '#^[^/]+/(' . preg_quote(BACKUP_DESK_DIR, '#') . '|unraid-backup)/' . $kind . 's/[^/]+$#D';
    $pkgParts = array_values(array_filter($rec['parts'], fn ($x) => preg_match($pkgRe, $x) === 1));
    $parts = array_values(array_filter($rec['parts'], fn ($x) => preg_match($pkgRe, $x) !== 1));
    if (count($pkgParts) !== 1) {
        $plan['blockers'][] = ['key' => 'restore_files_start_no_package', 'params' => ['name' => $pf, 'disk' => (string) $k['name']]];
        return $plan;
    }
    $pkgPart = $pkgParts[0];
    // a folder that lies in another of its folders comes with that one
    $copy = array_values(array_filter($parts, fn ($x) => !array_filter($parts, fn ($y) => $y !== $x && under($x, $y))));
    $read = rsfRead($top, fn (): array => rsfStartLook($top, $pkgPart, $copy, $kind, array_column($rec['missed'], 'path')));
    if ($read['package'] === null) {
        $plan['blockers'][] = ['key' => 'restore_files_start_no_package', 'params' => ['name' => $pf, 'disk' => (string) $k['name']]];
        return $plan;
    }
    // review F5b: a link anywhere in its package (compose/, tpm/<uuid>, …) - set up through it, a folder of this server would be read or written
    if ($read['link'] !== null) {
        $plan['blockers'][] = ['key' => 'restore_files_start_link', 'params' => ['name' => $pf, 'disk' => (string) $k['name'], 'path' => $read['link']]];
        return $plan;
    }
    // review F2: a file too big to be fitted whole - said before anything is copied
    if ($read['big'] !== null) {
        $plan['blockers'][] = ['key' => 'restore_files_start_too_big', 'params' => ['name' => $pf, 'path' => $read['big']]];
    }
    // sizes as every plan from such a disk measures them (rsfSizeOf(): walked within its limits, else the state's whole size)
    $read['package']['bytes'] = (int) (rsfSizeOf("$top/$pkgPart")['bytes'] ?? $rec['bytes']);
    foreach ($read['parts'] as $part => $x) {
        $read['parts'][$part]['bytes'] = $x['dir'] ? (int) (rsfSizeOf("$top/$part")['bytes'] ?? $rec['bytes']) : null;
    }
    $m = $read['package']['manifest'];
    $name = rsStr($m['name'] ?? '') ?: $pf;
    $plan['target']['name'] = $name;
    $plan['what'] = "$name ← {$k['name']}";
    // 1. the package into the restore folder
    $folder = "$user/" . BACKUP_OFFICE_SHARE . "/restore/{$k['tid']}-start-$stamp/$pf";
    $pkgTo = "$folder/" . RSP_INSIDE;
    if (!rsCleanPath($pkgTo)) {
        throw new Problem('unknown_target', ['target' => $pkgTo]);
    }
    $plan['target']['package'] = $folder;
    $officeFree = rsPickFolderCheck($plan, $ctx, $wake, $pkgTo);
    clearstatcache(true, dirname($folder));
    if (file_exists(dirname($folder)) || is_link(dirname($folder))) {
        $plan['blockers'][] = ['key' => 'restore_exists', 'params' => ['path' => dirname($folder)]];
    }
    $need = [BACKUP_OFFICE_SHARE => (int) $read['package']['bytes']];
    $steps = [['do' => 'copy', 'from' => "$top/$pkgPart", 'sources' => ["$top/$pkgPart"], 'to' => $pkgTo, 'dataset' => null, 'tops' => [$top],
               'within' => "$user/" . BACKUP_OFFICE_SHARE, 'foreign' => true]];
    // 2. its folders, each into its own place where nothing is
    $dests = [];
    $guard = rsGuardPaths();
    // review F1: the backup place itself, wherever it lies (settings.ini's dumps_share: in another share <share>/unraid-backup), and the
    // places fetched from a target (his notes) - at, in or above them nothing from a disk goes either
    foreach (array_merge([backupDumpsPath((string) (rsPlaceShare($settings)['share'] ?? ''))], array_column(rstRead()['places'], 'top')) as $place) {
        if (is_string($place) && str_starts_with($place, '/')) {
            $guard[rsGuardKey($place)] ??= rtrim($place, '/');
        }
    }
    foreach ($copy as $part) {
        [$share] = explode('/', $part, 2);
        $to = "$user/$part";
        $row = ['part' => $part, 'to' => $to, 'here' => 'comes', 'bytes' => $read['parts'][$part]['bytes'] ?? null];
        if (!rsCleanPath($to)) {
            throw new Problem('unknown_target', ['target' => $to]);
        }
        // review M2: the record names the folders - another server's word. Never at, in or above the office's own folders (its data folder,
        // the engine's: rsGuardPaths(), as every planner of his), nor anywhere in the office's share (the backup place, the restore folder):
        // what lay there would be read as the office's own later. A VM's disks lie in these folders: they are held back with them
        $office = rsGuardHit($to, $guard) ?? rsGuardHit("/mnt/user/$part", $guard) ?? ($share === BACKUP_OFFICE_SHARE ? '/mnt/user/' . BACKUP_OFFICE_SHARE : null);
        if ($office !== null) {
            $plan['blockers'][] = ['key' => 'restore_files_start_office', 'params' => ['path' => "/mnt/user/$part", 'office' => $office, 'name' => $pf]];
            $plan['options']['parts'][] = ['here' => 'taken'] + $row;
            continue;
        }
        if (!($read['parts'][$part]['dir'] ?? false)) {
            $plan['blockers'][] = ['key' => 'restore_files_state', 'params' => ['unit' => $dir, 'state' => $state]];
            continue;
        }
        if (!rsfShareReady($plan, $ctx, $wake, $share)) {
            $plan['options']['parts'][] = ['here' => 'share'] + $row;
            continue;
        }
        $link = rsLinkOnWay($to, "$user/$share");
        $now = $link === null ? rspFolderState($to) : 'data';
        if ($link !== null) {
            $plan['blockers'][] = ['key' => 'restore_path_link', 'params' => ['path' => $to, 'link' => $link]];
        } elseif ($now === 'data') {
            $plan['blockers'][] = ['key' => 'restore_partner_start_exists', 'params' => ['path' => $to]];
        } elseif ($now === 'empty') {
            $plan['notes'][] = ['key' => 'note.partner_start_empty', 'params' => ['path' => $to]];
        }
        $row['here'] = $link !== null || $now === 'data' ? 'taken' : 'comes';
        $plan['options']['parts'][] = $row;
        $dests[] = $to;
        $need[$share] = ($need[$share] ?? 0) + (int) ($row['bytes'] ?? 0);
        $steps[] = ['do' => 'copy', 'from' => "$top/$part", 'sources' => ["$top/$part"], 'to' => $to, 'dataset' => null, 'into_empty' => true, 'replaces' => true,
                    'putback_to' => "$to.putback-{T}", 'tops' => [$top], 'within' => "$user/$share", 'foreign' => true];
        $plan['aside'][] = ['what' => 'started', 'from' => "{$k['name']}: $part", 'to' => $to];
    }
    // 3./4. what it is set up from
    $start = ['do' => 'files_start', 'kind' => $kind, 'name' => $name, 'to' => $folder, 'libvirt' => rspLibvirt(), 'templates' => rspTemplates()];
    // the server the disk's backups come from, when it is known here (another server's disk, connected for restore)
    $server = $k['ro'] ? (string) (rsfConnections()[$k['tid']]['server_name'] ?? '') : '';
    $kind === 'vm' ? rsfStartVmPlan($plan, $start, $read, $rec, $parts, $user, $states, $ctx)
        : rsfStartAppPlan($plan, $start, $read, array_map(fn ($d) => '/mnt/user' . substr($d, strlen($user)), $dests), $ctx, $server);
    $steps[] = $start;
    $plan['steps'] = $steps;
    $plan['target']['one'] = ['kind' => $kind, 'name' => $name, 'to' => $dests[0] ?? $folder];
    // the room, per share where it lands (sizes from the state's walk; its record's whole size where it could not be walked)
    $space = [];
    foreach ($need as $share => $bytes) {
        $free = $share === BACKUP_OFFICE_SHARE ? $officeFree : rsShareSpace((string) $share, $ctx)['free'];
        $space[] = ['share' => (string) $share, 'need' => $bytes, 'free' => $free];
        if ($free !== null && $bytes > $free * 0.95) {
            $plan['blockers'][] = ['key' => 'restore_no_space', 'params' => ['need' => $bytes, 'free' => $free]];
        }
    }
    $plan['options']['space'] = $space;
    $plan['sizes'] = ['need' => array_sum($need), 'free' => $officeFree, 'measuring' => false, 'what' => 'files'];
    $plan['notes'][] = ['key' => 'note.usb_start', 'params' => ['name' => $name, 'path' => $pkgTo, 'n' => count($dests)]];
    $plan['notes'][] = ['key' => 'note.usb_start_foreign', 'params' => ['name' => (string) $k['name']], 'warn' => true];
    $plan['after'][] = ['key' => 'after.usb_start_package', 'params' => ['path' => $pkgTo]];
    $plan['downtime'] = 0;
    return $plan;
}

/**
 * Its package and folders in a state, looked at on the disk (inside rsfRead(): a disk that falls silent is given up): the
 * package's manifest (exactly a plain file, its kind), an app's templates, a stack's compose files, its dumps, a VM's XML -
 * each a plain file of at most 1 MiB (the XML 4 MiB), never through a link -, and per folder whether it is a real folder
 * there and how much it holds. `package` null: not a package of this kind. `link`: the first link in the package (its part's path), `sizes`: each
 * disk file's size there (what must arrive). `package.spare`: its dumps are only the spare (rsDumpsSpare()).
 *
 * @param list<string> $parts
 * @param list<string> $missed what the backup couldn't read of it
 * @return array{package: ?array, parts: array<string, array{dir: bool, bytes: ?int}>, files: array<string, bool>, sizes: array<string, ?int>, link: ?string}
 */
function rsfStartLook(string $top, string $pkgPart, array $parts, string $kind, array $missed = []): array
{
    $out = ['package' => null, 'parts' => [], 'files' => [], 'sizes' => [], 'link' => null, 'big' => null];
    $st = @lstat($top);
    if ($st === false) {
        return $out;
    }
    $dev = (int) $st['dev'];
    $real = fn (string $p): bool => !rsLinkBelow($top, $p) && rsfRealDir($p, $dev);
    foreach ($parts as $part) {
        $ok = $real("$top/$part");
        $out['parts'][$part] = ['dir' => $ok, 'bytes' => null];
    }
    $pkg = "$top/$pkgPart";
    $text = $real($pkg) ? rsfPlainText("$pkg/manifest.json", $dev) : null;
    $m = $text === null ? null : json_decode($text, true, 32);
    if (!is_array($m) || ($m['kind'] ?? null) !== $kind) {
        return $out;
    }
    $file = fn (string $f, int $max = RSF_RECORD_MAX): ?string => (($t = rsfPlainText("$pkg/$f", $dev)) !== null && strlen($t) <= $max) ? $t : null;
    $templates = $compose = $dumps = [];
    foreach ($kind === 'app' ? (glob("$pkg/my-*.xml") ?: []) : [] as $t) {
        $b = basename($t);
        if (preg_match('/^my-[A-Za-z0-9_.-]+\.xml$/D', $b) && ($x = $file($b)) !== null) {
            $templates[$b] = $x;
        }
    }
    if ($kind === 'app' && $real("$pkg/compose")) {
        foreach (glob("$pkg/compose/{,.}*", GLOB_BRACE) ?: [] as $f) {
            $b = basename($f);
            if (preg_match('/^[A-Za-z0-9_.-]+$/D', $b) && preg_match('/(\.ya?ml|^\.env)$/', $b) && ($x = $file("compose/$b")) !== null) {
                $compose[$b] = $x;
            }
        }
    }
    foreach ($real("$pkg/db") ? (glob("$pkg/db/*") ?: []) : [] as $f) {
        if (is_file($f) && !is_link($f)) {
            $dumps[] = basename($f);
        }
    }
    $xmlName = rsStr($m['xml'] ?? '');
    $xml = $kind === 'vm' && $xmlName !== '' && !str_contains($xmlName, '/') ? $file($xmlName, 4 << 20) : null;
    $out['package'] = ['manifest' => $m, 'templates' => $templates, 'compose' => $compose, 'dumps' => $dumps, 'xml' => $xml, 'bytes' => 0,
        'spare' => $kind === 'app' && rsDumpsSpare($m, $dumps, $parts, $missed, fn (string $rel): bool => $real("$top/$rel") && array_diff(@scandir("$top/$rel") ?: [], ['.', '..']) !== [])];
    $link = rspHasLink($pkg);
    $out['link'] = $link === null ? null : $pkgPart . substr($link, strlen($pkg));
    // review K3/F2: a template, or any file of compose/ its project gets, bigger than a file is ever read whole - said in the plan (rsfDoStart() refuses it too)
    if ($kind === 'app') {
        $out['big'] = rsfFitTooBig($pkg, RSF_FIT_TEMPLATES) ?? ($real("$pkg/compose") ? rsfFitTooBig("$pkg/compose", RSF_COMPOSE_TAKEN) : null);
        $out['big'] = $out['big'] === null ? null : substr($out['big'], strlen($pkg) + 1);
    }
    // a VM's disks: which of the files its XML names lie in the state (a plain file, no link on the way)
    foreach ($xml !== null ? rsfXmlDisks($xml) : [] as $d) {
        $rel = rsfDiskRel($d['path']);
        if ($rel !== null) {
            $f = "$top/$rel";
            clearstatcache(true, $f);
            $l = @lstat($f);
            $out['files'][$rel] = !rsLinkBelow($top, dirname($f)) && $l !== false && ($l['mode'] & 0170000) === 0100000 && (int) $l['dev'] === $dev;
            $out['sizes'][$rel] = $out['files'][$rel] ? (int) $l['size'] : null;
        }
    }
    return $out;
}

/**
 * The disks of a VM's XML, in order: {device, path} - every <disk> with a source file or device ('' none: an empty drive)
 *
 * @return list<array{device: string, path: string}>
 */
function rsfXmlDisks(string $xml): array
{
    $doc = new DOMDocument();
    if (trim($xml) === '' || !@$doc->loadXML($xml, LIBXML_NONET) || $doc->documentElement?->localName !== 'domain') {
        return [];
    }
    $out = [];
    foreach ((new DOMXPath($doc))->query('/domain/devices/disk') ?: [] as $d) {
        if (!$d instanceof DOMElement) {
            continue;
        }
        $path = '';
        foreach ($d->getElementsByTagName('source') as $s) {
            $path = $s->getAttribute('file') !== '' ? $s->getAttribute('file') : $s->getAttribute('dev');
            break;
        }
        $out[] = ['device' => $d->getAttribute('device') ?: 'disk', 'path' => $path];
    }
    return $out;
}

/** /mnt/<anything>/<share>/<path> → <share>/<path> (where it lies in a state); anything else null */
function rsfDiskRel(string $path): ?string
{
    return preg_match('#^/mnt/[^/]+/(.+)$#D', $path, $m) && rsfRel($m[1]) ? $m[1] : null;
}

/**
 * A VM's part of the plan: the map of its disks (old path in the XML → its new path: by the folder of the state it lies in),
 * each disk named, the definition only when every disk comes (or is an ISO drive), its XML passes rspXmlForeign() with the
 * new paths and no VM of its name is here (that one: refused). $states: the VMs here (rsVmStates(), the service is on).
 */
function rsfStartVmPlan(array &$plan, array &$start, array $read, array $rec, array $parts, string $user, array $states, array $ctx = []): void
{
    $name = (string) $start['name'];
    $xml = $read['package']['xml'];
    $pkgShown = "{$start['to']}/" . RSP_INSIDE;
    if (isset($states[$name])) {
        $plan['blockers'][] = ['key' => 'restore_partner_one_vm_defined', 'params' => ['name' => $name]];
    }
    $missed = array_column($rec['missed'], 'dir', 'path');
    $map = $sizes = [];
    $why = null;
    $disks = [];
    foreach ($xml === null ? [] : rsfXmlDisks($xml) as $d) {
        $rel = rsfDiskRel($d['path']);
        $in = null;
        foreach ($rel === null ? [] : $parts as $x) {
            $in = ($rel === $x || under($rel, $x)) && ($in === null || strlen($x) > strlen($in)) ? $x : $in;
        }
        $isMissed = $rel !== null && array_filter(array_keys($missed), fn ($mp) => $mp === $rel || ($missed[$mp] && under($rel, (string) $mp)));
        $row = ['device' => $d['device'], 'from' => $d['path'], 'to' => null, 'here' => 'comes'];
        if ($d['device'] === 'cdrom' || $d['path'] === '') {
            $here = $d['path'] === '' ? null : rsfIsoHere($d['path'], $ctx);
            $row['here'] = $d['path'] === '' ? 'empty' : ($here === null ? 'iso_unchecked' : ($here ? 'iso' : 'iso_missing'));
            if ($row['here'] === 'iso_missing' || $row['here'] === 'iso_unchecked') {
                $plan['notes'][] = ['key' => $row['here'] === 'iso_missing' ? 'note.usb_start_iso' : 'note.usb_start_iso_unchecked', 'params' => ['name' => $name, 'path' => $d['path']], 'warn' => true];
            }
        } elseif ($in === null || !($read['files'][$rel] ?? false)) {
            $row['here'] = 'not';
            $why ??= ['start_vm_disk_outside', $d['path']];
        } elseif ($isMissed) {
            $row['here'] = 'missed';
            $why ??= ['usb_start_vm_missed', $d['path']];
        } else {
            $row['to'] = "$user/$rel";
            $map[$d['path']] = $row['to'];
            $sizes[$row['to']] = $read['sizes'][$rel] ?? null;
        }
        $disks[] = $row;
    }
    $plan['options']['disks'] = $disks;
    // review F5b: two disks at one path in their share (/mnt/user/x and /mnt/disk1/x on the old server) - here one file; the USB disk holds only
    // the one its share showed. Never one file for two disks
    foreach (array_count_values($map) as $to => $n) {
        if ($n > 1) {
            $plan['blockers'][] = ['key' => 'restore_files_start_disk_twice', 'params' => ['name' => $name, 'path' => (string) $to,
                'disks' => implode(', ', array_keys(array_filter($map, fn ($x) => $x === $to)))]];
        }
    }
    $notes = [];
    if ($xml === null) {
        $why = ['start_no_package', ''];
    } elseif ($why === null) {
        // the XML as the job will hand it to libvirt: mapped, and passing the same check against the new paths
        [$mapped, , $out] = rsfMapXml($xml, $map);
        $refuse = $mapped === null ? ['note' => 'vm_foreign_path', 'params' => ['path' => (string) $out]] : rspXmlForeign($mapped, $name, rsfMapRoots($map))[2];
        if ($refuse !== null) {
            $why = ['usb_start_vm_xml', (string) ($refuse['params']['path'] ?? $refuse['params']['other'] ?? '')];
        }
    }
    if ($why !== null) {
        $notes[] = ['key' => match ($why[0]) {
            'usb_start_vm_missed' => 'note.usb_start_vm_missed', 'usb_start_vm_xml' => 'note.usb_start_vm_xml', 'start_no_package' => 'note.usb_start_vm_no_xml',
            default => 'note.usb_start_vm_disk'}, 'params' => ['name' => $name, 'disk' => $why[1], 'path' => $pkgShown], 'warn' => true];
    }
    if ($map) {
        $plan['notes'][] = ['key' => 'note.usb_start_map', 'params' => ['n' => count($map), 'names' => rsNamesSome(array_map(fn ($f, $t) => "$f → $t", array_keys($map), $map))]];
    }
    array_push($plan['notes'], ...$notes);
    // UEFI variables and TPM state are put only where nothing is: one that is here stays, and the VM uses it
    $pkg = rsVmPackage($read['package']['manifest'], basename((string) $start['to']), '/nonexistent');
    $lv = (string) $start['libvirt'];
    $kept = array_filter($pkg['nvram'], fn ($n) => file_exists("$lv/qemu/nvram/$n"));
    if ($kept || ($pkg['uuid'] !== '' && file_exists("$lv/qemu/swtpm/tpm-states/{$pkg['uuid']}"))) {
        $plan['notes'][] = ['key' => 'note.usb_start_vm_kept', 'params' => ['name' => $name], 'warn' => true];
    }
    $start += ['define' => $why === null, 'define_why' => $why[0] ?? null, 'define_disk' => $why[1] ?? '', 'map' => $map, 'sizes' => $sizes];
    $plan['after'][] = $why === null ? ['key' => 'after.usb_start_vm', 'params' => ['name' => $name]]
        : ['key' => 'after.usb_start_vm_by_hand', 'params' => ['name' => $name, 'path' => $pkgShown]];
}

/**
 * Review K1: is the ISO a VM's XML names (another server's word) here? Looked at only as a clean path below /mnt/<share or disk or
 * pool>/ of this server - never a URL (a stream wrapper would reach out), never anywhere else on the server - and only when no
 * disk it may lie on sleeps (a share's: all its disks and pools). null: not looked at («not checked»).
 */
function rsfIsoHere(string $path, array $ctx): ?bool
{
    if (!rsCleanPath($path) || !preg_match('#^/mnt/([A-Za-z0-9._-]+)/([^/]+)/.#D', $path, $m) || in_array($m[1], ['disks', 'remotes', 'addons', 'rootshare', 'user0'], true)) {
        return null;
    }
    $asleep = (array) ($ctx['asleep'] ?? []);
    $ctx += ['fs' => [], 'settings' => [], 'cfg' => []];
    $shares = $m[1] === 'user' ? rspSharesHere() : null;
    if (is_array($shares) && !isset($shares[$m[2]])) {
        return false;                   // a share this server doesn't have (Unraid's list): not here, without a look
    }
    $bases = $m[1] === 'user' ? rsShareBases($m[2], $ctx) : [$m[1]];
    if ($bases === []) {
        return null;                    // a share whose parts aren't known here: through /mnt/user it could touch every disk
    }
    foreach ($bases as $base) {
        if (baseAsleep((string) $base, $asleep)) {
            return null;
        }
    }
    clearstatcache(true, $path);
    return file_exists($path);
}

/**
 * An app's part of the plan: its templates fitted as the job will fit them (a path on a pool that isn't here → the share's
 * /mnt/user path; a share that isn't here: named), a template of that name here (it stays: named), its stack - the Compose
 * Manager missing (the files wait in the package: «Create the stack now» later) or a project of its name here (it stays) -,
 * its dumps (named: played by the database's own restore).
 *
 * @param list<string> $dests where its folders go, as /mnt/user/<share>/… (what a template or compose file names)
 */
function rsfStartAppPlan(array &$plan, array &$start, array $read, array $dests, array $ctx, string $server = ''): void
{
    $pk = $read['package'];
    $name = (string) $plan['target']['name'];
    [$poolHere, $shareHere, $onPool] = rsfHere($ctx['shares_ini'] ?? null, $ctx['mnt'] ?? null);
    $pathHere = fn (string $x): bool => file_exists($x) || (bool) array_filter($dests, fn ($d) => under($x, $d) || $x === $d);
    $tpl = rspTemplates();
    $mapped = $missing = $there = $fixed = $fixedStack = [];
    foreach ($pk['templates'] as $f => $text) {
        [, $mp, $ms] = rsfFitText((string) $text, $poolHere, $shareHere, $onPool);
        clearstatcache(true, "$tpl/$f");
        $here = file_exists("$tpl/$f") || is_link("$tpl/$f");
        $plan['options']['templates'][] = ['file' => (string) $f, 'mapped' => $mp, 'missing' => $ms, 'there' => $here];
        array_push($mapped, ...array_map(fn ($x) => "{$x[0]} → {$x[1]}", $mp));
        array_push($missing, ...$ms);
        if ($here) {
            $there[] = (string) $f;
        } else {
            array_push($fixed, ...rsFixedIps((string) $text, 'template', $name));       // the one put in place: its fixed address said
        }
    }
    foreach ($pk['compose'] as $f => $text) {
        if (preg_match('/\.ya?ml$/', (string) $f)) {
            array_push($fixedStack, ...rsFixedIps((string) $text, 'compose', $name));
        }
        [$out, $mp, $ms] = rsfFitPool((string) $text, $poolHere, $shareHere, $onPool);
        [, $mp2, $ms2] = rspFitCompose($out, $poolHere, $shareHere, $pathHere);
        array_push($mapped, ...array_map(fn ($x) => "{$x[0]} → {$x[1]}", [...$mp, ...$mp2]));
        array_push($missing, ...$ms, ...$ms2);
    }
    $mapped = array_values(array_unique($mapped));
    $missing = array_values(array_unique($missing));
    if ($mapped) {
        $plan['notes'][] = ['key' => 'note.usb_start_mapped', 'params' => ['n' => count($mapped), 'names' => rsNamesSome($mapped)]];
    }
    if ($missing) {
        $plan['notes'][] = ['key' => 'note.usb_start_missing', 'params' => ['n' => count($missing), 'paths' => rsNamesSome($missing)], 'warn' => true];
    }
    if ($there) {
        $plan['notes'][] = ['key' => 'note.usb_start_template_there', 'params' => ['n' => count($there), 'names' => rsNamesSome($there)], 'warn' => true];
    }
    $m = $pk['manifest'];
    if (($m['type'] ?? '') === 'compose') {
        $c = is_array($m['compose'] ?? null) ? $m['compose'] : [];
        $project = rsStr($c['manager_dir'] ?? '') ?: (rsStr($c['project'] ?? '') ?: $name);
        $root = (string) ($GLOBALS['rs']['compose_root'] ?? rsComposeRoot());
        if (!rspComposeHere()) {
            $plan['notes'][] = ['key' => 'note.usb_start_no_manager', 'params' => ['name' => $project], 'warn' => true];
        } elseif (file_exists("$root/$project") || is_link("$root/$project")) {
            $plan['notes'][] = ['key' => 'note.usb_start_stack_there', 'params' => ['name' => $project], 'warn' => true];
            $fixedStack = [];           // the project here stays: nothing of the copy's comes into use
        }
        array_push($fixed, ...$fixedStack);
    }
    array_push($plan['notes'], ...rsFixedIpNotes($fixed, $server));
    if ($pk['dumps']) {
        $start['dumps_spare'] = $pk['spare'];
        $plan['after'][] = ['key' => $start['dumps_spare'] ? 'after.usb_start_dumps_spare' : 'after.usb_start_dumps', 'params' => ['n' => count($pk['dumps']), 'names' => rsNamesSome($pk['dumps'])]];
    }
    // how it gets into Docker: its own way only (both stood there for every app)
    $plan['after'][] = ['key' => ($m['type'] ?? '') === 'compose' ? (rspComposeHere() ? 'after.usb_start_stack' : 'after.usb_start_stack_later')
        : ($pk['templates'] ? 'after.usb_start_app' : 'after.usb_start_bare'), 'params' => ['name' => $name]];
}

/**
 * Whether a pool and a share are here - as rspStartStack() asks it ($GLOBALS['rs']['pool_here'] for the tests; $shares: the
 * plan's list of shares, else Unraid's now) - and whether a share lies on a pool here ($mnt: where pools and disks are mounted):
 * [poolHere, shareHere, onPool(pool, share)]
 */
function rsfHere(?array $shares = null, ?string $mnt = null): array
{
    $poolHere = $GLOBALS['rs']['pool_here'] ?? fn (string $p): bool => is_dir("/mnt/$p");
    $shares ??= rspSharesHere();
    $mnt = rtrim($mnt ?? (string) ($GLOBALS['rs']['ctx']['mnt'] ?? '/mnt'), '/');
    return [$poolHere, fn (string $sh): bool => is_array($shares) ? isset($shares[$sh]) : is_dir("/mnt/user/$sh"),
            fn (string $pool, string $sh): bool => is_dir("$mnt/$pool/$sh") && !is_link("$mnt/$pool/$sh")];
}

/**
 * Review F5b (4): /mnt/<pool>/<share>/… on a pool that IS here, where that share does not lie on it here - the folder comes to the share
 * (wherever Unraid keeps it), so that path would be an empty folder: fitted to /mnt/user/<share>/… like a missing pool when the share is
 * here, else named. A pool that isn't here is rspFitCompose()'s. [text, mapped [[from, to]], missing [path]]
 */
function rsfFitPool(string $text, callable $poolHere, callable $shareHere, callable $onPool): array
{
    $mapped = $missing = [];
    $out = preg_replace_callback('#/mnt/([A-Za-z0-9_.-]+)/([A-Za-z0-9_.@ -]*[A-Za-z0-9_.@-])#', function (array $m) use ($poolHere, $shareHere, $onPool, &$mapped, &$missing): string {
        [$all, $pool, $share] = $m;
        if (in_array($pool, ['user', 'user0', 'disks', 'remotes', 'addons', 'rootshare'], true) || !$poolHere($pool) || $onPool($pool, $share)) {
            return $all;
        }
        if ($shareHere($share)) {
            $mapped["/mnt/$pool/$share"] = "/mnt/user/$share";
            return "/mnt/user/$share";
        }
        $missing[$all] = true;
        return $all;
    }, $text);
    return [(string) $out, array_map(fn ($f, $t) => [$f, $t], array_keys($mapped), $mapped), array_keys($missing)];
}

/**
 * A template's text fitted like a compose file (rspFitCompose(): /mnt/<pool>/<share> on a pool that isn't here → /mnt/user/<share>
 * when the share is here, else named; with $onPool also on a pool that is here without that share: rsfFitPool()), and every
 * /mnt/user/<share> of a share that isn't here named: Docker would make that folder in RAM and the app would start empty.
 * [text, mapped [[from, to]], missing [path]]
 */
function rsfFitText(string $text, callable $poolHere, callable $shareHere, ?callable $onPool = null): array
{
    [$out, $mapped, $missing] = rspFitCompose($text, $poolHere, $shareHere, fn (string $p): bool => true);
    if ($onPool !== null) {
        [$out, $mp, $ms] = rsfFitPool($out, $poolHere, $shareHere, $onPool);
        array_push($mapped, ...$mp);
        array_push($missing, ...$ms);
    }
    preg_match_all('#/mnt/user0?/([A-Za-z0-9_.@ -]*[A-Za-z0-9_.@-])#', $out, $mm);
    foreach (array_unique($mm[1]) as $sh) {
        if (!$shareHere($sh)) {
            $missing[] = "/mnt/user/$sh";
        }
    }
    return [$out, $mapped, array_values(array_unique($missing))];
}

/**
 * The share a folder goes into: there (never made: said), its disks awake (or woken on the user's «wake»). False: a blocker said.
 */
function rsfShareReady(array &$plan, array &$ctx, bool $wake, string $share): bool
{
    $now = rsShareNow($share, $ctx);
    if ($now['state'] === 'missing') {
        $b = ['key' => 'restore_partner_share_needed', 'params' => ['share' => $share]];
        in_array($b, $plan['blockers'], true) || $plan['blockers'][] = $b;
        return false;
    }
    $sleeping = array_values(array_filter(array_map('strval', rsShareBases($share, $ctx)), fn ($b) => baseAsleep($b, $ctx['asleep'] ?? [])));
    if ($sleeping && $wake) {
        $woke = rsWake($sleeping, $ctx);
        $plan['options']['woken'] = array_values(array_unique(array_merge($plan['options']['woken'] ?? [], $woke['woken'])));
        $sleeping = $woke['failed'];
    }
    if ($sleeping) {
        $plan['options']['asleep'] = array_values(array_unique(array_merge($plan['options']['asleep'] ?? [], $sleeping)));
        $plan['blockers'][] = ['key' => $wake ? 'restore_wake_failed' : 'restore_asleep', 'params' => ['base' => implode(', ', $sleeping)]];
        return false;
    }
    return true;
}

/**
 * A VM's XML with its disks pointed by the map (old path → new path): every <disk> whose source is a key gets its value;
 * one with another source that isn't an ISO drive (or an empty one) is refused - nothing is guessed by a file's name.
 * [xml, how many changed, null] or [null, 0, the path that is not in the map]
 *
 * @param array<string, string> $map
 * @return array{0: ?string, 1: int, 2: ?string}
 */
function rsfMapXml(string $xml, array $map): array
{
    $doc = new DOMDocument();
    $doc->preserveWhiteSpace = true;
    if (trim($xml) === '' || !@$doc->loadXML($xml, LIBXML_NONET) || $doc->documentElement?->localName !== 'domain') {
        return [null, 0, ''];
    }
    $n = 0;
    foreach ((new DOMXPath($doc))->query('/domain/devices/disk') ?: [] as $d) {
        if (!$d instanceof DOMElement) {
            continue;
        }
        foreach ($d->getElementsByTagName('source') as $s) {
            foreach (['file', 'dev'] as $a) {
                $v = $s->getAttribute($a);
                if ($v === '') {
                    continue;
                }
                if (isset($map[$v])) {
                    $s->setAttribute($a, $map[$v]);
                    $n++;
                } elseif ($d->getAttribute('device') !== 'cdrom') {
                    return [null, 0, $v];
                }
            }
        }
    }
    return [(string) $doc->saveXML($doc->documentElement), $n, null];
}

/**
 * The folders a mapped VM may name on this server: those its new disk paths lie in (rspXmlForeign()'s roots)
 *
 * @param array<string, string> $map
 * @return list<string>
 */
function rsfMapRoots(array $map): array
{
    return array_values(array_unique(array_map('dirname', array_values($map))));
}

/**
 * The job's `files_start`: from the package copied into the restore folder a step before (its .uso-backup), a VM defined by
 * the plan's map (rspStartVm()) or an app's templates fitted there and put in place, its stack made or left waiting
 * (rspStartApp()). Never over a VM, template or project that is here; nothing started.
 */
function rsfDoStart(array &$j, int $i): array
{
    $s = $j['steps'][$i];
    $folder = rtrim((string) ($s['to'] ?? ''), '/');
    $dir = "$folder/" . RSP_INSIDE;
    clearstatcache();
    if ($folder === '' || is_link($folder) || is_link($dir) || !is_file("$dir/manifest.json") || is_link("$dir/manifest.json")) {
        return rsFail('gone', ['path' => "$dir/manifest.json"]);
    }
    $m = readJson("$dir/manifest.json");
    $name = (string) ($s['name'] ?? '');
    if (!is_array($m) || ($m['kind'] ?? '') !== ($s['kind'] ?? '')) {
        return ['state' => 'warning', 'note' => 'start_no_package', 'params' => ['path' => $folder]];
    }
    // review F5b: the package as it arrived holds no link (the plan looked on the USB disk; this is what came)
    if (($link = rspHasLink($dir)) !== null) {
        return rsFail('package_link', ['path' => $link]);
    }
    $undo = [];
    if (($s['kind'] ?? '') === 'vm') {
        if (empty($s['define'])) {
            return ['state' => 'warning', 'note' => (string) ($s['define_why'] ?? 'start_vm_exists'),
                    'params' => ['name' => $name, 'path' => $dir, 'disk' => (string) ($s['define_disk'] ?? '')]];
        }
        $states = array_key_exists('vm_states', $GLOBALS['rs'] ?? []) ? $GLOBALS['rs']['vm_states'] : rsVmStates();
        $map = array_filter((array) ($s['map'] ?? []), fn ($v, $k) => is_string($k) && is_string($v), ARRAY_FILTER_USE_BOTH);
        // review F5b (1): defined only when every disk arrived whole - each new path a plain file (no link) of the size it has on the USB
        // disk, each its own file. A copy that could not read one only warns; libvirt must never get a disk that isn't there
        $sizes = (array) ($s['sizes'] ?? []);
        $folders = array_values(array_filter(array_map(fn ($x) => ($x['do'] ?? '') === 'copy' && !empty($x['into_empty']) ? (string) $x['to'] : '', $j['steps'])));
        $gone = count(array_unique($map)) !== count($map) ? (string) array_key_last($map) : null;
        foreach ($map as $to) {
            clearstatcache();
            $l = @lstat($to);
            $in = array_values(array_filter($folders, fn ($f) => under($to, $f)))[0] ?? null;      // the folder it came with, no link on its way there
            if ($gone === null && ($l === false || ($l['mode'] & 0170000) !== 0100000 || $in === null || is_link($in) || rsLinkOnWay($to, $in) !== null
                    || (isset($sizes[$to]) && (int) $l['size'] !== (int) $sizes[$to]))) {
                $gone = $to;
            }
        }
        if ($gone !== null) {
            return ['state' => 'warning', 'note' => 'usb_start_vm_gone', 'params' => ['name' => $name, 'path' => $dir, 'disk' => $gone]];
        }
        $r = rspStartVm($j, $i, $m, $folder, (string) ($s['libvirt'] ?? rspLibvirt()), $states, $undo, $map);
        if ($r['state'] === 'failed') {
            return rsFail($r['note'], $r['params'], (string) ($r['detail'] ?? '')) + ['undo' => $undo];
        }
        if ($r['state'] === 'skipped') {
            return ['state' => 'warning', 'note' => $r['why'], 'params' => ['name' => $name, 'path' => $dir], 'undo' => $undo];
        }
        return ['state' => 'ok', 'undo' => $undo, 'note' => 'start_vm', 'params' => array_diff_key($r, ['state' => 1])];
    }
    [$poolHere, $shareHere, $onPool] = rsfHere();
    $compose = is_dir("$dir/compose") && !is_link("$dir/compose");
    // review K3: a template or compose file over the limit is never fitted in part (read only up to it, the rest would be lost): before
    // anything is fitted or put in place, refused and said - the package keeps every file as it came
    $big = rsfFitTooBig($dir, RSF_FIT_TEMPLATES) ?? ($compose ? rsfFitTooBig("$dir/compose", RSF_COMPOSE_TAKEN) : null);
    if ($big !== null) {
        return rsFail('usb_start_too_big', ['path' => $big, 'name' => $name]);
    }
    $fit = rsfFitTemplates($dir, $poolHere, $shareHere, $onPool);
    // a stack's compose files: a pool that is here without the share fitted first (rspStartStack() then fits a pool that isn't here)
    $fitC = $compose ? rsfFitFiles("$dir/compose", RSF_FIT_COMPOSE, fn (string $t): array => rsfFitPool($t, $poolHere, $shareHere, $onPool)) : ['mapped' => [], 'missing' => []];
    if ($fit === null || $fitC === null) {
        return rsFail('copy_failed', ['path' => $dir]);
    }
    $r = rspStartApp($m, $folder, (string) ($s['templates'] ?? rspTemplates()), true, $undo);
    if ($r['state'] === 'failed') {
        return rsFail($r['note'], $r['params']) + ['undo' => $undo];
    }
    $stacks = $r['stack'] !== null ? [$r['stack']] : [];
    $app = $r['name'] . ($r['templates'] ? ' (template put)' : ($r['skipped'] ? ' (template left as it is)' : ($r['stack'] ? ' (a Compose stack)' : ' (no template)')))
        . ($r['dumps'] ? ' · dumps: ' . implode(', ', array_map('basename', $r['dumps'])) : '');
    $trouble = array_filter($stacks, fn ($k) => in_array($k['state'], ['no_manager', 'no_manager_cli', 'exists'], true) || !empty($k['missing']))
        || $fit['missing'] || $fitC['missing'] || $r['skipped'];
    return ['state' => $trouble ? 'warning' : 'ok', 'undo' => $undo, 'note' => 'start_share_found',
            'params' => ['stacks' => $stacks, 'n_vms' => 0, 'vms' => ['–'], 'refused' => ['–'], 'n_apps' => 1, 'apps' => [$app], 'dumps' => $r['dumps'], 'dumps_spare' => !empty($s['dumps_spare']), 'path' => $folder,
                         'fitted' => array_values(array_unique([...$fit['mapped'], ...$fitC['mapped']], SORT_REGULAR)),
                         'missing' => array_values(array_unique([...$fit['missing'], ...$fitC['missing']]))]];
}

/**
 * An app's templates in the local package fitted (rsfFitText()): a changed one written anew there (through a new file and a
 * rename, never through a link), its original beside it as <file>.original (never over one there). {mapped, missing};
 * null when a file couldn't be written.
 *
 * @return array{mapped: list<array{0: string, 1: string}>, missing: list<string>}|null
 */
function rsfFitTemplates(string $dir, callable $poolHere, callable $shareHere, ?callable $onPool = null): ?array
{
    return rsfFitFiles($dir, RSF_FIT_TEMPLATES, fn (string $t): array => rsfFitText($t, $poolHere, $shareHere, $onPool));
}

/** The first file of $dir whose name matches $re and that is bigger than a file is ever fitted (RSF_RECORD_MAX) - its path, or null */
function rsfFitTooBig(string $dir, string $re): ?string
{
    foreach (glob("$dir/{,.}*", GLOB_BRACE) ?: [] as $f) {
        clearstatcache(true, $f);
        if (preg_match($re, basename($f)) && is_file($f) && !is_link($f) && (int) @filesize($f) > RSF_RECORD_MAX) {
            return $f;
        }
    }
    return null;
}

/**
 * Files of $dir whose name matches $re fitted by $fit (text → [text, mapped, missing]): a changed one written anew there (through a new file
 * and a rename, never through a link), its original beside it as <file>.original (never over one there). {mapped, missing}; null when a
 * file couldn't be written.
 *
 * @return array{mapped: list<array{0: string, 1: string}>, missing: list<string>}|null
 */
function rsfFitFiles(string $dir, string $re, callable $fit): ?array
{
    $mapped = $missing = [];
    foreach (glob("$dir/{,.}*", GLOB_BRACE) ?: [] as $f) {
        $b = basename($f);
        clearstatcache(true, $f);
        if (!preg_match($re, $b) || !is_file($f) || is_link($f)) {
            continue;
        }
        $text = @file_get_contents($f, false, null, 0, RSF_RECORD_MAX + 1);
        if (!is_string($text) || strlen($text) > RSF_RECORD_MAX) {
            return null;                                  // never fitted in part (review K3: rsfFitTooBig() said it before)
        }
        [$out, $mp, $ms] = $fit($text);
        array_push($mapped, ...$mp);
        array_push($missing, ...$ms);
        if ($out === $text) {
            continue;
        }
        if (!file_exists("$f.original") && !is_link("$f.original") && @file_put_contents("$f.original", $text) === false) {
            return null;
        }
        $tmp = "$dir/.$b.uso-" . bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, $out) === false || !@rename($tmp, $f)) {
            @unlink($tmp);
            return null;
        }
    }
    return ['mapped' => array_values(array_unique($mapped, SORT_REGULAR)), 'missing' => array_values(array_unique($missing))];
}
