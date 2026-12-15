<?php
declare(strict_types=1);

/*
 * A new backup target on a USB disk: the look at the disks and the formatting (release 2.0.0 piece 4, concept §5).
 * The rules of «who is offered» and «what is empty» live in agent/lib/targetdisk.php; here are Mr. Backupsy's actions
 * and the one job that ever writes to a disk the office does not know yet.
 *
 *   backup.target_disks {wake?, hint?}  the USB disks, each with why it is not offered or with its verdict and its `key`
 *   backup.target_format {disk, hint?, mode, name, leftover_ok?, wipe_uso?}
 *                                     checks everything anew, writes the journal (`queued`) and hands
 *                                     `php agent.php job backup-format <id>` to atd - never the agent's child
 *   backup.target_format_job {id}     the journal as the page shows it; a job that is gone is written down as interrupted
 *   backup.target_remove {id}         takes a target out of targets.ini - nothing on its disk or in its folder is touched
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
 *   3. on that handle the disk is asked again: its by-id name, the USB port, size, model, serial, every signature on it
 *      and on each partition, where a first partition usually begins, the first 16 MiB and the last MiB (of a disk that
 *      is not zeros: the hash of what was read) - the key the page sent must come out the same, and nothing of the
 *      «never offered» list may have become true (mounted, held, open in another process, a pool's, a VM's, a target).
 *      Anything else: refused, nothing written. (The signatures are asked by the node's path, not through the handle:
 *      the device number of that path is compared with the handle's before and after.)
 *   A job that starts later than FORMAT_QUEUE_MAX after the click does nothing (the user's word was for then).
 *   4. only then `wipefs -a` (which itself refuses a device in use), a new GPT with ONE partition, XFS labelled
 *      USO-<first 4 of the target's id>.
 * No typed serial. The log names model, size and the serial's last four characters only.
 *
 * Kopia mode (plain XFS, the repository's folder kopia/, the marker .uso-target.json - exactly what the
 * Consultant's «create» and the engine expect of a target's disk, agent/lib/targetdisk.php): the disk ends as a target
 * in targets.ini without a repository yet (`no_repo`) - the Consultant creates it next.
 * Files mode (unencrypted, engine 2.92): the same disk, the same steps; the marker names this server's folder, the empty
 * folder lies on the disk, and the target is whole at once. Built and tested, not offered: nothing writes such copies
 * yet, so the page never hears of it (`modes`) and the API and the job refuse it (target_format_mode) - but for a
 * tester who, as root on the server, made the switch RUN_DIR/format-files.test (RAM: gone at the next restart).
 *
 * Nothing it does can keep the engine's lock (release 2.0.0, piece 5): the disk's work is done apart (runApart(): a child
 * that has given up the lock's handle and the target's), and the job itself only waits - with a limit for every step.
 * A tool or a child that SIGKILL does not end (it waits in the kernel for a USB bridge that stalls) is left behind: the
 * formatting has failed, the lock is given back, the journal names the process (`left`). Can it still write?
 *   - Not to another disk: what it has open is that disk's kernel device, not a name - and the name is given to no other
 *     disk for as long as it has it open.
 *   - Not to a new use of this one: a process with SIGKILL pending never comes back to its own code, so it starts no
 *     further write; the one it waits in ends with it. Until it is gone this disk (by its by-id name, at any port) is
 *     never offered and never formatted (backupFormatLookCtx() `held`), it keeps the disk's lock (flock), and it is
 *     no target: targets.ini is written last. Process gone = nothing of it can reach the disk any more.
 *
 * A formatting that did not end (the array stopped - agent.sh's TERM ends the running tool and the job gives the lock
 * back -, a pulled cable, a reboot) leaves its journal with `wiped`: the disk as it left it is recognised (verdict
 * `unfinished`) and may simply be formatted again - as long as it was looked at and nothing at all is on it.
 * $GLOBALS['formatCtx'], ['formatDir'], ['formatLaunch']: the tests' own places and stand-ins.
 */

const FORMAT_MODES    = ['kopia'];                  // what the page offers; 'files' (unencrypted) comes here when its copies are written
const FORMAT_STAGES   = ['check', 'wipe', 'partition', 'mkfs', 'marker', 'target'];
const FORMAT_JOURNALS = 30;                         // journals looked at for a formatting that did not end
const FORMAT_SEEN_EVERY = 60.0;                     // s: the tick's look at the plugged USB disks (sysfs names only)
const FORMAT_QUEUE_MAX = 300;                       // s: a queued job older than this never formats (atd down, a clock step)
const FORMAT_LEFTOVER  = true;                      // the ONE switch: may a `leftover` disk be formatted on the user's own word at all?

/** The modes a formatting takes right now: what is offered, and 'files' while root's test switch lies in RUN_DIR (a plain file, root's alone) */
function backupFormatModes(): array
{
    $file = ($GLOBALS['formatRunDir'] ?? RUN_DIR) . '/format-files.test';
    clearstatcache(true, $file);
    $st = @lstat($file);
    $on = $st !== false && ($st['mode'] & 0170000) === 0100000 && $st['uid'] === (targetTestRun() ? posix_getuid() : 0) && ($st['mode'] & 0022) === 0;
    return $on ? [...FORMAT_MODES, 'files'] : FORMAT_MODES;
}

/** May a disk that is neither empty nor recognised (`leftover`) be formatted on the user's word? (the one switch; the tests') */
function backupFormatLeftoverAllowed(): bool
{
    return (bool) ($GLOBALS['formatLeftover'] ?? FORMAT_LEFTOVER);
}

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

/** Is a journal's job alive? (its pid running exactly this job - a pid given to another process later is not it) */
function backupFormatAlive(array $j): bool
{
    $pid = (int) ($j['pid'] ?? 0);
    $cmd = $pid > 1 ? ' ' . str_replace("\0", ' ', (string) @file_get_contents("/proc/$pid/cmdline", false, null, 0, 4096)) : '';
    return str_contains($cmd, 'agent.php job backup-format ' . ($j['id'] ?? '?') . ' ');
}

/**
 * A formatting under way: queued (for at most 2 min) or running and alive - its journal, else null. The queue's age
 * is wall-clock time on purpose: it is compared across processes (the click's agent, the job, the page's poll), and
 * the monotonic clock is no common one - a clock step can only make a queued job look dead early (then it refuses).
 */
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

/** The context of a look: the tests' places, the formattings of this server that did not end, and the disks one of their processes still hangs in */
function backupFormatLookCtx(): array
{
    $held = [];
    foreach (backupFormatJournals() as $j) {
        foreach (array_filter((array) ($j['left'] ?? []), 'is_array') as $p) {
            if (backupFormatLeftAlive($p) && is_string($j['disk']['by_id'] ?? null)) {
                $held[$j['disk']['by_id']] = (string) ($p['tool'] ?? '?');
            }
        }
    }
    return backupFormatCtx() + ['held' => $held, 'journals' => array_values(array_filter(backupFormatJournals(),
        fn ($j) => ($j['wiped'] ?? null) === true && ($j['result'] ?? '') !== 'done' && ($j['in_targets'] ?? null) !== true))];
}

/** A process as a journal names it: its pid, when it started (clock ticks since the boot) and the boot - null: gone, or no /proc */
function backupFormatLeftNote(int $pid, string $tool): ?array
{
    $st = (string) @file_get_contents("/proc/$pid/stat", false, null, 0, 1024);
    $f = explode(' ', substr($st, (int) strrpos($st, ')') + 2));
    return $st === '' || in_array($f[0], ['Z', 'X'], true) ? null
        : ['pid' => $pid, 'start' => (string) ($f[19] ?? ''), 'boot' => trim((string) @file_get_contents('/proc/sys/kernel/random/boot_id')), 'tool' => basename($tool)];
}

/** Is a process a journal left behind still there - exactly that one, in this boot? */
function backupFormatLeftAlive(array $p): bool
{
    $now = backupFormatLeftNote((int) ($p['pid'] ?? 0), '');
    return $now !== null && $now['start'] === ($p['start'] ?? null) && $now['boot'] === ($p['boot'] ?? null);
}

/** A row of targetDiskCandidates() as the page gets it (the kernel's facts and the by-id name stay here) */
function backupFormatDiskView(array $row): array
{
    return array_diff_key($row, ['disk' => 1, 'by_id' => 1]);
}

/** A request's optional disk hint (the list's `hint`), '' without */
function backupFormatHint(array $r): string
{
    $hint = optText($r, 'hint');
    if ($hint !== '' && !preg_match('/^usb-[0-9a-f]{12}$/D', $hint)) {
        throw new Problem('bad_request');
    }
    return $hint;
}

/**
 * backup.target_disks {wake?, hint?} - the USB disks for «a new backup target». A click, never the tick: lsblk, and
 * for every disk that may be offered a read-only look at its signatures. A disk Unraid calls spun down is not read
 * without `wake: true` (`asleep`) - with `hint` only that one disk is woken, the others stay asleep. What is plugged
 * in now counts as seen from here on (the «new disk» note ends). `leftover_allowed`: the one switch for the
 * `leftover` state - false: the page never offers such a disk (and the formatting refuses it whatever is sent).
 */
function backupTargetDisks(array $r): array
{
    $ctx = backupFormatLookCtx();
    $hint = backupFormatHint($r);
    $wake = optBool($r, 'wake');
    $disks = array_map('backupFormatDiskView', targetDiskCandidates($wake && $hint !== '' ? $hint : $wake, $ctx));
    backupUsbSeen(true);
    return ['ok' => true, 'disks' => $disks, 'modes' => FORMAT_MODES, 'min_bytes' => TARGET_MIN_BYTES, 'leftover_allowed' => backupFormatLeftoverAllowed(),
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

/**
 * Why a looked-at disk may not be formatted with what the request says - null: it may. `leftover` and the office's own
 * disk need the user's word for exactly that state (target_format_confirm - the page asks with that state's own
 * sentence); `leftover` not at all while its switch is off.
 */
function backupFormatRefusal(array $row, bool $leftoverOk, bool $wipeUso): ?array
{
    if (!$row['offered']) {
        return ['target_format_excluded', ['why' => (string) ($row['why'] ?? ($row['asleep'] ? 'asleep' : 'unknown'))]];
    }
    $state = (string) ($row['verdict']['state'] ?? 'unreadable');
    return match (true) {
        !in_array($state, TARGET_FORMAT_STATES, true), $state === 'leftover' && !backupFormatLeftoverAllowed() => ['target_format_not_empty', ['state' => $state]],
        $state === 'leftover' && !$leftoverOk, $state === 'uso' && !$wipeUso => ['target_format_confirm', ['state' => $state]],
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
 * backup.target_format {disk: <key>, hint?, mode: 'kopia' ('files': backupFormatModes()), name, leftover_ok?: bool, wipe_uso?: bool} - on the user's
 * «format»: everything is looked at anew (the disk by the key the page showed - a disk that changed has another key
 * and is not found), the journal written, the job handed to atd. Nothing is written to any disk here.
 * No sleeping disk is woken for it but the one the page names by its `hint` (never the other USB disks).
 */
function backupTargetFormat(array $r): array
{
    $key = textField($r, 'disk');
    $mode = textField($r, 'mode');
    if (!preg_match('/^[0-9a-f]{32}$/D', $key) || !in_array($mode, ['kopia', 'files'], true)) {
        throw new Problem('bad_request');
    }
    if (!in_array($mode, backupFormatModes(), true)) {
        throw new Problem('target_format_mode');            // the unencrypted mode: not offered yet
    }
    $name = backupFormatName($r);
    $leftoverOk = optBool($r, 'leftover_ok');
    $wipeUso = optBool($r, 'wipe_uso');
    $hint = backupFormatHint($r);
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
    foreach ($hint !== '' ? [false, $hint] : [false] as $wake) {           // first what is awake anyway; then, asleep, only the disk meant
        foreach ($row === null ? targetDiskCandidates($wake, $ctx) : [] as $c) {
            if ($c['key'] === $key) {
                $row = $c;
            }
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
 * The engine's lock for the formatting (and for taking a target out of targets.ini), like the let-go's and Mr.
 * Restori's: state/lock opened for appending, taken without waiting, touched, noted in state/lock-holder.json as
 * {holder: backup, mode: format}. Busy: the key instead.
 *
 * @return resource|string
 */
function backupFormatLockTake(array $ctx, string $mode = 'format'): mixed
{
    if ($busy = backupFormatBusy($ctx)) {
        return $busy;
    }
    $state = $ctx['state'] ?? BACKUP_DATA_DIR . '/state';
    if (!is_dir($state)) {
        @mkdir($state, 0700, true);
    }
    $file = "$state/lock";
    $h = is_link($file) || is_link($state) ? false : @fopen($file, 'ae');        // close-on-exec: no tool the job runs inherits the pool's lock file
    if (!$h) {
        return 'backup_running';
    }
    if (!flock($h, LOCK_EX | LOCK_NB)) {
        fclose($h);
        return backupFormatBusy($ctx) ?? 'backup_running';
    }
    @touch($file);
    try {
        writeAtomic("$state/lock-holder.json", jsonEncode(['holder' => 'backup', 'mode' => $mode, 'what' => '', 'run' => '',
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
 * refused (busy - exit 75, nothing touched), formats, gives the lock back whatever happens. A job that starts long
 * after the click (atd was down, the clock stepped) does nothing: the user's word was for then. TERM (agent.sh at
 * the array stop), INT and HUP end the running tool and the job the ordinary way - the journal says `interrupted`,
 * the lock, its note and the RAM marker are given back (no child is left holding a file on the pool).
 */
function backupFormatJob(array $args): int
{
    $id = (string) ($args[0] ?? '');
    $j = backupFormatJournal($id);
    if ($j === null || ($j['result'] ?? '') !== 'queued') {
        logLine('Mr. Backup: job backup-format - nothing to do (no such formatting queued)');       // atd's output goes nowhere: the log says it
        return 1;
    }
    $age = time() - (int) ($j['created'] ?? 0);              // wall clock: the click was another process's (backupFormatRunning())
    if ($age > FORMAT_QUEUE_MAX || $age < -60) {
        backupFormatJournalWrite(['result' => 'refused', 'reason' => 'target_format_stale', 'finished' => time()] + $j);
        logLine("Mr. Backup: formatting for target $id refused - its job started $age s after the click (nothing was written to the disk)");
        return 1;
    }
    $ctx = backupFormatLookCtx();
    $GLOBALS['formatStop'] = false;
    $signals = [];
    $async = null;
    if (function_exists('pcntl_signal') && function_exists('pcntl_async_signals')) {
        $async = pcntl_async_signals(true);
        foreach ([SIGTERM, SIGINT, SIGHUP] as $sig) {
            $signals[$sig] = pcntl_signal_get_handler($sig);
            pcntl_signal($sig, function (): void {
                $GLOBALS['formatStop'] = true;               // the tool's loop and the steps between the tools look at it
            });
        }
    }
    $lock = $busy = null;
    $close = $GLOBALS['runApartClose'] ?? [];
    try {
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
            // held by this process alone: whoever works on the disk gives both up at once
            $busy = targetBusyTake($id, $ctx) ?? throw new Problem('target_format_failed', ['step' => 'check']);
            $GLOBALS['runApartClose'] = [...$close, $lock, $busy];
            backupFormatApart($id, $ctx);
            $j = backupFormatJournal($id) ?? $j;
            $j = ['result' => 'done', 'finished' => time()] + $j;
            backupFormatJournalWrite($j);
            logLine("Mr. Backup: target $id - its USB disk is formatted ({$j['label']}) and in targets.ini" . (($j['mode'] ?? '') === 'kopia' ? '; the repository comes next' : ', unencrypted'));
            return 0;
        } catch (Throwable $e) {
            $j = backupFormatJournal($id) ?? $j;                // how far it came
            $stopped = $e instanceof Problem && $e->key === 'target_format_interrupted';
            $j = ['result' => $stopped ? 'interrupted' : 'failed', 'reason' => $e instanceof Problem ? $e->key : 'internal',
                  'reason_params' => $e instanceof Problem ? $e->params : ['detail' => mb_substr($e->getMessage(), 0, 300)], 'finished' => time()] + $j;
            backupFormatJournalWrite($j);
            logLine("Mr. Backup: formatting for target $id " . ($stopped ? 'was stopped from outside' : 'failed') . ' at step ' . ($j['stage'] ?? '-') . ': '
                . ($e instanceof Problem ? $e->key . ' ' . jsonEncode($e->params) : $e->getMessage()) . (($j['wiped'] ?? false) ? '' : ' - nothing was written to the disk'));
            return 1;
        }
    } finally {
        $GLOBALS['runApartClose'] = $close;
        if (is_resource($busy)) {
            targetBusyFree($busy);
            if ((backupFormatJournal($id)['in_targets'] ?? null) !== true) {
                $dir = ($ctx['state'] ?? BACKUP_DATA_DIR . '/state') . "/target-$id";          // no target came of it: nothing of it stays
                @unlink("$dir/busy");
                @rmdir($dir);
            }
        }
        if (is_resource($lock)) {
            backupFormatLockRelease($lock, $ctx);
            backupFormatMarker(null);
        }
        foreach ($signals as $sig => $was) {
            pcntl_signal($sig, $was);
        }
        if ($async !== null) {
            pcntl_async_signals($async);
        }
        $GLOBALS['formatStop'] = false;
    }
}

/**
 * The formatting's work on the disk, done apart (runApart()): this process holds the locks and waits. Asked to end (TERM),
 * it hands that on - the child ends its tool and says so -; a child that answers nothing for FORMAT_APART seconds beyond
 * what it announced, or not within FORMAT_STOP seconds of being asked to end, is ended - or left behind, and noted.
 */
const FORMAT_APART = 120;
const FORMAT_STOP  = 15;

function backupFormatApart(string $id, array $ctx): void
{
    $asked = null;
    $note = function (array $left) use ($id): void {
        $j = backupFormatJournal($id);
        if ($left && $j !== null) {
            backupFormatJournalWrite(['left' => [...(array) ($j['left'] ?? []), ...$left]] + $j);
            logLine("Mr. Backup: formatting for target $id - left behind, waiting in the kernel: " . implode(', ', array_map(fn ($p) => "{$p['tool']} (PID {$p['pid']})", $left)) . ' - its disk is not offered until it is gone');
        }
    };
    $GLOBALS['formatLeft'] = [];
    try {
        runApart(function () use ($id, $ctx, $note): void {
            $j = backupFormatJournal($id) ?? throw new Problem('internal');
            try {
                backupFormatRun($j, $ctx);
            } finally {
                foreach ($GLOBALS['runLeft'] ?? [] as $p) {               // a mount, a sync of run()'s
                    $s = proc_get_status($p);
                    $GLOBALS['formatLeft'][] = $s['running'] ? backupFormatLeftNote($s['pid'], (string) strtok($s['command'], ' ')) : null;
                }
                $note(array_values(array_filter($GLOBALS['formatLeft'])));
            }
        }, (int) ($GLOBALS['formatApart'] ?? FORMAT_APART), function (int $pid) use (&$asked): void {
            if (!empty($GLOBALS['formatStop'])) {
                if ($asked === null) {
                    $asked = hrtime(true);
                    posix_kill($pid, SIGTERM);
                } elseif (hrtime(true) - $asked > FORMAT_STOP * 1e9) {
                    posix_kill($pid, SIGKILL);
                }
            }
        });
    } catch (ApartLost $e) {
        $note(array_values(array_filter([$e->pid === null ? null : backupFormatLeftNote($e->pid, 'php')])));
        logLine("Mr. Backup: formatting for target $id - the work on the disk " . $e->getMessage());
        throw !empty($GLOBALS['formatStop']) ? new Problem('target_format_interrupted', ['step' => (string) (backupFormatJournal($id)['stage'] ?? '')])
            : new Problem('target_format_failed', ['step' => (string) (backupFormatJournal($id)['stage'] ?? 'check')]);
    }
}

/** Asked to end (TERM at the array stop)? Then nothing more is started: the Problem the job writes down as «interrupted» */
function backupFormatStopCheck(string $step): void
{
    if (!empty($GLOBALS['formatStop'])) {
        throw new Problem('target_format_interrupted', ['step' => $step]);
    }
}

/** Whether a path is the device (or, in the tests, the file) a handle has open: the same device number, the same inode */
function backupFormatSame(string $node, array $pin): bool
{
    clearstatcache(true, $node);
    $st = @stat($node);
    return $st !== false && $st['rdev'] === $pin['rdev'] && ($pin['rdev'] !== 0 || ($st['dev'] === $pin['dev'] && $st['ino'] === $pin['ino']));
}

/**
 * One of the formatting's tools; a failure ends it (the step in the Problem, what the tool said in the log only).
 * Run here and not through run(): the job must be able to end the tool when it is asked to end itself (TERM at the
 * array stop - mkfs may take long, and a tool left running would go on writing with nobody watching): TERM to the
 * tool, KILL two seconds later, then target_format_interrupted. One that is still there another RUN_DIE_WAIT later waits
 * in the kernel: left behind (this file's head says why that is safe), noted in $GLOBALS['formatLeft'], the step failed -
 * never waited for. The wait is on the monotonic clock.
 */
function backupFormatTool(array $cmd, int $wait, string $step, array $ctx, bool $must = true): int
{
    if (targetTestRun() && !isset($ctx['bin'])) {
        throw new Problem('internal');                      // a test never reaches a real tool
    }
    backupFormatStopCheck($step);
    $cmd[0] = targetBin($cmd[0], $ctx);
    $pipes = [];
    $proc = @proc_open($cmd, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, '/',
        ['PATH' => '/usr/local/sbin:/usr/sbin:/sbin:/usr/local/bin:/usr/bin:/bin', 'LC_ALL' => 'C', 'HOME' => '/root']);
    $said = '';
    $exit = 127;
    $stopped = $late = $killed = $left = false;
    if (is_resource($proc)) {
        runApartBeat($wait + 30);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $deadline = hrtime(true) + $wait * 1e9;
        $kill = null;
        while (true) {
            foreach ([1, 2] as $fd) {
                $chunk = (string) @fread($pipes[$fd], 65536);
                $said = strlen($said) < 65536 ? $said . $chunk : $said;
            }
            $st = proc_get_status($proc);
            if (!$st['running']) {
                $exit = $st['signaled'] ? 128 + (int) $st['termsig'] : (int) $st['exitcode'];
                break;
            }
            $now = hrtime(true);
            if ($kill === null && (!empty($GLOBALS['formatStop']) || $now > $deadline)) {
                $stopped = !empty($GLOBALS['formatStop']);
                $late = !$stopped;
                proc_terminate($proc, 15);
                $kill = $now + 2e9;
            } elseif ($kill !== null && $now > $kill) {
                if ($killed) {
                    $left = true;
                    break;
                }
                proc_terminate($proc, 9);
                $killed = true;
                $kill = $now + RUN_DIE_WAIT * 1e9;
            }
            usleep(20000);
        }
        fclose($pipes[1]);
        fclose($pipes[2]);
        runApartBeat(FORMAT_APART);
        if ($left) {
            $GLOBALS['formatLeft'][] = backupFormatLeftNote($st['pid'], $cmd[0]) ?? ['pid' => $st['pid'], 'tool' => basename($cmd[0])];
            $GLOBALS['formatProcs'][] = $proc;               // kept: proc_close() would wait with it
            logLine('Mr. Backup: formatting - ' . basename($cmd[0]) . ' was not ended by SIGKILL - left behind');
            throw new Problem($stopped ? 'target_format_interrupted' : 'target_format_failed', ['step' => $step]);
        }
        proc_close($proc);
    }
    if ($stopped) {
        logLine('Mr. Backup: formatting - ' . basename($cmd[0]) . ' ended because the job was asked to end');
        throw new Problem('target_format_interrupted', ['step' => $step]);
    }
    if (($exit !== 0 || $late) && $must) {
        logLine('Mr. Backup: formatting - ' . basename($cmd[0]) . ($late ? " did not end within $wait s" : " ended with $exit") . ': ' . mb_substr(trim($said), 0, 300));
        throw new Problem('target_format_failed', ['step' => $step]);
    }
    return $late ? 124 : $exit;
}

/**
 * The backup disk's XFS: a feature set said in full, never mkfs.xfs' defaults of the day. The disk's whole point is a
 * restore on another server - an older Unraid, a rescue system -, and mkfs.xfs switches on whatever its release
 * finds ready: xfsprogs 7.3.0 (Unraid 7.4.1) makes metadir=1, which kernel 6.18 mounts with «EXPERIMENTAL metadata
 * directory tree feature enabled. Use at your own risk!» and no kernel before 6.13 mounts at all; its rmapbt,
 * nrext64, exchange and parent keep the disk from kernels before 6.10.
 * The set is what mkfs.xfs made by default when Linux 5.15 LTS came out (xfsprogs' own profile lts_5.15.conf): V5
 * with crc, finobt, sparse inodes, reflink, bigtime (dates beyond 2038) and inobtcount. The newest of them (bigtime,
 * inobtcount) came with Linux 5.10 and lost their EXPERIMENTAL warning in 5.15: such a disk mounts from kernel 5.10
 * (Unraid 6.9), without any warning from 5.15 (Unraid 6.10). Unraid 6.8 (kernel 4.19) can't read it - the price of
 * dates after 2038 on a disk kept for years.
 * Switches, not the profile file: a profile is a file of this xfsprogs build (missing in another package, changed by
 * a release, and one key the tool does not know fails all of it); switches are said here, tested here, and the ones a
 * mkfs.xfs before 6.10/6.13 does not know (FORMAT_XFS_LATER - they only switch OFF what such a tool can't make) are
 * left out on its refusal. Whatever was asked: backupFormatXfsOdd() reads the superblock's feature words afterwards
 * and the disk is handed over only with exactly FORMAT_XFS_FEATURES - a bit more (a default of a later mkfs.xfs
 * nobody switched off here) is as wrong as a bit less.
 */
const FORMAT_XFS_OPTS  = ['-m', 'crc=1,finobt=1,rmapbt=0,reflink=1,bigtime=1,inobtcount=1', '-i', 'sparse=1,nrext64=0', '-n', 'ftype=1'];
const FORMAT_XFS_LATER = ['-m', 'metadir=0', '-i', 'exchange=0', '-n', 'parent=0'];
/** The superblock's feature words of that set (xfs_format.h): ro_compat FINOBT 1 | REFLINK 4 | INOBTCNT 8; incompat FTYPE 1 | SPINODES 2 | BIGTIME 8 */
const FORMAT_XFS_FEATURES = ['features_compat' => 0x0, 'features_ro_compat' => 0xd, 'features_incompat' => 0xb, 'features_log_incompat' => 0x0];

/** mkfs.xfs' switches for a backup disk; $later: with the ones only a newer mkfs.xfs knows */
function backupFormatXfsOpts(bool $later): array
{
    return $later ? [...FORMAT_XFS_OPTS, ...FORMAT_XFS_LATER] : FORMAT_XFS_OPTS;
}

/**
 * What the new filesystem carries that was not asked for, or lacks - null when its superblock says V5 with exactly
 * FORMAT_XFS_FEATURES. Read from the partition itself (xfs_db -r: read-only, nothing mounted), the words the kernel
 * itself judges a mount by: a feature this code has never heard of shows as a bit, where xfs_info's list would
 * simply not name it. Not readable = not proven = odd.
 */
function backupFormatXfsOdd(string $part, array $ctx): ?string
{
    [$exit, $out] = run([targetBin('xfs_db', $ctx), '-r', '-c', 'sb 0', '-c', 'p versionnum ' . implode(' ', array_keys(FORMAT_XFS_FEATURES)), $part], 60);
    $got = [];
    foreach (explode("\n", $out) as $line) {
        if (preg_match('/^([a-z0-9_]+) = (0x[0-9a-f]+|[0-9]+)$/D', trim($line), $m)) {
            $got[$m[1]] = intval($m[2], 0);
        }
    }
    if ($exit !== 0 || !isset($got['versionnum'])) {
        return 'its superblock could not be read';
    }
    $odd = ($got['versionnum'] & 0xf) === 5 ? [] : ['version ' . ($got['versionnum'] & 0xf)];
    foreach (FORMAT_XFS_FEATURES as $k => $want) {
        if (($got[$k] ?? null) !== $want) {
            $odd[] = sprintf('%s %s, asked 0x%x', $k, isset($got[$k]) ? sprintf('0x%x', $got[$k]) : 'not said', $want);
        }
    }
    return $odd ? implode('; ', $odd) : null;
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
    if (!in_array($j['mode'] ?? null, backupFormatModes(), true)) {
        throw new Problem('target_format_mode');
    }
    $folder = $j['mode'] === 'files' ? targetFolderName(hostname()) : null;          // files mode: this server's folder on the disk, fixed from here on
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
        for ($try = 0; ; $try++) {
            $no = targetDiskExcluded($d, targetDiskFacts($ctx), $ctx);
            // open in another process: a monitor's glance (smartctl, udev's own blkid) is over in a moment - preclear, dd, a VM are not
            if ($no === null || $no['why'] !== 'in_use' || !isset($no['params']['by']) || $try >= 2) {
                break;
            }
            usleep(700000);
        }
        if ($no !== null) {
            throw $no['why'] === 'in_use' && isset($no['params']['by']) ? new Problem('target_format_busy', ['by' => $no['params']['by']])
                : new Problem('target_format_excluded', ['why' => $no['why']]);
        }
        backupFormatStopCheck('check');
        $v = targetDiskVerdict($d, $ctx, $h);
        if (!hash_equals((string) ($j['disk']['key'] ?? ''), targetDiskKey($d, $byId, $v, targetDiskUsbPort($name, $ctx))) || !backupFormatSame($node, $pin)) {
            throw new Problem('target_format_changed');
        }
        backupFormatStopCheck('check');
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
            backupFormatStopCheck('partition');
            if (hrtime(true) > $until) {
                throw new Problem('target_format_failed', ['step' => 'partition']);
            }
            usleep(250000);
        }
        $save(['stage' => 'mkfs']);
        $write(['wipefs', '-a', $part], 120, 'mkfs');              // what an older filesystem at the same place left
        // the filesystem with a feature set said in full (FORMAT_XFS_OPTS), never mkfs.xfs' defaults of the day; a mkfs.xfs
        // that does not know the newer switches (exit 1, its usage) is asked again without them - what it made is judged
        // by the superblock below, whatever it was asked
        if ($write(['mkfs.xfs', '-f', '-L', $label, ...backupFormatXfsOpts(true), $part], 1800, 'mkfs', false) !== 0) {
            logLine('Mr. Backup: formatting - mkfs.xfs refused the newer switches (' . implode(' ', FORMAT_XFS_LATER) . '): asked again without them');
            $write(['mkfs.xfs', '-f', '-L', $label, ...backupFormatXfsOpts(false), $part], 1800, 'mkfs');
        }
        if (($odd = backupFormatXfsOdd($part, $ctx)) !== null) {
            logLine("Mr. Backup: formatting - the new filesystem does not carry exactly the features asked for ($odd): not handed over");
            throw new Problem('target_format_failed', ['step' => 'mkfs']);
        }
        $probe = targetDiskProbe($part, $ctx);
        $x = $probe !== null && count($probe['sigs']) === 1 ? $probe['sigs'][0] : null;
        if ($x === null || $x['type'] !== 'xfs' || $x['label'] !== $label || !preg_match('/^[0-9A-Fa-f-]{4,64}$/D', $x['uuid'])) {
            throw new Problem('target_format_failed', ['step' => 'mkfs']);
        }
        $uuid = $x['uuid'];
        $save(['stage' => 'marker', 'fs_uuid' => $uuid]);
        // the lock on the disk let go (udev left it alone meanwhile): its links are made now - the handle stays open
        flock($h, LOCK_UN);
        backupFormatTool(['udevadm', 'trigger', '--action=change', "--sysname-match=$name", "--sysname-match={$name}[0-9]*", "--sysname-match={$name}p[0-9]*"], 30, 'marker', $ctx, false);   // the disk and its partitions - not sdaa for sda
        backupFormatTool(['udevadm', 'settle', '--timeout=20'], 40, 'marker', $ctx, false);
        for ($until = hrtime(true) + 20e9; ($found = targetPartition($uuid, $ctx)) === null || @realpath($part) !== $found;) {
            backupFormatStopCheck('marker');
            if (hrtime(true) > $until) {
                throw new Problem('target_format_failed', ['step' => 'marker']);
            }
            usleep(250000);
        }
        // mounted by the office itself, as every later use of the target does; the marker and the repository's folder
        // (files mode: this server's)
        $mount = targetMount($id, $uuid, false, $ctx);
        if ($folder !== null && !targetMountSafe($mount, false, $ctx)) {
            throw new Problem('target_format_failed', ['step' => 'marker']);
        }
        targetMarkerWrite($id, $mount, null, $ctx, $folder);
        $dir = "$mount/" . ($folder ?? TARGET_REPO_DIR);
        if (!is_dir($dir) && !@mkdir($dir, 0700)) {
            throw new Problem('target_format_failed', ['step' => 'marker']);
        }
        $marker = targetMarkerRead($mount);
        if ($marker === null || targetMarkerWhose($marker, $id, $ctx) !== 'mine' || $marker['mode'] !== $j['mode'] || $marker['folder'] !== $folder) {
            throw new Problem('target_format_failed', ['step' => 'marker']);
        }
        $clean = targetUnmount($id, $ctx);
        $mount = null;
        if (!$clean) {
            throw new Problem('target_format_failed', ['step' => 'marker']);           // not written out for sure: not a target yet
        }
        // LAST: the target in targets.ini - a formatting that failed anywhere above leaves no target behind
        backupFormatStopCheck('marker');
        $save(['stage' => 'target']);
        $keys = ['kind' => 'usb', 'mode' => $j['mode'], 'name' => (string) $j['name'], 'created' => date('Y-m-d\TH:i')]
            + ($folder === null ? ['config' => targetKopiaConfig($id)] : ['folder' => $folder, 'keep' => TARGET_KEEP])
            + ['fs_uuid' => $uuid, 'disk_hint' => targetDiskHint($byId)];
        if (!backupTargetSet($id, $keys, $ctx['targets_file'] ?? null)) {
            throw new Problem('target_format_write', ['path' => 'targets.ini']);
        }
        $save(['in_targets' => true]);               // from here the disk is a target's, whatever follows: never «unfinished» again
        $t = backupReadTargets($ctx['targets_file'] ?? null)[$id] ?? null;
        if ($t === null || !in_array($t['problem'], $folder === null ? [null, 'no_repo'] : [null], true)) {
            throw new Problem('target_format_write', ['path' => 'targets.ini']);
        }
    } finally {
        if ($mount !== null) {
            targetUnmount($id, $ctx);
        }
        if (empty($GLOBALS['formatLeft'])) {
            flock($h, LOCK_UN);                              // a tool left behind has this handle too: it keeps the disk's lock until it is gone
        }
        fclose($h);
    }
}

/**
 * backup.target_remove {id} - a backup target taken out of targets.ini, and nothing else: its disk (the marker, the
 * repository, every copy), its Kopia config file and its state folder stay exactly as they are - the office never
 * wipes for a «remove». Afterwards its disk is the office's own disk of this server that is no target (verdict
 * `uso`): it can be taken over again (Mr. Restori) or, on the user's word for exactly that, formatted anew.
 * Refused while anything uses it: a formatting, the engine's lock (a backup, the setup, a restore), the target's own
 * hold (the backup writes there, Mr. Restori reads it), a mount of its disk that does not let go cleanly.
 */
function backupTargetRemove(array $r): array
{
    $id = textField($r, 'id');
    if (!preg_match(TARGET_ID_RE, $id)) {
        throw new Problem('bad_request');
    }
    $ctx = backupFormatCtx();
    $file = $ctx['targets_file'] ?? null;
    $t = backupReadTargets($file)[$id] ?? throw new Problem('unknown_target', ['target' => $id]);
    if (backupFormatRunning() !== null) {
        throw new Problem('target_format_running');
    }
    $lock = backupFormatLockTake($ctx, 'remove');
    if (!is_resource($lock)) {
        throw new Problem($lock);
    }
    $busy = null;
    try {
        $busy = targetBusyTake($id, $ctx) ?? throw new Problem('target_remove_busy', ['name' => (string) $t['name']]);
        // the office's own mount of its disk (kept between runs): let go the ordinary way, written out - or the target stays
        if (($t['kind'] ?? '') === 'usb' && targetMountSource(targetMountPoint($id, $ctx), $ctx) !== null && !targetUnmount($id, $ctx)) {
            throw new Problem('target_remove_busy', ['name' => (string) $t['name']]);
        }
        if (!backupTargetDrop($id, $file) || isset(backupReadTargets($file)[$id])) {
            throw new Problem('target_format_write', ['path' => 'targets.ini']);
        }
    } finally {
        targetBusyFree($busy);
        backupFormatLockRelease($lock, $ctx);
    }
    logLine("Mr. Backup: target $id («" . mb_substr((string) $t['name'], 0, 60) . '», ' . ($t['kind'] ?? '?') . ') taken out of targets.ini - nothing on its disk or in its folder was touched');
    $targets = backupTargetsState($ctx);
    if (is_array($GLOBALS['backup'] ?? null) && !isset($GLOBALS['formatDir'])) {
        $GLOBALS['backup'] = ['targets' => $targets] + $GLOBALS['backup'];
        try {
            writeAtomic(deskFile('backup'), jsonEncode($GLOBALS['backup']));
        } catch (Throwable $e) {
            logLine('Mr. Backup: could not write his state: ' . $e->getMessage());
        }
    }
    return ['ok' => true, 'id' => $id, 'targets' => $targets];
}

// ===================================================================== for his page: the targets, the plugged disks

/**
 * While a run writes to a USB disk (status.json targets: result `running`): how much lies on its filesystem now, for the run card
 * (found on a real server, 2026-12-14: nothing of the disk was shown while its first copy ran for hours). Only a disk mounted at
 * its own place right now (/proc/mounts), read by statfs alone - never a look into it, never a disk that isn't written anyway.
 * [{id, used, size}] in bytes; [] without such a target.
 *
 * @return list<array{id: string, used: int, size: int}>
 */
function backupTargetsNow(?array $status, ?array $ctx = null): array
{
    $ctx ??= backupFormatCtx();
    $out = [];
    foreach (is_array($status['targets'] ?? null) ? $status['targets'] : [] as $t) {
        $id = is_array($t) ? ($t['id'] ?? null) : null;
        if (!is_string($id) || !preg_match(TARGET_ID_RE, $id) || ($t['result'] ?? null) !== 'running' || ($t['kind'] ?? '') !== 'usb' || count($out) >= 16) {
            continue;
        }
        $mp = targetMountPoint($id, $ctx);
        if (targetMountSource($mp, $ctx) === null) {
            continue;                                   // not mounted (yet, or any more): RAM underneath, never its numbers
        }
        $size = @disk_total_space($mp);
        $free = @disk_free_space($mp);
        if (is_float($size) && is_float($free) && $size > 0) {
            $out[] = ['id' => $id, 'used' => (int) max(0, $size - $free), 'size' => (int) $size];
        }
    }
    return $out;
}

/**
 * The backup targets of targets.ini for his page - state files and device links only, never a look at a disk: what
 * each is, where its copies lie (`level`: usb | offsite | local - a folder by its path), whether its disk is plugged
 * in, what the engine noted of the disk (targetDiskState()) and of its last step (state/target-<id>/result.json), and
 * `reading`: Mr. Restori reads it right now (targetBeingRead() - his shared hold, never asked of his desk).
 * A whole target in files mode while this office writes none (backupFilesWriter()): `ok` false, problem `files_later`.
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
        $res = is_link("$state/target-$id/result.json") ? null : readJson("$state/target-$id/result.json");
        $res = is_array($res) && ($res['v'] ?? null) === 1 && ($res['id'] ?? null) === $id ? $res : null;
        $later = $t['ok'] && ($t['mode'] ?? '') === 'files' && !backupFilesWriter();
        $rows[] = ['id' => $id, 'name' => (string) $t['name'], 'kind' => $kind, 'mode' => (string) ($t['mode'] ?? ''),
                   'ok' => $t['ok'] && !$later, 'problem' => $later ? 'files_later' : $t['problem'],
                   'created' => (string) ($t['created'] ?? ''), 'label' => $usb ? 'USO-' . substr($id, 0, 4) : null, 'disk_hint' => $usb ? (string) ($t['disk_hint'] ?? '') : null,
                   'level' => backupTargetLevel($t),
                   'reading' => targetBeingRead($id, $ctx),
                   'present' => $usb ? targetPartition((string) ($t['fs_uuid'] ?? ''), $ctx) !== null : null,
                   'disk' => $usb ? targetDiskState($id, $ctx) : null,
                   'last' => $res === null ? null : ['result' => (string) ($res['result'] ?? ''), 'why' => is_string($res['why'] ?? null) ? $res['why'] : null,
                                                     'finished' => (int) ($res['finished'] ?? 0), 'first_done' => ($res['first_done'] ?? null) === true],
                   // an unencrypted disk: how far back its least recent unit's newest state lies, and what the last run held for a word of the user's
                   'files' => $t['ok'] && ($t['mode'] ?? '') === 'files' ? backupTargetFiles($id, $t, $res, $ctx) : null];
    }
    return $rows;
}

/**
 * What the engine's last step said of an unencrypted disk's units, for his page - its state files alone (result.json,
 * states.json; exact shapes, every text checked): `oldest_unit`/`oldest_copy` - the unit whose newest state is the least
 * recent (0: one that has none yet); `held` - units the last run that reached them left without a new state for a reason
 * the user can answer with «That's intended…»: {unit, code: empty | gone | disk_missing, value, keys: the engine's keys
 * for that answer (`empty:<folder>`, `base:<disk or pool>`)}.
 *
 * @return array{oldest_copy: ?int, oldest_unit: ?string, whole: bool, held: list<array{unit: string, code: string, value: string, keys: list<string>}>}
 */
function backupTargetFiles(string $id, array $t, ?array $res, array $ctx = []): array
{
    $unit = fn ($v): bool => is_string($v) && preg_match('#^(Shares|Apps|VMs)/[^/\x00-\x1f\x7f]{1,255}$|^Flash$#D', $v) && !preg_match('#/\.\.?$#D', $v);
    $out = ['oldest_copy' => is_int($res['oldest_copy'] ?? null) && $res['oldest_copy'] >= 0 ? $res['oldest_copy'] : null,
            'oldest_unit' => $unit($res['oldest_unit'] ?? null) ? $res['oldest_unit'] : null, 'whole' => ($res['whole'] ?? null) === true, 'held' => []];
    $file = ($ctx['state'] ?? BACKUP_DATA_DIR . '/state') . "/target-$id/states.json";
    clearstatcache(true, $file);
    $j = is_file($file) && !is_link($file) && (int) @filesize($file) < (8 << 20) ? readJson($file) : null;
    if (!is_array($j) || ($j['v'] ?? null) !== 1 || ($j['id'] ?? null) !== $id || !is_string($j['fs_uuid'] ?? null) || strcasecmp($j['fs_uuid'], (string) ($t['fs_uuid'] ?? '')) !== 0
        || ($j['folder'] ?? null) !== ($t['folder'] ?? '')) {
        return $out;
    }
    foreach (is_array($j['units'] ?? null) ? $j['units'] : [] as $u) {
        $last = is_array($u) && ($u['current'] ?? null) === true && is_array($u['last'] ?? null) ? $u['last'] : null;
        $v = is_string($last['value'] ?? null) ? $last['value'] : '';
        if ($last === null || ($last['result'] ?? null) !== 'held' || !$unit($u['dir'] ?? null) || $v === '' || strlen($v) > 500 || preg_match('/[\x00-\x1f\x7f]/', $v) || count($out['held']) >= 50) {
            continue;
        }
        $keys = match ($last['code'] ?? null) {
            // a folder: a clean relative path (the engine names the share, or share/folder)
            'empty', 'gone' => $v[0] !== '/' && !array_filter(explode('/', $v), fn ($p) => $p === '' || $p === '.' || $p === '..') ? ["empty:$v"] : [],
            'disk_missing' => array_values(array_filter(array_map(fn ($d) => 'base:' . trim($d), explode(',', $v)), fn ($k) => (bool) preg_match('/^base:[A-Za-z0-9._-]{1,64}$/D', $k))),
            default => [],
        };
        if ($keys) {
            $out['held'][] = ['unit' => $u['dir'], 'code' => (string) $last['code'], 'value' => $v, 'keys' => $keys];
        }
    }
    return $out;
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
