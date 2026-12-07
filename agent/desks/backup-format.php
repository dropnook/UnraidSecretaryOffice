<?php
declare(strict_types=1);

/*
 * A new backup target on a USB disk: the look at the disks and the formatting (release 2.0.0 piece 4, concept §5).
 * The rules of «who is offered» and «what is empty» live in agent/lib/targetdisk.php; here are Mr. Backupsy's actions
 * and the one job that ever writes to a disk the office does not know yet.
 *
 *   backup.target_disks {wake?}       the USB disks, each with why it is not offered or with its verdict and its `key`
 *   backup.target_format {disk, mode, name, leftover_ok?, wipe_uso?}
 *                                     checks everything anew, writes the journal (`queued`) and hands
 *                                     `php agent.php job backup-format <id>` to atd - never the agent's child
 *   backup.target_format_job {id}     the journal as the page shows it; a job that is gone is written down as interrupted
 *
 * The job holds the engine's lock from its first look to the entry in targets.ini ({holder: backup, mode: format}: no
 * backup, setup or restore beside it; a scheduled backup starting meanwhile is skipped as busy) and names itself in
 * RUN_DIR/format.open for agent.sh's array stop, which ends it (the lock file must not keep the pool busy).
 *
 * The race guard (review C4) - between the user's look and the first write nothing may have changed, and no other
 * disk may ever be hit:
 *   1. the disk is opened ONCE, by its /dev/disk/by-id name, and locked (flock) - the handle stays open to the end: the
 *      kernel gives that disk's name (sdX) to no other disk meanwhile, a pulled one only fails;
 *   2. every tool is given the node whose device number is the handle's - checked again before each writing call;
 *   3. on that handle the disk is asked again: its by-id name, size, model, serial, every signature on it and on each
 *      partition, the first and last MiB - the key the page sent must come out the same, and nothing of the «never
 *      offered» list may have become true (mounted, held, a pool's, a VM's, a target). Anything else: refused, nothing
 *      written;
 *   4. only then `wipefs -a` (which itself refuses a device in use), a new GPT with ONE partition, XFS labelled
 *      USO-<first 4 of the target's id>.
 * No typed serial. The log names model, size and the serial's last four characters only.
 *
 * Kopia mode only (plain XFS, the repository's folder kopia/, the marker .uso-target.json - exactly what the
 * Consultant's «create» and the engine expect of a target's disk, agent/lib/targetdisk.php): the disk ends as a target
 * in targets.ini without a repository yet (`no_repo`) - the Consultant creates it next. The unencrypted mode (a ZFS
 * pool) is refused here (target_format_mode) until it is built.
 *
 * A formatting that did not end (the array stopped, a pulled cable, a reboot) leaves its journal with `wiped`: the
 * disk as it left it is recognised (verdict `unfinished`) and may simply be formatted again.
 * $GLOBALS['formatCtx'], ['formatDir'], ['formatLaunch']: the tests' own places and stand-ins.
 */

const FORMAT_MODES    = ['kopia'];                  // 'files' (the unencrypted mode): refused until it is built
const FORMAT_STAGES   = ['check', 'wipe', 'partition', 'mkfs', 'marker', 'target'];
const FORMAT_JOURNALS = 30;                         // journals looked at for a formatting that did not end
const FORMAT_SEEN_EVERY = 60.0;                     // s: the tick's look at the plugged USB disks (sysfs names only)

/** His folder in the data folder (root only), shared with his let-go's journals */
function backupFormatDir(): string
{
    return $GLOBALS['formatDir'] ?? DATA_DIR . '/backup';
}

/** The tests' own places (agent/lib/targetdisk.php's $ctx) */
function backupFormatCtx(): array
{
    return (array) ($GLOBALS['formatCtx'] ?? []);
}

function backupFormatJournalFile(string $id): string
{
    return backupFormatDir() . "/format-$id.json";
}

function backupFormatJournalWrite(array $j): void
{
    $dir = backupFormatDir();
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }
    writeAtomic(backupFormatJournalFile((string) $j['id']), jsonEncode($j), 0600, 0, 0);
}

/** One formatting's journal in exactly its shape, null without */
function backupFormatJournal(string $id): ?array
{
    $file = backupFormatJournalFile($id);
    if (!preg_match(TARGET_ID_RE, $id) || is_link($file) || !is_array($j = readJson($file)) || ($j['v'] ?? null) !== 1 || ($j['id'] ?? null) !== $id
        || !is_array($j['disk'] ?? null)) {
        return null;
    }
    return $j;
}

/**
 * The newest journals (by their file's time) - for the look («a formatting that did not end») and the page.
 *
 * @return list<array<string, mixed>>
 */
function backupFormatJournals(): array
{
    $files = @glob(backupFormatDir() . '/format-*.json') ?: [];
    usort($files, fn ($a, $b) => (int) @filemtime($b) <=> (int) @filemtime($a));
    $out = [];
    foreach (array_slice($files, 0, FORMAT_JOURNALS) as $f) {
        $j = preg_match('/^format-([0-9a-f]{8})\.json$/D', basename($f), $m) ? backupFormatJournal($m[1]) : null;
        if ($j !== null) {
            $out[] = $j;
        }
    }
    return $out;
}

/** Is a journal's job alive? (its pid running agent.php) */
function backupFormatAlive(array $j): bool
{
    $pid = (int) ($j['pid'] ?? 0);
    return $pid > 1 && str_contains((string) @file_get_contents("/proc/$pid/cmdline", false, null, 0, 4096), 'agent.php');
}

/** A formatting under way: queued (for at most 2 min) or running and alive - its journal, else null */
function backupFormatRunning(): ?array
{
    foreach (backupFormatJournals() as $j) {
        if ((($j['result'] ?? '') === 'queued' && time() - (int) ($j['created'] ?? 0) < 120) || (($j['result'] ?? '') === 'running' && backupFormatAlive($j))) {
            return $j;
        }
    }
    return null;
}

/** What the page shows of a formatting: never the disk's by-id name or whole serial */
function backupFormatView(array $j): array
{
    $d = (array) ($j['disk'] ?? []);
    return ['id' => $j['id'], 'result' => $j['result'] ?? null, 'stage' => $j['stage'] ?? null, 'reason' => $j['reason'] ?? null, 'reason_params' => $j['reason_params'] ?? null,
            'mode' => $j['mode'] ?? null, 'name' => $j['name'] ?? '', 'label' => $j['label'] ?? null, 'fs_uuid' => $j['fs_uuid'] ?? null,
            'created' => $j['created'] ?? null, 'started' => $j['started'] ?? null, 'finished' => $j['finished'] ?? null,
            'wiped' => ($j['wiped'] ?? null) === true, 'in_targets' => ($j['in_targets'] ?? null) === true,
            'disk' => ['hint' => $d['hint'] ?? null, 'model' => $d['model'] ?? '', 'size' => $d['size'] ?? 0, 'serial_tail' => $d['serial_tail'] ?? '']];
}

/** The context of a look: the tests' places, and the formattings of this server that did not end */
function backupFormatLookCtx(): array
{
    return backupFormatCtx() + ['journals' => array_values(array_filter(backupFormatJournals(), fn ($j) => ($j['wiped'] ?? null) === true && ($j['result'] ?? '') !== 'done'))];
}

/** A row of targetDiskCandidates() as the page gets it (the kernel's facts and the by-id name stay here) */
function backupFormatDiskView(array $row): array
{
    return array_diff_key($row, ['disk' => 1, 'by_id' => 1]);
}

/**
 * backup.target_disks {wake?} - the USB disks for «a new backup target». A click, never the tick: lsblk, and for every
 * disk that may be offered a read-only look at its signatures. A disk Unraid calls spun down is not read without
 * `wake: true` (`asleep`). What is plugged in now counts as seen from here on (the «new disk» note ends).
 */
function backupTargetDisks(array $r): array
{
    $ctx = backupFormatLookCtx();
    $disks = array_map('backupFormatDiskView', targetDiskCandidates(optBool($r, 'wake'), $ctx));
    backupUsbSeen(true);
    return ['ok' => true, 'disks' => $disks, 'modes' => FORMAT_MODES, 'min_bytes' => TARGET_MIN_BYTES,
            'server' => ['known' => targetServerId($ctx) !== null, 'name' => hostname()],
            'targets' => ['n' => count(backupReadTargets($ctx['targets_file'] ?? null)), 'max' => BACKUP_TARGETS_MAX],
            'job' => ($run = backupFormatRunning()) !== null ? backupFormatView($run) : null];
}

/** The user's word for a target: 1-60 characters, nothing targets.ini's reader would cut or take for a section */
function backupFormatName(array $r): string
{
    $name = trim(textField($r, 'name'));
    if (!preg_match('/^[^\x00-\x1f\x7f"\'\\\\;#\[\]=]{1,60}$/uD', $name) || preg_match('/\s{2,}/', $name)) {
        throw new Problem('target_format_name');
    }
    return $name;
}

/** Why a looked-at disk may not be formatted with what the request says - null: it may */
function backupFormatRefusal(array $row, bool $leftoverOk, bool $wipeUso): ?array
{
    if (!$row['offered']) {
        return ['target_format_excluded', ['why' => (string) ($row['why'] ?? ($row['asleep'] ? 'asleep' : 'unknown'))]];
    }
    $state = (string) ($row['verdict']['state'] ?? 'unreadable');
    return match (true) {
        !in_array($state, TARGET_FORMAT_STATES, true) => ['target_format_not_empty', ['state' => $state]],
        $state === 'leftover' && !$leftoverOk => ['target_format_not_empty', ['state' => $state]],
        $state === 'uso' && !$wipeUso => ['target_format_not_empty', ['state' => $state]],
        default => null,
    };
}

/** A new target's id: 8 hex never used here (targets.ini, a target's state folder, a journal), its label unlike any target's */
function backupFormatNewId(array $targets, array $ctx): string
{
    $state = $ctx['state'] ?? BACKUP_DATA_DIR . '/state';
    $labels = array_map(fn ($id) => substr((string) $id, 0, 4), array_keys($targets));
    for ($i = 0; $i < 200; $i++) {
        $id = bin2hex(random_bytes(4));
        if (!isset($targets[$id]) && !in_array(substr($id, 0, 4), $labels, true) && !file_exists("$state/target-$id") && !file_exists(backupFormatJournalFile($id))) {
            return $id;
        }
    }
    throw new Problem('internal');
}

/**
 * backup.target_format {disk: <key>, mode: 'kopia', name, leftover_ok?: bool, wipe_uso?: bool} - on the user's
 * «format»: everything is looked at anew (the disk by the key the page showed - a disk that changed has another key
 * and is not found), the journal written, the job handed to atd. Nothing is written to any disk here.
 */
function backupTargetFormat(array $r): array
{
    $key = textField($r, 'disk');
    $mode = textField($r, 'mode');
    if (!preg_match('/^[0-9a-f]{32}$/D', $key) || !in_array($mode, ['kopia', 'files'], true)) {
        throw new Problem('bad_request');
    }
    if (!in_array($mode, FORMAT_MODES, true)) {
        throw new Problem('target_format_mode');            // the unencrypted mode: not built yet
    }
    $name = backupFormatName($r);
    $leftoverOk = optBool($r, 'leftover_ok');
    $wipeUso = optBool($r, 'wipe_uso');
    $ctx = backupFormatLookCtx();
    if (backupFormatRunning() !== null) {
        throw new Problem('target_format_running');
    }
    if ($busy = backupFormatBusy($ctx)) {
        throw new Problem($busy);
    }
    if (targetServerId($ctx) === null) {
        throw new Problem('target_no_server_id');
    }
    $targets = backupReadTargets($ctx['targets_file'] ?? null);
    if (count($targets) >= BACKUP_TARGETS_MAX) {
        throw new Problem('target_format_max', ['max' => (string) BACKUP_TARGETS_MAX]);
    }
    foreach ($targets as $t) {
        if (mb_strtolower((string) $t['name']) === mb_strtolower($name)) {
            throw new Problem('target_format_name_taken', ['name' => $name]);
        }
    }
    $row = null;
    foreach (targetDiskCandidates(true, $ctx) as $c) {
        if ($c['key'] === $key) {
            $row = $c;
        }
    }
    if ($row === null) {
        throw new Problem('target_format_changed');          // unplugged, or no longer what the page showed
    }
    if ($no = backupFormatRefusal($row, $leftoverOk, $wipeUso)) {
        throw new Problem($no[0], $no[1]);
    }
    $id = backupFormatNewId($targets, $ctx);
    $j = ['v' => 1, 'written_by' => 'Unraid Secretary Office (Mr. Backupsy, a new backup target)', 'id' => $id, 'result' => 'queued', 'stage' => null,
          'reason' => null, 'reason_params' => null, 'mode' => $mode, 'name' => $name, 'label' => 'USO-' . substr($id, 0, 4), 'fs_uuid' => null,
          'leftover_ok' => $leftoverOk, 'wipe_uso' => $wipeUso, 'wiped' => false, 'in_targets' => false,
          'created' => time(), 'started' => null, 'finished' => null, 'pid' => null, 'host' => hostname(),
          'disk' => ['by_id' => $row['by_id'], 'key' => $key, 'hint' => $row['hint'], 'size' => $row['size'], 'model' => trim($row['vendor'] . ' ' . $row['model']),
                     'serial_tail' => $row['serial_tail'], 'state' => $row['verdict']['state']]];
    backupFormatJournalWrite($j);
    try {
        ($GLOBALS['formatLaunch'] ?? 'hostLaunch')('backup-format', [PHP_BINARY, OFFICE_DIR . '/agent/agent.php', 'job', 'backup-format', $id]);
    } catch (Problem $p) {
        $j = ['result' => 'refused', 'reason' => $p->key, 'reason_params' => $p->params, 'finished' => time()] + $j;
        backupFormatJournalWrite($j);
        throw $p;
    }
    logLine("Mr. Backup: formatting a USB disk as backup target $id handed to at - " . backupFormatDiskWords($j['disk']));
    return ['ok' => true, 'id' => $id, 'job' => backupFormatView($j)];
}

/** A disk in the log's words: model, size, the serial's last four characters - never more */
function backupFormatDiskWords(array $disk): string
{
    return sprintf('%s, %.1f GB, serial …%s', ($disk['model'] ?? '') !== '' ? $disk['model'] : 'a disk', (int) ($disk['size'] ?? 0) / 1e9, (string) ($disk['serial_tail'] ?? ''));
}

/** backup.target_format_job {id} - the journal as it stands; a job that never started or is gone: interrupted */
function backupTargetFormatJob(array $r): array
{
    $id = textField($r, 'id');
    $j = backupFormatJournal($id) ?? throw new Problem('unknown_target', ['target' => $id]);
    $gone = (($j['result'] ?? '') === 'queued' && time() - (int) ($j['created'] ?? 0) >= 120) || (($j['result'] ?? '') === 'running' && !backupFormatAlive($j));
    if ($gone) {
        $j = ['result' => 'interrupted', 'finished' => time()] + $j;
        backupFormatJournalWrite($j);
        logLine("Mr. Backup: formatting for target $id was interrupted (its job is gone) at step " . ($j['stage'] ?? '-'));
    }
    return ['ok' => true, 'job' => backupFormatView($j)];
}

/** The engine's lock busy (a backup, the setup, a restore): the Problem's key, else null */
function backupFormatBusy(array $ctx): ?string
{
    $holder = backupLockHolder(dirname($ctx['state'] ?? BACKUP_DATA_DIR . '/state'));
    if ($holder === null && !backupSetupStatus()['running']) {
        return null;
    }
    return match (true) {
        backupSetupStatus()['running'] || ($holder['holder'] ?? '') === 'setup' => 'setup_running',
        ($holder['holder'] ?? '') === 'restore' => 'restore_running',
        default => 'backup_running',
    };
}

/**
 * The engine's lock for the formatting, like the let-go's and Mr. Restori's: state/lock opened for appending, taken
 * without waiting, touched, noted in state/lock-holder.json as {holder: backup, mode: format}. Busy: the key instead.
 *
 * @return resource|string
 */
function backupFormatLockTake(array $ctx): mixed
{
    if ($busy = backupFormatBusy($ctx)) {
        return $busy;
    }
    $state = $ctx['state'] ?? BACKUP_DATA_DIR . '/state';
    if (!is_dir($state)) {
        @mkdir($state, 0700, true);
    }
    $file = "$state/lock";
    $h = is_link($file) || is_link($state) ? false : @fopen($file, 'a');
    if (!$h) {
        return 'backup_running';
    }
    if (!flock($h, LOCK_EX | LOCK_NB)) {
        fclose($h);
        return backupFormatBusy($ctx) ?? 'backup_running';
    }
    @touch($file);
    try {
        writeAtomic("$state/lock-holder.json", jsonEncode(['holder' => 'backup', 'mode' => 'format', 'what' => '', 'run' => '',
            'pid' => getmypid(), 'started' => time(), 'version' => AGENT_VERSION]), 0600, 0, 0);
    } catch (Throwable $e) {
        logLine('Mr. Backup: could not note the lock\'s holder: ' . $e->getMessage());        // the lock itself stays the truth
    }
    return $h;
}

function backupFormatLockRelease(mixed $h, array $ctx): void
{
    $note = ($ctx['state'] ?? BACKUP_DATA_DIR . '/state') . '/lock-holder.json';
    if ((int) (readJson($note)['pid'] ?? 0) === getmypid()) {
        @unlink($note);
    }
    if (is_resource($h)) {
        flock($h, LOCK_UN);
        fclose($h);
    }
}

/** The RAM marker for agent.sh's array stop ("<pid> <id>"), gone at the job's end */
function backupFormatMarker(?string $id): void
{
    $file = ($GLOBALS['formatRunDir'] ?? RUN_DIR) . '/format.open';
    if ($id === null) {
        @unlink($file);
        return;
    }
    try {
        @mkdir(dirname($file), 0700, true);
        writeAtomic($file, getmypid() . " $id\n", 0600, 0, 0);
    } catch (Throwable $e) {
        logLine('Mr. Backup: could not write ' . basename($file) . ': ' . $e->getMessage());
    }
}

/**
 * php agent.php job backup-format <id> - run by the host's atd (backupTargetFormat()). Takes the engine's lock or is
 * refused (busy - exit 75, nothing touched), formats, gives the lock back whatever happens.
 */
function backupFormatJob(array $args): int
{
    $id = (string) ($args[0] ?? '');
    $j = backupFormatJournal($id);
    if ($j === null || ($j['result'] ?? '') !== 'queued') {
        logLine('Mr. Backup: job backup-format - nothing to do (no such formatting queued)');       // atd's output goes nowhere: the log says it
        return 1;
    }
    $ctx = backupFormatLookCtx();
    $lock = backupFormatLockTake($ctx);
    if (!is_resource($lock)) {
        backupFormatJournalWrite(['result' => 'refused', 'reason' => $lock, 'finished' => time()] + $j);
        logLine("Mr. Backup: formatting for target $id refused ($lock)");
        return 75;
    }
    $j = ['result' => 'running', 'started' => time(), 'pid' => getmypid()] + $j;
    backupFormatJournalWrite($j);
    backupFormatMarker($id);
    try {
        backupFormatRun($j, $ctx);
        $j = ['result' => 'done', 'finished' => time()] + $j;
        backupFormatJournalWrite($j);
        logLine("Mr. Backup: target $id - its USB disk is formatted ({$j['label']}) and in targets.ini; the repository comes next");
        return 0;
    } catch (Throwable $e) {
        $j = ['result' => 'failed', 'reason' => $e instanceof Problem ? $e->key : 'internal',
              'reason_params' => $e instanceof Problem ? $e->params : ['detail' => mb_substr($e->getMessage(), 0, 300)], 'finished' => time()] + $j;
        backupFormatJournalWrite($j);
        logLine("Mr. Backup: formatting for target $id failed at step " . ($j['stage'] ?? '-') . ': ' . ($e instanceof Problem ? $e->key . ' ' . jsonEncode($e->params) : $e->getMessage())
            . (($j['wiped'] ?? false) ? '' : ' - nothing was written to the disk'));
        return 1;
    } finally {
        backupFormatLockRelease($lock, $ctx);
        backupFormatMarker(null);
    }
}

/** Whether a path is the device (or, in the tests, the file) a handle has open: the same device number, the same inode */
function backupFormatSame(string $node, array $pin): bool
{
    clearstatcache(true, $node);
    $st = @stat($node);
    return $st !== false && $st['rdev'] === $pin['rdev'] && ($pin['rdev'] !== 0 || ($st['dev'] === $pin['dev'] && $st['ino'] === $pin['ino']));
}

/** One of the formatting's tools; a failure ends it (the step in the Problem, what the tool said in the log only) */
function backupFormatTool(array $cmd, int $wait, string $step, array $ctx, bool $must = true): int
{
    if (targetTestRun() && !isset($ctx['bin'])) {
        throw new Problem('internal');                      // a test never reaches a real tool
    }
    $cmd[0] = targetBin($cmd[0], $ctx);
    [$exit, $out, $err] = run($cmd, $wait);
    if ($exit !== 0 && $must) {
        logLine('Mr. Backup: formatting - ' . basename($cmd[0]) . " ended with $exit: " . mb_substr(trim("$err $out"), 0, 300));
        throw new Problem('target_format_failed', ['step' => $step]);
    }
    return $exit;
}

/**
 * The formatting itself, under the engine's lock (backupFormatJob()). $j: its journal, written at every step.
 * Refuses with a Problem before anything is written whenever the disk is not, to the last signature, what the page
 * showed (the race guard, this file's head).
 */
function backupFormatRun(array &$j, array $ctx): void
{
    $id = (string) $j['id'];
    $label = (string) $j['label'];
    $save = function (array $set) use (&$j): void {
        $j = $set + $j;
        backupFormatJournalWrite($j);
    };
    $save(['stage' => 'check']);
    if (!in_array($j['mode'] ?? null, FORMAT_MODES, true)) {
        throw new Problem('target_format_mode');
    }
    $byId = (string) ($j['disk']['by_id'] ?? '');
    $link = targetDevDisk($ctx) . "/by-id/$byId";
    if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._:+@-]{0,199}$/D', $byId) || !is_link($link)) {
        throw new Problem('target_format_gone');
    }
    // 1. opened once, locked; the handle is the disk from here on
    $h = @fopen($link, 'rb');
    if (!is_resource($h)) {
        throw new Problem('target_format_gone');
    }
    $mount = null;
    $busy = null;
    try {
        $pin = fstat($h);
        if ($pin === false || (!isset($ctx['dev_root']) && ($pin['mode'] & 0170000) !== 0060000)) {
            throw new Problem('target_format_gone');
        }
        if (!flock($h, LOCK_EX | LOCK_NB)) {
            throw new Problem('target_format_busy');
        }
        $node = @realpath($link);
        $name = is_string($node) ? basename($node) : '';
        if (!is_string($node) || $node !== targetDevNode($name, $ctx) || !backupFormatSame($node, $pin)) {
            throw new Problem('target_format_changed');
        }
        // 2./3. the disk asked again, through the handle
        $d = null;
        foreach (targetUsbDisks($ctx) as $u) {
            if ($u['name'] === $name) {
                $d = $u;
            }
        }
        if ($d === null || targetDiskById($name, $ctx) !== $byId) {
            throw new Problem('target_format_changed');
        }
        if ($no = targetDiskExcluded($d, targetDiskFacts($ctx), $ctx)) {
            throw new Problem('target_format_excluded', ['why' => $no['why']]);
        }
        $v = targetDiskVerdict($d, $ctx, $h);
        if (!hash_equals((string) ($j['disk']['key'] ?? ''), targetDiskKey($d, $byId, $v)) || !backupFormatSame($node, $pin)) {
            throw new Problem('target_format_changed');
        }
        if ($no = backupFormatRefusal(['offered' => true, 'verdict' => $v], ($j['leftover_ok'] ?? null) === true, ($j['wipe_uso'] ?? null) === true)) {
            throw new Problem($no[0], $no[1]);
        }
        if (targetServerId($ctx) === null) {
            throw new Problem('target_no_server_id');
        }
        $targets = backupReadTargets($ctx['targets_file'] ?? null);
        if (isset($targets[$id]) || count($targets) >= BACKUP_TARGETS_MAX) {
            throw new Problem('target_format_max', ['max' => (string) BACKUP_TARGETS_MAX]);
        }
        $write = function (array $cmd, int $wait, string $step, bool $must = true) use ($node, $pin, $ctx): int {
            if (!backupFormatSame($node, $pin)) {
                throw new Problem('target_format_gone');           // pulled: its name is gone, and no other disk has it
            }
            return backupFormatTool($cmd, $wait, $step, $ctx, $must);
        };
        $partNode = function () use ($name, $ctx): ?string {
            $sys = ($ctx['sys_block'] ?? '/sys/class/block') . "/$name";
            $kids = array_values(array_filter(@scandir($sys) ?: [], fn ($e) => $e[0] !== '.' && is_file("$sys/$e/partition")));
            return count($kids) === 1 && preg_match('/^[a-z][a-z0-9]{1,20}$/D', $kids[0]) && trim((string) @file_get_contents("$sys/{$kids[0]}/partition")) === '1'
                ? targetDevNode($kids[0], $ctx) : null;
        };
        // 4. from here the disk is written to
        logLine("Mr. Backup: target $id - formatting " . backupFormatDiskWords($j['disk']) . " (it was: {$v['state']})");
        $save(['stage' => 'wipe', 'wiped' => true]);
        foreach (array_filter($d['parts'], fn ($p) => $p['part']) as $p) {
            $write(['wipefs', '-a', targetDevNode($p['name'], $ctx)], 120, 'wipe');           // the office's own old partition (uso, unfinished)
        }
        $write(['wipefs', '-a', $node], 120, 'wipe');             // refuses a device in use
        $save(['stage' => 'partition']);
        $write(['sgdisk', '--zap-all', $node], 120, 'partition', false);          // what is left of an old table, the backup at the disk's end too
        $write(['sgdisk', '-n', '1:0:0', '-t', '1:8300', '-c', "1:$label", $node], 120, 'partition');
        $write(['partprobe', $node], 60, 'partition', false);
        $part = null;
        for ($until = hrtime(true) + 20e9; ($part = $partNode()) === null || !file_exists($part);) {
            if (hrtime(true) > $until) {
                throw new Problem('target_format_failed', ['step' => 'partition']);
            }
            usleep(250000);
        }
        $save(['stage' => 'mkfs']);
        $write(['wipefs', '-a', $part], 120, 'mkfs');              // what an older filesystem at the same place left
        $write(['mkfs.xfs', '-f', '-L', $label, $part], 1800, 'mkfs');
        $probe = targetDiskProbe($part, $ctx);
        $x = $probe !== null && count($probe['sigs']) === 1 ? $probe['sigs'][0] : null;
        if ($x === null || $x['type'] !== 'xfs' || $x['label'] !== $label || !preg_match('/^[0-9A-Fa-f-]{4,64}$/D', $x['uuid'])) {
            throw new Problem('target_format_failed', ['step' => 'mkfs']);
        }
        $uuid = $x['uuid'];
        $save(['stage' => 'marker', 'fs_uuid' => $uuid]);
        // the lock on the disk let go (udev left it alone meanwhile): its links are made now - the handle stays open
        flock($h, LOCK_UN);
        backupFormatTool(['udevadm', 'trigger', '--action=change', "--sysname-match=$name*"], 30, 'marker', $ctx, false);
        backupFormatTool(['udevadm', 'settle', '--timeout=20'], 40, 'marker', $ctx, false);
        for ($until = hrtime(true) + 20e9; ($found = targetPartition($uuid, $ctx)) === null || @realpath($part) !== $found;) {
            if (hrtime(true) > $until) {
                throw new Problem('target_format_failed', ['step' => 'marker']);
            }
            usleep(250000);
        }
        // mounted by the office itself, as every later use of the target does; the marker and the repository's folder
        $busy = targetBusyTake($id, $ctx) ?? throw new Problem('target_format_failed', ['step' => 'marker']);
        $mount = targetMount($id, $uuid, false, $ctx);
        targetMarkerWrite($id, $mount, null, $ctx);
        $repo = "$mount/" . TARGET_REPO_DIR;
        if (!is_dir($repo) && !@mkdir($repo, 0700)) {
            throw new Problem('target_format_failed', ['step' => 'marker']);
        }
        $marker = targetMarkerRead($mount);
        if ($marker === null || targetMarkerWhose($marker, $id, $ctx) !== 'mine') {
            throw new Problem('target_format_failed', ['step' => 'marker']);
        }
        $clean = targetUnmount($id, $ctx);
        $mount = null;
        targetBusyFree($busy);
        $busy = null;
        if (!$clean) {
            throw new Problem('target_format_failed', ['step' => 'marker']);           // not written out for sure: not a target yet
        }
        // LAST: the target in targets.ini - a formatting that failed anywhere above leaves no target behind
        $save(['stage' => 'target']);
        $keys = ['kind' => 'usb', 'mode' => 'kopia', 'name' => (string) $j['name'], 'created' => date('Y-m-d\TH:i'), 'config' => targetKopiaConfig($id),
                 'fs_uuid' => $uuid, 'disk_hint' => targetDiskHint($byId)];
        if (!backupTargetSet($id, $keys, $ctx['targets_file'] ?? null)) {
            throw new Problem('target_format_write', ['path' => 'targets.ini']);
        }
        $t = backupReadTargets($ctx['targets_file'] ?? null)[$id] ?? null;
        if ($t === null || !in_array($t['problem'], [null, 'no_repo'], true)) {
            throw new Problem('target_format_write', ['path' => 'targets.ini']);
        }
        $save(['in_targets' => true]);
    } finally {
        if ($mount !== null) {
            targetUnmount($id, $ctx);
        }
        targetBusyFree($busy);
        flock($h, LOCK_UN);
        fclose($h);
    }
}

// ===================================================================== for his page: the targets, the plugged disks

/**
 * The backup targets of targets.ini for his page - state files and device links only, never a look at a disk: what
 * each is, where its copies lie (`level`: usb | offsite | local - a folder by its path), whether its disk is plugged
 * in, what the engine noted of the disk (targetDiskState()) and of its last step (state/target-<id>/result.json).
 *
 * @return list<array<string, mixed>>
 */
function backupTargetsState(?array $ctx = null): array
{
    $ctx ??= backupFormatCtx();
    $state = $ctx['state'] ?? BACKUP_DATA_DIR . '/state';
    $rows = [];
    foreach (backupReadTargets($ctx['targets_file'] ?? null) as $id => $t) {
        $id = (string) $id;
        $kind = (string) ($t['kind'] ?? '');
        $usb = $kind === 'usb';
        $path = (string) ($t['path_host'] ?? '');
        $res = is_link("$state/target-$id/result.json") ? null : readJson("$state/target-$id/result.json");
        $res = is_array($res) && ($res['v'] ?? null) === 1 && ($res['id'] ?? null) === $id ? $res : null;
        $rows[] = ['id' => $id, 'name' => (string) $t['name'], 'kind' => $kind, 'mode' => (string) ($t['mode'] ?? ''), 'ok' => (bool) $t['ok'], 'problem' => $t['problem'],
                   'created' => (string) ($t['created'] ?? ''), 'label' => $usb ? 'USO-' . substr($id, 0, 4) : null, 'disk_hint' => $usb ? (string) ($t['disk_hint'] ?? '') : null,
                   'level' => match (true) {
                       $usb, $kind === 'folder' && str_starts_with($path, '/mnt/disks/') => 'usb',
                       $kind === 's3', $kind === 'folder' && str_starts_with($path, '/mnt/remotes/') => 'offsite',
                       default => 'local',
                   },
                   'present' => $usb && ($t['mode'] ?? '') === 'kopia' ? targetPartition((string) ($t['fs_uuid'] ?? ''), $ctx) !== null : null,
                   'disk' => $usb ? targetDiskState($id, $ctx) : null,
                   'last' => $res === null ? null : ['result' => (string) ($res['result'] ?? ''), 'why' => is_string($res['why'] ?? null) ? $res['why'] : null,
                                                     'finished' => (int) ($res['finished'] ?? 0), 'first_done' => ($res['first_done'] ?? null) === true]];
    }
    return $rows;
}

/** The «seen» list of plugged USB disks (concept §8.11: in the data folder, never RAM - else every reboot made every disk new) */
function backupUsbSeenFile(): string
{
    return backupFormatDir() . '/devs-seen.json';
}

/**
 * The USB disks plugged in that could become a target, for his page - sysfs names and device links only (no process,
 * no disk read; a disk asleep stays asleep): `new` marks one this server has not seen before. The first look ever
 * takes everything plugged in as seen (an update never calls old disks new). $ack (the user opened the list of
 * disks): everything plugged in now counts as seen. The list keeps what it knew of disks unplugged (at most 200).
 *
 * @return array{plugged: list<array{hint: string, model: string, size: int, new: bool, target: ?string}>}
 */
function backupUsbSeen(bool $ack = false, ?array $ctx = null): array
{
    $ctx ??= backupFormatCtx();
    $file = backupUsbSeenFile();
    $old = is_link($file) ? null : readJson($file);
    $first = !is_array($old) || ($old['v'] ?? null) !== 1 || !is_array($old['seen'] ?? null);
    $seen = $first ? [] : array_filter($old['seen'], fn ($v, $k) => is_int($v) && preg_match('/^usb-[0-9a-f]{12}$/D', (string) $k), ARRAY_FILTER_USE_BOTH);
    $new = $first ? [] : array_filter((array) ($old['new'] ?? []), fn ($v, $k) => is_int($v) && preg_match('/^usb-[0-9a-f]{12}$/D', (string) $k), ARRAY_FILTER_USE_BOTH);
    $plugged = targetUsbPlugged($ctx);
    $before = [$seen, $new];
    foreach ($plugged as $hint => $p) {
        if (!isset($seen[$hint])) {
            $seen[$hint] = time();
            if (!$first) {
                $new[$hint] = time();
            }
        }
    }
    $new = $ack ? [] : array_intersect_key($new, $plugged);          // unplugged before anyone looked: no longer news
    if ($first || $before !== [$seen, $new]) {
        arsort($seen);
        try {
            if (!is_dir(dirname($file))) {
                @mkdir(dirname($file), 0700, true);
            }
            writeAtomic($file, jsonEncode(['v' => 1, 'seen' => array_slice($seen, 0, 200, true), 'new' => $new]), 0600, 0, 0);
        } catch (Throwable $e) {
            logLine('Mr. Backup: could not write ' . basename($file) . ': ' . $e->getMessage());
        }
    }
    $hints = [];
    foreach (backupReadTargets($ctx['targets_file'] ?? null) as $id => $t) {
        if (($t['disk_hint'] ?? '') !== '') {
            $hints[(string) $t['disk_hint']] = (string) $id;
        }
    }
    $out = [];
    foreach ($plugged as $hint => $p) {
        $out[] = ['hint' => $hint, 'model' => $p['model'], 'size' => $p['size'], 'new' => isset($new[$hint]) && !isset($hints[$hint]), 'target' => $hints[$hint] ?? null];
    }
    return ['plugged' => $out];
}

/** Once a minute: a USB disk plugged in or pulled - his state gets it (the page's «new disk» note); the new state or null */
function backupUsbTick(?float $now = null): ?array
{
    static $last = 0.0;
    static $was = null;
    $now ??= hrtime(true) / 1e9;
    if ($now - $last < FORMAT_SEEN_EVERY || !is_array($GLOBALS['backup'] ?? null) || !($GLOBALS['backup']['found'] ?? false)) {
        return null;
    }
    $last = $now;
    $usb = backupUsbSeen();
    if ($was !== null && $was === $usb) {
        return null;
    }
    $first = $was === null;
    $was = $usb;
    if ($first && ($GLOBALS['backup']['usb'] ?? null) === $usb) {
        return null;
    }
    $GLOBALS['backup'] = ['usb' => $usb, 'targets' => backupTargetsState()] + $GLOBALS['backup'];
    writeAtomic(deskFile('backup'), jsonEncode($GLOBALS['backup']));
    return $GLOBALS['backup'];
}
