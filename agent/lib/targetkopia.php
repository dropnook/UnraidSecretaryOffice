<?php
declare(strict_types=1);

/*
 * A backup target's Kopia repository, as every desk asks it (release 2.0.0; the engine's side: backup/lib/common.sh
 * kopia_target_use). One Kopia container, one config file per repository:
 *
 *   «main»              the container's own config - no argument, its own cache
 *   an extra target     --config-file=/config/uso-<id>.config, cache /cache/uso-<id>          (targets.ini, the engine writes)
 *   a restore-only one  --config-file=/config/uso-ro-<id>.config, cache /cache/uso-ro-<id>    (Mr. Restori's own state,
 *                       connected --readonly; never in targets.ini, so no run ever sees it)
 *
 * The cache directory travels as an environment variable of EVERY exec (targetKopiaEnv()), never only as an argument of
 * the connect: the imagegenius image sets KOPIA_CACHE_DIRECTORY=/cache for the whole container, and Kopia 0.23 takes
 * that variable over the cache directory written in a config file (seen on 0.23.1, 2026-12-07). Without it an extra
 * target's calls used «main»'s cache: its cached format blob (kopia.repository) answered for the other repository -
 * «invalid repository password» for whoever asked second - and a failed connect or a disconnect removed the whole
 * cache directory, «main»'s with it.
 *
 * Whoever reads a target shares its lock (targetBusyShare(): several readers at once, never beside the engine's or the
 * Consultant's exclusive hold); the last reader unmounts what a reader mounted (read-only).
 */

/** Where the office looks at a USB disk it does not know yet (RAM; read-only, no log replay - nothing on it changes) */
const TARGET_LOOK_ROOT = '/mnt/addons/' . BACKUP_OFFICE_SHARE . '/target-look';
/** The label the office gives a target's filesystem (USO-<first 4 of its id>) */
const TARGET_LABEL_RE = '/^USO-[0-9a-f]{4}$/D';
/** Kopia gets a repository's password on stdin only — never on a command line (ps), never in a file of the office's */
const TARGET_KOPIA_SH = 'IFS= read -r KOPIA_PASSWORD || exit 64; export KOPIA_PASSWORD; exec kopia repository "$@"';

/** A target's config file inside the Kopia container: the engine's own, or the restore-only one */
function targetKopiaConfig(string $id, bool $readOnly = false): string
{
    if (!preg_match(TARGET_ID_RE, $id)) {
        throw new Problem('target_unknown');
    }
    return '/config/uso-' . ($readOnly ? 'ro-' : '') . "$id.config";
}

/**
 * The docker exec arguments that give a target's Kopia call its own cache directory (before the container's name).
 * «main» ($id null): none — the container's own.
 *
 * @return list<string>
 */
function targetKopiaEnv(?string $id, bool $readOnly = false): array
{
    if ($id === null) {
        return [];
    }
    if (!preg_match(TARGET_ID_RE, $id)) {
        throw new Problem('target_unknown');
    }
    return ['-e', 'KOPIA_CACHE_DIRECTORY=/cache/uso-' . ($readOnly ? 'ro-' : '') . $id];
}

/**
 * A target's config argument and its cache, as ONE value - the one is never handed on without the other (review piece
 * 3, S5): ['cfg' => ['--config-file=…'], 'env' => ['-e', 'KOPIA_CACHE_DIRECTORY=…'], 'file' => the config file].
 * «main» ($id null): both empty, on purpose.
 *
 * @return array{cfg: list<string>, env: list<string>, file: ?string}
 */
function targetKopiaArgs(?string $id, bool $readOnly = false): array
{
    if ($id === null) {
        return ['cfg' => [], 'env' => [], 'file' => null];
    }
    $file = targetKopiaConfig($id, $readOnly);
    return ['cfg' => ["--config-file=$file"], 'env' => targetKopiaEnv($id, $readOnly), 'file' => $file];
}

/**
 * Ends every Kopia process in the container that works through this config file (a restore that was stopped: docker
 * exec does not hand a signal on to the process inside - the engine's target_kopia_end, the same bounds): INT, after
 * 10 s TERM, after 15 s KILL, given up after $wait. The pids are the host's (docker top). true: none is left - only
 * then may the disk be let go ($ctx['kill'] (tests): fn (int $pid, int $signal)). $with: only the ones that carry this
 * argument too (a restore's own folder) - another reader's list through the same config file goes on.
 */
function targetKopiaEnd(string $docker, string $container, string $cfgFile, string $with = '', int $wait = 20, array $ctx = []): bool
{
    if (!preg_match('#^/[A-Za-z0-9._/-]{1,200}$#D', $cfgFile) || str_contains($cfgFile, '..')) {
        return false;
    }
    $t0 = hrtime(true) / 1e9;
    while (true) {
        [$exit, $out] = houseDocker(['top', $container, '-eo', 'pid,args'], 20, $docker);
        if ($exit !== 0) {
            return $exit !== 124;                              // the container isn't running: nothing of it is; Docker silent: not known
        }
        $pids = [];
        foreach (array_slice(explode("\n", $out), 1) as $line) {
            if (preg_match('#^\s*(\d+)\s+(?:\S*/)?kopia\s(.*)$#', $line, $m) && str_contains(" $m[2] ", " --config-file=$cfgFile ") && ($with === '' || str_contains(" $m[2] ", " $with "))) {
                $pids[] = (int) $m[1];
            }
        }
        if (!$pids) {
            return true;
        }
        $age = hrtime(true) / 1e9 - $t0;
        if ($age >= $wait) {
            return false;
        }
        $signal = $age >= 15 ? 9 : ($age >= 10 ? 15 : 2);
        foreach ($pids as $pid) {
            isset($ctx['kill']) ? $ctx['kill']($pid, $signal) : @posix_kill($pid, $signal);
        }
        usleep(500000);
    }
}

/**
 * Reads a target for as long as the handle lives: the engine's lock (state/target-<id>/busy) shared — several readers
 * at once, never while the engine or the Consultant holds it (they take it alone). Never waited for; null: in use.
 *
 * @return resource|null
 */
function targetBusyShare(string $id, array $ctx = [])
{
    if (!preg_match(TARGET_ID_RE, $id)) {
        return null;
    }
    $dir = ($ctx['state'] ?? BACKUP_DATA_DIR . '/state') . "/target-$id";
    if ((!is_dir($dir) && !@mkdir($dir, 0700, true)) || is_link($dir) || is_link("$dir/busy")) {
        return null;
    }
    // close-on-exec: no child inherits the hold - a job or a backup run the agent launches while a target is kept open
    // would otherwise hold it shared for its whole life (seen on PHP 8.4: a plain fopen() handle reaches proc_open's child)
    $h = @fopen("$dir/busy", 'ce');
    if ($h === false) {
        return null;
    }
    if (!flock($h, LOCK_SH | LOCK_NB)) {
        fclose($h);
        return null;
    }
    return $h;
}

/**
 * The disk mounted for a reader: read-only, always. A mount found read/write (one a killed engine step left - never
 * one in use: the reader holds the lock shared, the engine's step would hold it alone) is taken down and put up
 * read-only - only when this reader is the only one (its shared hold turned into the only one for the moment);
 * otherwise refused (null). $lock: targetBusyShare()'s handle. $why: targetUnmount()'s word when that mount could not be
 * taken down ('hangs': the disk does not answer - the callers say so, never «in use»).
 *
 * @param-out string $why
 */
function targetMountForRead(string $id, string $fsUuid, mixed $lock, array $ctx = [], ?string &$why = null): ?string
{
    $why = '';
    $mount = targetMount($id, $fsUuid, true, $ctx);            // not plugged in, mounted elsewhere, not mountable: its own Problem
    if (targetMountIsReadOnly($mount, $ctx)) {
        return $mount;
    }
    if (!is_resource($lock) || !flock($lock, LOCK_EX | LOCK_NB)) {
        is_resource($lock) && flock($lock, LOCK_SH | LOCK_NB);    // a refused upgrade may have let the shared hold go: taken again
        return null;
    }
    $mount = null;
    try {
        if (targetUnmount($id, $ctx, false, $why)) {          // else busy - left mounted, never detached lazily (round 5, review K2): not his to read now
            logLine("Target $id: a read/write mount nobody held - taken down, mounted read-only for reading");
            $mount = targetMount($id, $fsUuid, true, $ctx);
            $mount = targetMountIsReadOnly($mount, $ctx) ? $mount : null;
        }
    } finally {
        // review K6: flock(2) turns a hold over in two steps - between them the engine may take it alone. Then this reader holds
        // nothing: never read as if it did (busy)
        $back = flock($lock, LOCK_SH | LOCK_NB);
    }
    if (!$back) {
        logLine("Target $id: the shared hold could not be taken back after the remount (someone took the disk) - not read");
        return null;
    }
    return $mount;
}

/**
 * Before a take-over: a reader's read-only mount nobody holds any more is taken down - never detached lazily (round 5, review K2).
 * Not taken down: said as it is (round 6, review 5 F5/K1) - something stands on it (`target_adopt_held`), the disk does not
 * answer (`restore_files_silent`; a second click while that umount still waits says so at once), or unmounted but the
 * filesystem not let go yet (`target_adopt_released`). Nothing of the take-over is written before.
 */
function targetAdoptUnheld(string $id, string $name, array $ctx = []): void
{
    $mp = targetMountPoint($id, $ctx);
    if (targetMountSource($mp, $ctx) === null || !targetMountIsReadOnly($mp, $ctx) || targetUnmount($id, $ctx, false, $why)) {
        return;
    }
    throw new Problem(match ($why) {
        'hangs' => 'restore_files_silent',
        'held'  => 'target_adopt_released',
        default => 'target_adopt_held',
    }, ['name' => $name]);
}

/**
 * A reader lets a target go: when it was the last one (its shared hold turns into the only one), a disk mounted
 * read-only — a reader's mount, never the engine's — is unmounted. true: unmounted here. flock(2) turns a shared hold
 * into the only one by letting the shared one go first; fine here, the handle is released right after either way.
 * $unmount false: a Kopia process of the reader's is still at work there (targetKopiaEnd() said so) - the disk stays.
 * Never detached lazily (round 4, review A2): a disk someone outside the lock still stands on in the host's mounts (a shell in
 * its folder, a leftover rsync) stays mounted - both desks say «being read» - and is tried again by the sweep. Not so a process
 * in a mount namespace of its own (a container with a private bind of /mnt, review K1 of round 5): the host's mount is not
 * held, it goes, and the filesystem lives on in there - targetReleased() logs it, the desks say nothing of it (not changed).
 */
function targetBusyShareFree(mixed $h, string $id, array $ctx = [], bool $unmount = true): bool
{
    if (!is_resource($h)) {
        return false;
    }
    $done = false;
    if ($unmount && flock($h, LOCK_EX | LOCK_NB)) {
        $mount = targetMountPoint($id, $ctx);
        if (targetMountSource($mount, $ctx) !== null && targetMountIsReadOnly($mount, $ctx)) {
            $done = targetUnmount($id, $ctx, false);           // never lazily (review A2): busy, it stays mounted and is said as read
        }
    }
    flock($h, LOCK_UN);
    fclose($h);
    return $done;
}

/**
 * The USB disks that carry the office's mark, whoever's they are: every XFS partition labelled USO-xxxx on a USB disk
 * (targetUsbDisks(): never the boot stick, nothing Unraid has assigned), its marker read. A partition mounted
 * somewhere is read there; one that isn't is mounted read-only without a log replay (norecovery) under
 * TARGET_LOOK_ROOT for the look and let go at once — nothing on the disk changes. Asked by a click, never in the tick.
 * $ctx['markers'] (tests): fs uuid => the marker's folder.
 *
 * `seen` (round 4, review Z1): its top was really looked at - false: not mounted for the look, or no answer in time; then no marker
 * says nothing about whose it is.
 *
 * @return list<array{fs_uuid: string, dev: string, label: string, size: int, model: string, marker: ?array, whose: string, mounted: ?string, seen: bool}>
 */
function targetLookDisks(array $ctx = []): array
{
    $out = [];
    foreach (targetUsbDisks($ctx) as $d) {
        foreach ($d['parts'] as $p) {
            if ($p['fstype'] !== 'xfs' || !preg_match(TARGET_LABEL_RE, $p['label']) || !preg_match('/^[0-9A-Fa-f-]{4,64}$/D', $p['uuid'])) {
                continue;
            }
            $marker = null;
            $seen = true;
            if (isset($ctx['markers'])) {
                $seen = !isset($ctx['unseen'][$p['uuid']]);                 // tests: a disk that did not answer
                $marker = $seen && isset($ctx['markers'][$p['uuid']]) ? targetMarkerRead((string) $ctx['markers'][$p['uuid']]) : null;
            } elseif ($p['mount'] !== null) {
                $marker = targetApart($p['mount'], fn () => targetMarkerHere($p['mount']), false);
                $seen = $marker !== false;
                $marker = $seen ? $marker : null;
            } else {
                $f = targetLookFacts($p['dev'], $p['uuid'], $ctx);
                [$marker, $seen] = [$f['marker'], $f['seen']];
            }
            $out[] = ['fs_uuid' => $p['uuid'], 'dev' => $p['dev'], 'label' => $p['label'], 'size' => $d['size'], 'model' => $d['model'], 'marker' => $marker,
                      'whose' => $marker === null ? 'none' : targetMarkerWhose($marker, $marker['id'], $ctx), 'mounted' => $p['mount'], 'seen' => $seen];
        }
    }
    return $out;
}

/** One partition's marker through a look mount of the office's own (read-only, norecovery), let go again */
function targetLookMarker(string $dev, string $uuid, array $ctx = []): ?array
{
    return targetLookFacts($dev, $uuid, $ctx)['marker'];
}

/**
 * ... and beside the marker when the disk was last written to (`last_write`: the newest change among the repository
 * folder's own entries - Kopia's index and log folders move with every upload; null: no such folder). The same look
 * mount: only ever an XFS that carries the office's label, read-only, without a log replay.
 *
 * `repo_files`: how many entries the repository's folder holds (null: no such folder); `copies`: how many the other
 * folders at the top hold (an unencrypted disk's: the server's folder). `seen`: the look took place - false: it could not
 * be mounted or its top not be listed, and then NOTHING is known of what is on it (the zeros beside it say nothing).
 * `bare`: seen, and nothing there but what a formatting of the office's leaves (targetLookContent()).
 *
 * @return array{seen: bool, bare: bool, marker: ?array, last_write: ?int, repo_files: ?int, copies: int}
 */
function targetLookFacts(string $dev, string $uuid, array $ctx = []): array
{
    $none = ['seen' => false, 'bare' => false, 'marker' => null, 'last_write' => null, 'repo_files' => null, 'copies' => 0];
    $root = $ctx['look_root'] ?? TARGET_LOOK_ROOT;
    $at = "$root/" . preg_replace('/[^0-9A-Fa-f-]/', '', $uuid);
    if (!preg_match('#^/[A-Za-z0-9/._-]{1,200}$#D', $dev) || (!isset($ctx['dev_root']) && !preg_match('#^/dev/[A-Za-z0-9/_-]{1,64}$#D', $dev))
        || is_link($root) || is_link($at) || (!is_dir($at) && !@mkdir($at, 0700, true))) {
        return $none;
    }
    if (targetMountSource($at, $ctx) !== null) {
        run([targetBin('umount', $ctx), '-l', $at], 20);                // a look an agent before left
    }
    if (count(@scandir($at) ?: []) > 2) {
        return $none;                                  // never mounted over files
    }
    [$exit] = run([targetBin('mount', $ctx), '-t', 'xfs', '-o', 'ro,norecovery,' . TARGET_MOUNT_OPTS, $dev, $at], TARGET_MOUNT_WAIT);
    if ($exit !== 0) {
        @rmdir($at);
        return $none;
    }
    try {
        return targetApart($at, fn () => targetLookContent($at), $none);
    } finally {
        [$u] = run([targetBin('umount', $ctx), $at], TARGET_MOUNT_WAIT);
        if ($u !== 0) {
            run([targetBin('umount', $ctx), '-l', $at], 20);
        } else {
            @rmdir($at);
        }
    }
}

/** A look lists at most so many entries of one folder, and so many altogether: a disk made for it can't keep the agent busy */
const TARGET_LOOK_FOLDER = 4096;
const TARGET_LOOK_ALL    = 20000;

/**
 * What lies on a target's disk that is mounted (or, in the tests, in a folder): the marker, when it was last written to,
 * how much the repository's folder and the other folders at the top hold - folders listed, no file opened but the
 * marker, no link followed. In files mode the newest change is the server's folder's, its kinds' and their units'
 * (Shares/Fotos: a new state is renamed into the unit's folder). Never more than TARGET_LOOK_FOLDER entries of a folder
 * and TARGET_LOOK_ALL in all are read.
 *
 * `bare`: at the top nothing but a marker that names no repository, the repository's folder and the marker's own folder,
 * both empty - each of them listed and SEEN to be so. A file at the top, a folder of any other name, a link, a marker
 * nobody can read, a folder that can't be listed: not bare.
 *
 * @return array{seen: bool, bare: bool, marker: ?array, last_write: ?int, repo_files: ?int, copies: int}
 */
function targetLookContent(string $at): array
{
    $marker = targetMarkerHere($at);
    $budget = TARGET_LOOK_ALL;
    /** @return list<string>|null  null: no folder, or it can't be listed */
    $read = function (string $dir) use (&$budget): ?array {
        $h = is_dir($dir) && !is_link($dir) ? @opendir($dir) : false;
        if ($h === false) {
            return null;
        }
        for ($out = []; count($out) < TARGET_LOOK_FOLDER && $budget > 0 && ($e = readdir($h)) !== false;) {
            if ($e !== '.' && $e !== '..') {
                $out[] = $e;
                $budget--;
            }
        }
        closedir($h);
        return $out;
    };
    $list = fn (string $dir): array => $read($dir) ?? [];
    $top = $read($at);
    $bare = $top !== null;
    foreach ($top ?? [] as $e) {
        $bare = $bare && ($e === TARGET_MARKER ? $marker !== null && $marker['repo'] === null
            : ($e === TARGET_REPO_DIR || ($marker !== null && $e === $marker['folder'])) && $read("$at/$e") === []);
    }
    $time = fn (string $path): int => is_link($path) ? 0 : (int) @filemtime($path);
    $last = $files = null;
    $repo = "$at/" . TARGET_REPO_DIR;
    if (is_dir($repo) && !is_link($repo)) {
        $last = $time($repo);
        $files = 0;
        foreach ($list($repo) as $e) {
            $last = max($last, $time("$repo/$e"));
            $files++;
        }
    }
    $copies = 0;
    foreach ($top ?? [] as $e) {
        $copies += $e === TARGET_REPO_DIR ? 0 : count($list("$at/$e"));
    }
    if ($marker !== null && $marker['folder'] !== null) {
        $own = "$at/{$marker['folder']}";
        $last = is_link($own) ? 0 : $time($own);
        foreach ($list($own) as $kind) {
            $last = max($last, $time("$own/$kind"), ...array_map(fn ($u) => $time("$own/$kind/$u"), $list("$own/$kind")));
        }
    }
    return ['seen' => $top !== null, 'bare' => $bare, 'marker' => $marker, 'last_write' => $last ?: null, 'repo_files' => $files, 'copies' => $copies];
}

/**
 * A secret typed for a target (the repository's password): the RAM file the web side wrote (src/api.php
 * apiSecretStash()), read once and removed at once — a root-only folder, a plain root-only file, one name.
 *
 * @return array<string, string>
 */
function targetSecretTake(mixed $ref, string $dir): array
{
    if (!is_string($ref) || !preg_match('/^[0-9a-f]{32}$/D', $ref)) {
        throw new Problem('target_secret_missing');
    }
    $file = "$dir/$ref.secret";
    clearstatcache();
    $d = @lstat($dir);
    $st = @lstat($file);
    $ok = $d && ($d['mode'] & 0170000) === 0040000 && $d['uid'] === 0 && ($d['mode'] & 0077) === 0
        && $st && ($st['mode'] & 0170000) === 0100000 && $st['uid'] === 0 && ($st['mode'] & 0077) === 0 && $st['nlink'] === 1
        && $st['size'] <= 16384;
    $raw = $ok ? @file_get_contents($file, false, null, 0, 16384) : false;
    if ($st) {
        @unlink($file);
    }
    $data = is_string($raw) ? json_decode($raw, true) : null;
    unset($raw);
    if (!is_array($data)) {
        throw new Problem('target_secret_missing');
    }
    return array_map(fn ($v) => is_string($v) ? $v : '', array_filter($data, 'is_string', ARRAY_FILTER_USE_KEY));
}

/**
 * `kopia repository connect filesystem …` for a target, the password on stdin (TARGET_KOPIA_SH). $args: what follows
 * `repository` — without a secret. Answers [exit, what Kopia said with the password taken out].
 *
 * @param list<string> $env  targetKopiaEnv()
 * @param list<string> $args
 * @return array{0: int, 1: string}
 */
function targetKopiaConnect(string $docker, string $container, array $env, array $args, string $password, int $wait = 300): array
{
    $pipes = [];
    $p = @proc_open([$docker, 'exec', '-i', ...$env, $container, 'sh', '-c', TARGET_KOPIA_SH, 'sh', ...$args],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, '/',
        ['PATH' => '/usr/local/sbin:/usr/sbin:/sbin:/usr/local/bin:/usr/bin:/bin', 'LC_ALL' => 'C', 'HOME' => '/root']);
    if (!is_resource($p)) {
        return [127, 'could not start docker'];
    }
    @fwrite($pipes[0], "$password\n");
    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    $buf = '';
    $deadline = hrtime(true) / 1e9 + $wait;
    $killed = false;
    while (!feof($pipes[1]) || !feof($pipes[2])) {
        $read = array_values(array_filter([$pipes[1], $pipes[2]], fn ($s) => !feof($s)));
        $w = $e = null;
        @stream_select($read, $w, $e, 0, 200000);
        foreach ([1, 2] as $fd) {
            $chunk = feof($pipes[$fd]) ? false : fread($pipes[$fd], 65536);
            if (is_string($chunk) && strlen($buf) < 1 << 20) {
                $buf .= $chunk;
            }
        }
        if (hrtime(true) / 1e9 > $deadline) {
            proc_terminate($p, 9);
            $killed = true;
            break;
        }
    }
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($p);
    $said = (string) preg_replace('/[\x00-\x08\x0b-\x1f\x7f]/', '', $buf);
    if (strlen($password) >= 3) {
        $said = str_replace($password, '•••', $said);
    }
    return [$killed ? 124 : $code, trim($said)];
}

/**
 * What Kopia says of the repository a config file opens (`repository status --json`): its id (uniqueIDHex — the guard
 * every desk asks before it believes a config file), whether the connection is read-only, the client identity, the
 * folder it lies in. null: Kopia didn't say (not connected, the storage away).
 *
 * @param list<string> $cfg  ['--config-file=…'] («main»: none)
 * @param list<string> $env  targetKopiaEnv()
 * @return array{repo: string, readonly: bool, client: ?string, path: ?string}|null
 */
function targetKopiaStatus(string $docker, string $container, array $cfg, array $env, int $uid = 0): ?array
{
    [$exit, $out] = houseDocker(['exec', '-u', (string) $uid, ...($uid !== 0 ? ['-e', 'HOME=/tmp'] : []), ...$env, $container, 'kopia', ...$cfg, 'repository', 'status', '--json'], 60, $docker);
    $j = $exit === 0 ? json_decode(substr($out, (int) strpos($out, '{')), true) : null;
    if (!is_array($j) || !is_string($j['uniqueIDHex'] ?? null) || !preg_match('/^[0-9a-f]{16,128}$/D', $j['uniqueIDHex'])) {
        return null;
    }
    $c = is_array($j['clientOptions'] ?? null) ? $j['clientOptions'] : [];
    $client = is_string($c['username'] ?? null) && is_string($c['hostname'] ?? null) ? $c['username'] . '@' . $c['hostname'] : '';
    $path = ($j['storage']['type'] ?? '') === 'filesystem' && is_string($j['storage']['config']['path'] ?? null) ? $j['storage']['config']['path'] : null;
    return ['repo' => $j['uniqueIDHex'], 'readonly' => ($c['readonly'] ?? false) === true,
            'client' => preg_match('/^[A-Za-z0-9._-]{1,64}@[A-Za-z0-9._-]{1,64}$/D', $client) ? $client : null, 'path' => $path];
}

/**
 * «Take this disk over»: a USB disk in Kopia mode that carries the office's marker of another server (or of this one,
 * its targets.ini gone) becomes a backup target of THIS server - only on the user's explicit word (the caller's
 * confirmation). In this order, so that whatever fails leaves the disk as it was:
 *
 *   1. the target taken alone (its busy lock - never beside a backup or a reader), the disk mounted read/write by the
 *      office, the marker seen from INSIDE the container (the RAM guard);
 *   2. Kopia connected through the target's own config file and cache (/config/uso-<id>.config, the password on stdin,
 *      kept by Kopia in its config folder - nowhere in the office); a wrong password: nothing changed;
 *   3. the uniqueIDHex guard: the repository the marker names, never «main»'s nor another target's - else disconnected;
 *   4. the target written to targets.ini (the engine sees it from its next run; the file as it was is kept for the
 *      way back), then the marker rewritten with this server's id - from then on the old server's run finds «another
 *      server's» and writes nothing. The marker refused (a full disk): targets.ini put back as it was,
 *      target_adopt_marker;
 *   5. LAST, when the take-over stands: Kopia's maintenance owner set to this identity (the engine maintains an extra
 *      target's repository, and only as the owner); never --safety=none. Not set: the take-over stands, `owner_set`
 *      false - said on the page (the Consultant's «take the maintenance over» is the way out).
 *
 * Whatever fails after the connect: a connection THIS call made is disconnected again (review piece 3, S1) - the
 * repository itself was not changed before step 5.
 *
 * $disk: one of targetLookDisks(). $k: the Kopia container ({container, config (host folder of /config), targets (its
 * mapping), main_repo?}). $ctx: the tests' places (+ docker, targets_file). Problems: target_adopt_* / target_*.
 *
 * @return array{id: string, name: string, repo: string, client: ?string, from: string, owner_set: bool}
 */
function targetAdopt(array $disk, string $password, string $name, array $k, array $ctx = []): array
{
    $marker = $disk['marker'] ?? null;
    if (!is_array($marker) || ($marker['mode'] ?? '') !== 'kopia') {
        throw new Problem('target_adopt_no_marker');
    }
    $id = (string) $marker['id'];
    $uuid = (string) $disk['fs_uuid'];
    $docker = (string) ($ctx['docker'] ?? 'docker');
    $file = $ctx['targets_file'] ?? null;
    if (targetServerId($ctx) === null) {
        throw new Problem('target_no_server_id');
    }
    $targets = backupReadTargets($file);
    $have = $targets[$id] ?? null;
    if ($have !== null && (($have['kind'] ?? '') !== 'usb' || ($have['fs_uuid'] ?? '') !== $uuid)) {
        throw new Problem('target_adopt_id_taken');             // this id names another target here: never two under one id
    }
    if ($have === null && count($targets) >= BACKUP_TARGETS_MAX) {
        throw new Problem('target_adopt_too_many', ['n' => BACKUP_TARGETS_MAX]);
    }
    $map = $k['targets'] ?? null;
    if (!is_array($map) || !$map['ok']) {
        throw new Problem('target_adopt_mapping', ['host' => $ctx['root'] ?? TARGET_ROOT, 'target' => TARGET_INSIDE]);
    }
    if (!is_string($k['config'] ?? null) || !preg_match('/^[^\x00-\x1f\x7f]{1,60}$/uD', $name) || preg_match('/\s[;#]|^\s|\s$|"/', $name)) {
        throw new Problem($name === '' || !is_string($k['config'] ?? null) ? 'target_adopt_no_config' : 'target_adopt_name');
    }
    ['cfg' => $cfg, 'env' => $env, 'file' => $cfgFile] = targetKopiaArgs($id);
    $container = (string) $k['container'];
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
        if ($now === null || $now['id'] !== $id || $now['mode'] !== 'kopia') {
            throw new Problem('target_adopt_no_marker');        // not the disk that was looked at
        }
        clearstatcache(true, "$mount/" . TARGET_REPO_DIR);
        if (!is_dir("$mount/" . TARGET_REPO_DIR) || is_link("$mount/" . TARGET_REPO_DIR)) {
            throw new Problem('target_adopt_no_repo');
        }
        if (!targetSeenInside($container, $id, $map['target'], $docker)) {
            throw new Problem('target_adopt_not_visible', ['host' => $ctx['root'] ?? TARGET_ROOT, 'target' => $map['target']]);
        }
        $host = rtrim((string) $k['config'], '/') . "/uso-$id.config";
        clearstatcache(true, $host);
        $there = is_file($host) && !is_link($host);
        $st = $there ? targetKopiaStatus($docker, $container, $cfg, $env) : null;
        $connected = false;
        if ($st === null) {
            if ($there) {
                houseDocker(['exec', ...$env, $container, 'kopia', ...$cfg, 'repository', 'disconnect'], 60, $docker);      // a connection an earlier try left that opens nothing
            }
            [$exit, $said] = targetKopiaConnect($docker, $container, $env, ['connect', 'filesystem', '--path=' . $map['target'] . "/$id/" . TARGET_REPO_DIR,
                '--persist-credentials', $cfg[0], "--cache-directory=/cache/uso-$id"], $password);
            logLine("Target $id: Kopia connected for taking the disk over - exit $exit");
            if ($exit !== 0) {
                throw new Problem('target_adopt_connect', ['output' => mb_substr($said, -600)]);
            }
            $connected = true;
            $st = targetKopiaStatus($docker, $container, $cfg, $env);
        }
        $others = array_values(array_filter(array_map(fn ($t) => (string) ($t['repo'] ?? ''), array_diff_key($targets, [$id => true]))));
        $main = array_filter([(string) ($k['main_repo'] ?? ''), (string) (readJson(($ctx['state'] ?? BACKUP_DATA_DIR . '/state') . '/kopia-count.json')['repo'] ?? '')]);
        $want = $now['repo'] ?? ($have['repo'] ?? null);
        $bad = $st === null || $st['readonly'] || ($want !== null && $want !== '' && $st['repo'] !== $want) || in_array($st['repo'], $others, true) || in_array($st['repo'], $main, true)
            || $st['path'] !== $map['target'] . "/$id/" . TARGET_REPO_DIR;
        if ($bad) {
            houseDocker(['exec', ...$env, $container, 'kopia', ...$cfg, 'repository', 'disconnect'], 60, $docker);
            logLine("Target $id: Kopia opened " . ($st !== null ? "repository {$st['repo']}" : 'no repository it could name') . ' - not the one this disk names; disconnected, nothing taken over');
            throw new Problem('target_adopt_wrong_repo');
        }
        $keys = ['kind' => 'usb', 'mode' => 'kopia', 'name' => $name, 'config' => $cfgFile, 'repo' => $st['repo'], 'fs_uuid' => $uuid]
            + ($have === null ? ['created' => date('Y-m-d\TH:i')] : []);
        $ini = $file ?? backupTargetsFile();
        clearstatcache(true, $ini);
        $before = is_file($ini) && !is_link($ini) ? @file_get_contents($ini) : null;      // targets.ini as it was: the way back
        try {
            if (!backupTargetSet($id, $keys, $file)) {
                throw new Problem('target_adopt_write', ['path' => 'targets.ini']);
            }
            try {
                targetMarkerWrite($id, $mount, $st['repo'], $ctx, null, null, $name);
            } catch (Throwable $e) {
                // the disk did not take the write (full, read-only after an error, pulled): targets.ini back as it was
                is_string($before) ? writeAtomic($ini, $before, 0600) : @unlink($ini);      // made by this very call: gone again
                logLine("Target $id: the marker could not be rewritten (" . ($e instanceof Problem ? $e->key : $e->getMessage()) . ') - targets.ini put back, nothing taken over');
                throw $e instanceof Problem ? $e : new Problem('target_adopt_marker');
            }
        } catch (Throwable $e) {
            if ($connected) {
                houseDocker(['exec', ...$env, $container, 'kopia', ...$cfg, 'repository', 'disconnect'], 60, $docker);      // this call's own connection: gone again
            }
            throw $e;
        }
        // the take-over stands - only now is the repository itself touched: its maintenance owner
        $ownerSet = false;
        if ($st['client'] !== null) {
            [$x] = houseDocker(['exec', ...$env, $container, 'kopia', ...$cfg, 'maintenance', 'set', '--owner=' . $st['client']], 60, $docker);
            $ownerSet = $x === 0;
        }
        logLine("Target $id: taken over from '" . ($marker['server_name'] !== '' ? $marker['server_name'] : '?') . "' - repository {$st['repo']}, in targets.ini, the marker names this server now"
            . ($ownerSet ? ", maintenance owner {$st['client']}" : ', maintenance owner NOT set'));
        return ['id' => $id, 'name' => $name, 'repo' => $st['repo'], 'client' => $st['client'], 'from' => (string) $marker['server_name'], 'owner_set' => $ownerSet];
    } finally {
        if ($mounted) {
            targetUnmount($id, $ctx);
        }
        targetBusyFree($lock);
    }
}

/**
 * The .plg's remove (the owner, 2026-12-12: a removed office leaves nothing of its own behind - the repository's password
 * is the user's to keep, like «main»'s: the recovery sheet or a password manager, confirmed in the Consultant's setup):
 * what the office made for its backup targets in the Kopia container's own folders goes -
 *   <config>/uso-<id>.config, uso-ro-<id>.config   the connection of a target, of Mr. Restori's read-only look
 *   <the same>.kopia-password                      the password Kopia kept beside it (--persist-credentials)
 *   <cache>/uso-<id>, uso-ro-<id>                  their caches
 * - exactly these names (the office's own shape, TARGET_ID_RE), plain files and real folders only, never through a link,
 * never anything else there: «main»'s repository.config, its password and its cache are the container's, not the
 * office's. Nothing on a USB disk, in a bucket or in a repository's folder is touched: no Kopia is asked, no disk
 * mounted. The folders are the container's binds of /config and /cache (docker inspect; Docker off or no Kopia container:
 * not looked - `looked` false, the remove says so). $o (tests): config, cache (host folders), container.
 *
 * @return array{looked: bool, gone: list<string>, left: list<string>}
 */
function targetKopiaRemoveOffice(array $o = []): array
{
    $out = ['looked' => false, 'gone' => [], 'left' => []];
    $config = $o['config'] ?? null;
    $cache = $o['cache'] ?? null;
    if (!array_key_exists('config', $o)) {
        $name = $o['container'] ?? null;
        if ($name === null) {
            $s = is_file(BACKUP_DATA_DIR . '/settings.ini') ? backupReadSettings(BACKUP_DATA_DIR . '/settings.ini') : [];
            $name = (string) backupSetting($s, 'kopia', 'container', '');
            $all = houseContainersKnown() ?? [];
            if ($name === '' || !isset($all[$name])) {
                $name = '';
                foreach ($all as $c) {
                    if (stripos((string) ($c['image'] ?? ''), 'kopia') !== false) {
                        $name = (string) $c['name'];
                        break;
                    }
                }
            }
        }
        $inspect = $name !== '' ? houseInspect($name) : null;
        foreach ((array) ($inspect['Mounts'] ?? []) as $m) {
            $dst = rtrim((string) ($m['Destination'] ?? ''), '/');
            if (($m['Type'] ?? '') === 'bind' && ($dst === '/config' || $dst === '/cache')) {
                ${$dst === '/config' ? 'config' : 'cache'} = rtrim((string) ($m['Source'] ?? ''), '/');
            }
        }
    }
    $real = fn (?string $d): bool => is_string($d) && str_starts_with($d, '/') && $d !== '/' && is_dir($d) && !is_link($d);
    if (!$real($config)) {
        return $out;                    // its config folder isn't known: nothing looked at, nothing deleted (the cache alone neither)
    }
    $out['looked'] = true;
    foreach (scandir($config) ?: [] as $f) {
        $path = "$config/$f";
        if (!preg_match('/^uso-(?:ro-)?[0-9a-f]{8}\.config(?:\.kopia-password)?$/D', $f) || is_link($path) || !is_file($path)) {
            continue;
        }
        $out[@unlink($path) ? 'gone' : 'left'][] = $path;
    }
    foreach ($real($cache) ? (scandir($cache) ?: []) : [] as $f) {
        $path = "$cache/$f";
        if (!preg_match('/^uso-(?:ro-)?[0-9a-f]{8}$/D', $f) || is_link($path) || !is_dir($path)) {
            continue;
        }
        [$rc] = run(['rm', '-rf', '--one-file-system', '--', $path], 120);
        clearstatcache(true, $path);
        $out[$rc === 0 && !file_exists($path) ? 'gone' : 'left'][] = $path;
    }
    return $out;
}
