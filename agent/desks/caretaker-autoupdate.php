<?php
declare(strict_types=1);

/*
 * The Team Lead's «Update automatically» (the owner, 2026-12-06): off by default; when on, once a day at the hour chosen
 * (default 04:00) Unraid's own `plugin check` + `plugin update unraid-secretary-office.plg` bring the newest release —
 * `plugin update` always installs the newest one there is.
 *
 *   caretakerAutoUpdateTick()  the agent's minute: at the hour, once a day (the day noted in the data folder before
 *                              anything starts: a restart in that hour, the new agent after the update, never a second
 *                              try), the «not while» looks — a run of the office's (the .plg's own update guard: its
 *                              `jobs` pattern, read from the installed .plg), Unraid's mover, a parity check or sync, a
 *                              disk rebuild or clear, the array not started, a `plugin` install/update/check of anyone's,
 *                              this update itself — any of them: the day skipped, logged with why, tomorrow again.
 *                              Else the job through atd (hostLaunch()): the update stops and starts the agent that
 *                              would start it as its child.
 *   caretakerAutoUpdateJob()   the at job (php agent.php job office-update): its lock in RAM (never twice), the looks
 *                              again, `plugin check`, nothing newer = done, else `plugin update`; what came out into
 *                              autoupdate-result.json. It runs on from the code it loaded while the update swaps the
 *                              plugin's folder; the new agent tells.
 *   caretakerAutoUpdateTell()  the agent's minute: a finished update told once — «Updated from x to y» only when the
 *                              user ticked «Tell me afterwards» (off by default), a failure always (one a day at most:
 *                              one try a day), with the reason. Skips are logged, never told.
 */

const CT_AU_JOB         = 'office-update';
const CT_AU_HOUR        = 4;            // the default hour: after the night's runs
const CT_AU_CHECK_WAIT  = 180;          // s `plugin check` may take (it downloads the .plg)
const CT_AU_UPDATE_WAIT = 1800;         // s `plugin update` may take (download, unpack, the swap)
const CT_AU_PLUGIN_BIN  = '/usr/local/sbin/plugin';
const CT_AU_DETAIL      = 300;          // characters of Unraid's answer kept
// the .plg's own update guard (plugin/unraid-secretary-office.plg `jobs=`), when the installed .plg can't be read
const CT_AU_JOBS_FALLBACK = '^((/usr)?(/bin/)?bash $dir/backup/(backup|setup)\.sh|([^ ]*/)?php $dir/agent/agent\.php (job (restore|restore-drill|embycache|gather|moverelli|snapshot-bulk|backup-format|hippocrash-exam|hippocrash-why|hippocrash-test)|ramjob hippocrash-op)( |\$))';
// `plugin <method>` of anyone's: the plugin manager, a terminal, CA's own updater
const CT_AU_PLUGIN_METHODS = ['install', 'update', 'remove', 'check', 'checkall', 'updateall', 'download'];

function caretakerAutoUpdateFile(): string
{
    return DATA_DIR . '/caretaker/autoupdate.json';
}

function caretakerAutoUpdateStateFile(): string
{
    return DATA_DIR . '/caretaker/autoupdate-state.json';
}

function caretakerAutoUpdateResultFile(): string
{
    return DATA_DIR . '/caretaker/autoupdate-result.json';
}

function caretakerAutoUpdateLock(): string
{
    return RUN_DIR . '/office-update.lock';
}

/**
 * The settings, each read with its default (a missing key or a wrong type is never «on»)
 *
 * @return array{on: bool, hour: int, tell: bool}
 */
function caretakerAutoUpdateSettings(?array $raw = null): array
{
    $raw ??= readJson(caretakerAutoUpdateFile()) ?? [];
    $hour = $raw['hour'] ?? null;
    return ['on' => ($raw['on'] ?? null) === true, 'hour' => is_int($hour) && $hour >= 0 && $hour <= 23 ? $hour : CT_AU_HOUR,
            'tell' => ($raw['tell'] ?? null) === true];
}

/** The page's switch, hour and «tell me»: saved (keys the office doesn't know kept), then his card anew */
function caretakerAutoUpdateSet(array $r): array
{
    $on = boolField($r, 'on');
    $tell = boolField($r, 'tell');
    $hour = (int) optInt($r, 'hour', CT_AU_HOUR);
    if ($hour > 23) {
        throw new Problem('bad_request');
    }
    $was = readJson(caretakerAutoUpdateFile()) ?? [];
    @mkdir(DATA_DIR . '/caretaker', 0700, true);
    writeAtomic(caretakerAutoUpdateFile(), jsonEncode(['on' => $on, 'hour' => $hour, 'tell' => $tell] + $was));
    logLine(sprintf('Caretaker: update automatically %s (daily at %02d:00, tell afterwards: %s)', $on ? 'on' : 'off', $hour, $tell ? 'yes' : 'no'));
    return ['ok' => true, 'state' => caretakerScan()];
}

/** What the page shows beside the switch: the settings and the last day's outcome */
function caretakerAutoUpdatePublic(): array
{
    $state = readJson(caretakerAutoUpdateStateFile()) ?? [];
    $res = readJson(caretakerAutoUpdateResultFile()) ?? [];
    $last = null;
    $skip = is_array($state['skipped'] ?? null) ? $state['skipped'] : null;
    // «running» only while the job holds its lock (a job cut off — a reboot in the middle — says nothing)
    if (is_string($res['result'] ?? null) && ($res['result'] !== 'running' || caretakerAutoUpdateLockHeld(caretakerAutoUpdateLock()))) {
        $last = array_intersect_key($res, array_flip(['time', 'result', 'why', 'detail', 'from', 'to']));
    }
    // a skip later than the last result: that one is the last word
    if ($skip !== null && (int) ($skip['time'] ?? 0) > (int) ($last['time'] ?? 0)) {
        $last = ['time' => (int) ($skip['time'] ?? 0), 'result' => 'skipped', 'why' => (string) ($skip['why'] ?? '')];
    }
    return caretakerAutoUpdateSettings() + ['last' => $last];
}

/**
 * The .plg's update guard as a pattern on a process's command line (pgrep -f's view: its arguments joined by spaces): the
 * `jobs="…"` line of the installed .plg — the one that holds an update up — with its $dir filled in
 */
function caretakerAutoUpdateJobsPattern(?string $plg = null): string
{
    $text = (string) @file_get_contents($plg ?? officePlgFile(), false, null, 0, OFFICE_NOTES_BYTES);
    $line = preg_match('/^jobs="([^"\n]+)"$/m', $text, $m) ? $m[1] : CT_AU_JOBS_FALLBACK;
    return '#' . str_replace(['$dir', '\\$', '#'], ['/usr/local/emhttp/plugins/' . OFFICE_PLUGIN, '$', '\\#'], $line) . '#';
}

/**
 * What holds today's update back, or null: array (not started) | parity (a check or a parity sync) | rebuild (a data
 * disk rebuilt or cleared) | mover | run (a run of the office's: the .plg's own guard) | plugin (a `plugin` install,
 * update, check … of anyone's) | running (this update itself)
 *
 * @param array{var?: string, proc?: string, plg?: string, mover?: callable, lock?: string, self?: int} $h stand-ins (tests)
 */
function caretakerAutoUpdateBusy(array $h = [], ?string &$what = null): ?string
{
    $what = null;
    $varIni = $h['var'] ?? OFFICE_VAR_INI;
    if (!arrayRunning($varIni)) {
        return 'array';
    }
    $var = readCfg($varIni);
    if ((int) ($var['mdResyncPos'] ?? 0) > 0) {
        // «check P» a parity check, «recon P» / «recon Q» a parity sync, «recon <n>» a data disk rebuilt, «clear» a new one zeroed
        $action = preg_split('/\s+/', trim((string) ($var['mdResyncAction'] ?? ''))) ?: [];
        $kind = array_shift($action);
        return $kind === 'clear' || $kind === 'recon' && array_diff($action, ['P', 'Q']) ? 'rebuild' : 'parity';
    }
    if (($h['mover'] ?? fn (): bool => function_exists('jackMoverRunning') && jackMoverRunning())()) {
        return 'mover';
    }
    if (caretakerAutoUpdateLockHeld($h['lock'] ?? caretakerAutoUpdateLock())) {
        return 'running';
    }
    $proc = $h['proc'] ?? '/proc';
    $self = $h['self'] ?? getmypid();
    $jobs = caretakerAutoUpdateJobsPattern($h['plg'] ?? null);
    $plugin = false;
    foreach (@scandir($proc) ?: [] as $pid) {
        if (!ctype_digit($pid) || (int) $pid === $self) {
            continue;
        }
        $args = explode("\0", rtrim((string) @file_get_contents("$proc/$pid/cmdline", false, null, 0, 4096), "\0"));
        if (@preg_match($jobs, implode(' ', $args))) {
            $what = mb_substr(implode(' ', $args), 0, 160);
            return 'run';
        }
        foreach ($args as $i => $a) {
            if (basename($a) === 'plugin' && in_array($args[$i + 1] ?? '', CT_AU_PLUGIN_METHODS, true)) {
                $plugin = true;
                $what = mb_substr(implode(' ', $args), 0, 160);
            }
        }
    }
    return $plugin ? 'plugin' : null;
}

/** Holds a process the update's lock? (a probe: taken and given back at once when free) */
function caretakerAutoUpdateLockHeld(string $lock): bool
{
    if (!is_file($lock) || is_link($lock)) {
        return false;
    }
    $fh = @fopen($lock, 're');
    if ($fh === false) {
        return false;
    }
    $free = flock($fh, LOCK_EX | LOCK_NB);
    if ($free) {
        flock($fh, LOCK_UN);
    }
    fclose($fh);
    return !$free;
}

/**
 * The agent's minute: a finished update told, and at the hour today's one try
 *
 * @param array{started?: int, launch?: callable, busy?: callable} $h stand-ins (tests): the agent's start, the launch, the looks
 */
function caretakerAutoUpdateTick(int $now, array $h = []): ?string
{
    caretakerAutoUpdateTell($now);
    $set = caretakerAutoUpdateSettings();
    if (!$set['on']) {
        return null;
    }
    $today = date('Y-m-d', $now);
    $at = (int) strtotime(sprintf('%s %02d:00:00', $today, $set['hour']));
    $state = readJson(caretakerAutoUpdateStateFile()) ?? [];
    if (($state['tried'] ?? null) === $today || $now < $at) {
        return null;
    }
    if ($now >= $at + 3600) {
        // in the way the whole hour (looked at every minute): that day skipped, said once, tomorrow again
        if (($state['waiting'] ?? null) === $today) {
            $why = (string) ($state['wait_why'] ?? 'run');
            unset($state['waiting'], $state['wait_why']);
            writeAtomic(caretakerAutoUpdateStateFile(), jsonEncode(['tried' => $today, 'skipped' => ['time' => $now, 'why' => $why]] + $state));
            logLine(sprintf('Caretaker: automatic update skipped today — %s the whole hour from %02d:00; next try tomorrow', CT_AU_WHY_LOG[$why] ?? $why, $set['hour']));
            return $why;
        }
        // the hour went by while the office wasn't at work (the array stopped, the agent away): said once, tomorrow again
        if ((int) ($h['started'] ?? $GLOBALS['started'] ?? 0) > $at && ($state['missed'] ?? null) !== $today) {
            writeAtomic(caretakerAutoUpdateStateFile(), jsonEncode(['missed' => $today, 'skipped' => ['time' => $now, 'why' => 'away']] + $state));
            logLine(sprintf('Caretaker: no automatic update today — the office wasn\'t at work at %02d:00 (array stopped or agent away); next try tomorrow', $set['hour']));
            return 'away';
        }
        return null;
    }
    // something in the way: looked at again every minute of the hour (Tower, 2026-12-06: Mr. Backupsy's Kopia watch —
    // backup.sh --kopia-watch through atd every 10 min, a few seconds, the .plg's own guard holds an update up for it —
    // started with the agent and took the whole day); a run, a parity check, a rebuild still there at the hour's end
    // skips the day (above)
    $what = null;
    $busy = ($h['busy'] ?? function () use (&$what): ?string { return caretakerAutoUpdateBusy([], $what); })();
    if ($busy !== null) {
        if (($state['waiting'] ?? null) !== $today) {
            logLine(sprintf('Caretaker: automatic update waits — %s%s; looking again every minute until %02d:59', CT_AU_WHY_LOG[$busy] ?? $busy,
                $what !== null ? " ($what)" : '', $set['hour']));
        }
        writeAtomic(caretakerAutoUpdateStateFile(), jsonEncode(['waiting' => $today, 'wait_why' => $busy] + $state));
        return $busy;
    }
    // the day noted before anything starts: whatever follows, one try a day
    $state['tried'] = $today;
    unset($state['waiting'], $state['wait_why']);
    writeAtomic(caretakerAutoUpdateStateFile(), jsonEncode($state));
    try {
        ($h['launch'] ?? fn () => hostLaunch(CT_AU_JOB, [PHP_BINARY, OFFICE_DIR . '/agent/agent.php', 'job', CT_AU_JOB]))();
    } catch (Throwable $e) {
        $why = $e->getMessage();
        caretakerAutoUpdateResult(['time' => $now, 'result' => 'failed', 'why' => 'launch', 'detail' => mb_substr($why, 0, CT_AU_DETAIL), 'from' => AGENT_VERSION, 'done' => true]);
        logLine('Caretaker: the automatic update could not be started: ' . $why);
        return 'launch';
    }
    logLine('Caretaker: automatic update: looking for a newer release (Unraid\'s plugin check, through atd)');
    return 'launched';
}

const CT_AU_WHY_LOG = [
    'array' => 'the array isn\'t started', 'parity' => 'a parity check or sync is running', 'rebuild' => 'a disk is being rebuilt or cleared',
    'mover' => 'Unraid\'s mover is running', 'run' => 'a run of the office\'s is going (the plugin\'s own update guard)',
    'plugin' => 'a plugin install or update is running', 'running' => 'the update is already running',
];

/** The job's outcome, written whole (the agent reads it for the page and to tell) */
function caretakerAutoUpdateResult(array $res): void
{
    @mkdir(DATA_DIR . '/caretaker', 0700, true);
    writeAtomic(caretakerAutoUpdateResultFile(), jsonEncode($res));
}

/**
 * Unraid's answer as one short line (seen on Tower, 7.4, 2026-12-06): `plugin` writes «Executing hook script: …» after
 * its own last word (the plugin manager's post-hooks, on success and failure alike) and runs a download's progress into
 * one line («… ...plugin: x.plg download failure: Network failure»). So: the hooks' lines left out, the last line of
 * `plugin`'s own («plugin: …», from its last «plugin: ») — else the last line that says something.
 */
function caretakerAutoUpdateLine(string $out): string
{
    $lines = array_values(array_filter(array_map('trim', preg_split('/\R/', $out) ?: []),
        fn ($l) => $l !== '' && !str_starts_with($l, 'Executing hook script:')));
    $line = '';
    for ($i = count($lines) - 1; $i >= 0; $i--) {
        if (($at = strrpos($lines[$i], 'plugin: ')) !== false) {
            // a script of the .plg that said why before `plugin` ended it («run failed: /bin/bash retval: 1»): that too
            $why = $i > 0 && !str_contains($lines[$i - 1], 'plugin: ') && str_contains($lines[$i], 'run failed') ? $lines[$i - 1] . ' — ' : '';
            $line = $why . substr($lines[$i], $at);
            break;
        }
    }
    $line = (string) preg_replace('/[\x00-\x1F\x7F]/', '', $line !== '' ? $line : (string) end($lines));
    return mb_strlen($line) > CT_AU_DETAIL ? mb_substr($line, 0, CT_AU_DETAIL - 1) . '…' : $line;
}

/** The version `plugin check` found: the last line that is a plugin version alone (the hooks write after it) — or '' */
function caretakerAutoUpdateVersion(string $out): string
{
    foreach (array_reverse(preg_split('/\R/', $out) ?: []) as $l) {
        if (preg_match('/^\d{4}\.\d{2}\.\d{2}[a-z]?\z/', trim($l))) {
            return trim($l);
        }
    }
    return '';
}

/**
 * The at job: the lock (never twice), the looks again, `plugin check`, `plugin update` when there is a newer one
 *
 * @param array{plugin?: string, now?: int, busy?: callable, installed?: callable, lock?: string} $h stand-ins (tests)
 */
function caretakerAutoUpdateJob(array $h = []): int
{
    $now = fn (): int => $h['now'] ?? time();
    $lock = $h['lock'] ?? caretakerAutoUpdateLock();
    @mkdir(dirname($lock), 0700, true);
    // close-on-exec ('e'): `plugin`, the .plg's scripts and the agent they restart never inherit the lock — on Tower
    // (2026-12-06) the restarted agent kept it open; had this job died before its LOCK_UN, no later update would have run
    $fh = is_link($lock) ? false : @fopen($lock, 'ce');
    if ($fh === false || !flock($fh, LOCK_EX | LOCK_NB)) {
        logLine('Caretaker: automatic update: already running — this start ends here');
        return 0;
    }
    try {
        $busy = ($h['busy'] ?? fn (): ?string => caretakerAutoUpdateBusy(['lock' => '']))();
        if ($busy !== null) {
            // back to the tick: it looks again next minute, within the hour (the lock still keeps it to one at a time)
            $state = readJson(caretakerAutoUpdateStateFile()) ?? [];
            unset($state['tried']);
            writeAtomic(caretakerAutoUpdateStateFile(), jsonEncode(['waiting' => date('Y-m-d', $now()), 'wait_why' => $busy] + $state));
            logLine('Caretaker: automatic update waits — ' . (CT_AU_WHY_LOG[$busy] ?? $busy) . ' at its start; the next minute looks again');
            return 0;
        }
        $bin = $h['plugin'] ?? CT_AU_PLUGIN_BIN;
        $plg = OFFICE_PLUGIN . '.plg';
        $installed = ($h['installed'] ?? fn (): string => (string) (housePlugins(true)[OFFICE_PLUGIN]['version'] ?? ''))();
        [$exit, $out, $err] = run([$bin, 'check', $plg], CT_AU_CHECK_WAIT);
        $latest = caretakerAutoUpdateVersion($out);
        if ($exit !== 0 || $latest === '') {
            $detail = caretakerAutoUpdateLine($out . "\n" . $err) ?: "exit $exit";
            caretakerAutoUpdateResult(['time' => $now(), 'result' => 'failed', 'why' => 'check', 'detail' => $detail, 'from' => AGENT_VERSION, 'done' => true]);
            logLine("Caretaker: automatic update: Unraid's plugin check failed (exit $exit): $detail");
            return 1;
        }
        if ($installed !== '' && strcmp($latest, $installed) <= 0) {
            caretakerAutoUpdateResult(['time' => $now(), 'result' => 'current', 'from' => AGENT_VERSION, 'done' => true, 'told' => true]);
            logLine("Caretaker: automatic update: nothing newer ($installed is the newest)");
            return 0;
        }
        caretakerAutoUpdateResult(['time' => $now(), 'result' => 'running', 'from' => AGENT_VERSION, 'plugin_from' => $installed, 'plugin_to' => $latest, 'done' => false]);
        logLine("Caretaker: automatic update: $installed → $latest (Unraid's plugin update)");
        [$exit, $out, $err] = run([$bin, 'update', $plg], CT_AU_UPDATE_WAIT);
        $line = caretakerAutoUpdateLine($out . "\n" . $err);
        // `plugin update` ends 0 only after the new version installed and its .plg is on the flash
        $res = ['time' => $now(), 'from' => AGENT_VERSION, 'plugin_from' => $installed, 'plugin_to' => $latest, 'done' => true];
        if ($exit === 0) {
            caretakerAutoUpdateResult($res + ['result' => 'updated']);
            logLine("Caretaker: automatic update done: $line");
            return 0;
        }
        caretakerAutoUpdateResult($res + ['result' => 'failed', 'why' => 'update', 'detail' => $line ?: "exit $exit"]);
        logLine("Caretaker: automatic update failed (exit $exit): $line");
        return 1;
    } finally {
        flock($fh, LOCK_UN);
        fclose($fh);
    }
}

/**
 * A finished update told once (the agent's minute, also the new agent right after it): «Updated from x to y» only when
 * «Tell me afterwards» is on, a failure always. Returns what was told: updated | failed | null.
 */
function caretakerAutoUpdateTell(int $now): ?string
{
    $file = caretakerAutoUpdateResultFile();
    $res = readJson($file);
    if (!is_array($res) || ($res['done'] ?? null) !== true || ($res['told'] ?? false) === true || !in_array($res['result'] ?? null, ['updated', 'failed'], true)) {
        return null;
    }
    $set = caretakerAutoUpdateSettings();
    $res['told'] = true;
    writeAtomic($file, jsonEncode($res));         // noted first: never told twice, whatever officeNotify() does
    $lang = officeNotifyLang();
    $from = (string) ($res['from'] ?? '?');
    if ($res['result'] === 'updated') {
        if (!$set['tell']) {
            return null;
        }
        // the release's notes behind the click: Unraid shows the message folded under the notice; the link opens «The office»
        $notes = [];
        foreach (officeReleaseInfo()['notes'] as $r) {
            if (version_compare($r['version'], $from, '<=')) {
                break;
            }
            $notes[] = $r['version'] . ($r['day'] !== null ? ' (' . $r['day'] . ')' : '');
            foreach ($r['sections'] as $s) {
                if ($s['title'] !== '') {
                    $notes[] = $s['title'] . ':';
                }
                foreach ($s['lines'] as $l) {
                    $notes[] = ($l['kind'] === 'text' ? '' : ($l['kind'] === 'sub' ? '  - ' : '- ')) . $l['text'];
                }
            }
        }
        $p = ['from' => $from, 'to' => AGENT_VERSION];
        officeNotify(officeNotifyText('caretaker', 'notify.office_updated_subject', $p, $lang),
            officeNotifyText('caretaker', 'notify.office_updated_description', $p, $lang), 'normal', implode("\n", array_slice($notes, 0, 80)),
            officeNotifyLink('#/caretaker/office'), 'caretaker', 'office_updated');
        return 'updated';
    }
    $why = match ((string) ($res['why'] ?? '')) {
        'check'  => officeNotifyText('caretaker', 'office_auto_fail.check', [], $lang),
        'launch' => officeNotifyText('caretaker', 'office_auto_fail.launch', [], $lang),
        default  => officeNotifyText('caretaker', 'office_auto_fail.update', [], $lang),
    };
    $detail = (string) ($res['detail'] ?? '');
    $p = ['from' => $from, 'to' => (string) ($res['plugin_to'] ?? '') ?: '?', 'why' => $why . ($detail !== '' ? " ($detail)" : ''),
          'time' => sprintf('%02d:00', $set['hour'])];
    officeNotify(officeNotifyText('caretaker', 'notify.office_update_failed_subject', $p, $lang),
        officeNotifyText('caretaker', 'notify.office_update_failed_description', $p, $lang), 'warning', '',
        officeNotifyLink('#/caretaker/office'), 'caretaker', 'office_update_failed');
    return 'failed';
}
