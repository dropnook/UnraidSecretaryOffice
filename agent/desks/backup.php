<?php
declare(strict_types=1);

/*
 * Mr. Backup — runs the backup engine in backup/ (unraid-backup).
 *
 * The engine works on its own: the plugin's cron file starts it at night, it keeps its
 * settings in data/unraid-backup/settings.ini and writes its state to
 * data/unraid-backup/state/ (status.json, last-run.json, history.jsonl,
 * drift.json — see "Status fuer andere Programme" in backup/README.md).
 * Mr. Backup reads that, shows it, and starts, checks or stops runs. Since
 * engine 2.18 the backup place holds a package per app and VM (apps/, vms/,
 * server/, flash/ with a manifest.json each) — read by backupPackages(). Since 2.19 apps and VMs
 * at "local + Kopia" are Kopia sources of their own ([app|vm "<name>"] kopia = yes, backupKopiaItems()).
 *
 * Runs are handed to the host's atd ("at now"). A process started by the
 * agent itself would be stopped with it (the plugin's process group when
 * the array stops or the plugin is updated) —
 * a 10-hour backup must not depend on the office.
 *
 * Older script versions without state/status.json are shown from their log
 * files (read only); starting needs interface 1 or newer.
 *
 * Since engine 2.21 new things stay local and keep running until the user decided: backupWaiting() lists the new
 * folders the engine left out of Kopia (state/new-local.json), the new apps (containers not in [docker] known) and
 * the new VMs (no [vm] section) for the main page; the setup decides about them (kopia_known / kopia_ignore).
 * Since engine 2.37 a new folder inherits its share's level: only folders of the app/VM shares (backupAppShares())
 * can wait - in a data share they go with the share. Since 2.38 a folder of an app or VM set up before and only local
 * doesn't wait either (the engine keeps it local and out of new-local.json - an engine 2.37's file may still name one
 * until the next run).
 *
 * Since engine 2.20 a run that finds the lock busy is skipped, not lost: state/skipped.json (the last
 * attempt) and a history.jsonl line with "result": "skipped" — kept apart from the runs (history,
 * estimates, the last run and its downtime never see them) and shown as "skips"; who holds the lock
 * comes from state/lock-holder.json (backupLockHolder()).
 */

require_once dirname(__DIR__) . '/lib/where.php';         // waParity(), waPoolRedundancy(): what the array and a pool can lose now (2.0.4)
require_once dirname(__DIR__) . '/lib/nightorder.php';    // never the same minute as Ms. Moverelli's run; the first one runs, the other waits (shared with her)

const BACKUP_INTERFACE   = 1;
const BACKUP_MODES       = ['backup' => [], 'nokopia' => ['--no-kopia'], 'dryrun' => ['--dry-run'], 'check' => ['--check']];
const BACKUP_LOG_NAME    = '/^(?:(run|check|dryrun|setup)-(\d{8})-(\d{4}|\d{6})\.log|unmount\.log)$/';    // engine 2.45: tours, dry runs, setups by the second
const BACKUP_LOG_BYTES   = 512 * 1024;
const BACKUP_HISTORY     = 60;           // runs shown
const BACKUP_HISTORY_KEPT = 200;        // lines history.jsonl keeps (the engine's UB_HISTORY_MAX): with fewer, it holds the first run
const BACKUP_UPLOAD_LOOK = 180;          // a first upload's rate: from looks at least this far apart (seconds) …
const BACKUP_UPLOAD_KEEP = 900;          // … within the last 15 minutes; before that, the average since it started
const BACKUP_OFFICE_SHARE = 'UnraidSecretaryOffice';     // the office's own share - the backup place he offers to create (the engine's UB_OFFICE_SHARE)
const BACKUP_ASLEEP_NIGHTS = 7;          // engine 2.28: a share left out asleep so many nights in a row - the engine warned (UB_ASLEEP_NIGHTS)
const BACKUP_FIRST_EVERY  = 3.0;         // s: … looks for packages while he was never set up here (backupFirstTick())
const BACKUP_SHARES_EVERY = 1.0;         // s: how often the tick compares the share files' stamp (officeSharesStamp(), lib/house.php)

$GLOBALS['backup'] = null;
$GLOBALS['backupLogCache'] = [];         // legacy log file => [mtime, parsed]

desk('backup', [
    'fit'     => function (): array {
        $fs = houseSnapshotFilesystems();
        if (!$fs['zfs'] && !$fs['btrfs']) {
            return fit(false, 'no_cow');
        }
        $all = houseContainersKnown();
        if ($all === null) {
            return fit(true, 'docker_off');        // Docker stopped: whether Kopia is here can't be told - never «without Kopia»
        }
        foreach ($all as $c) {
            if (preg_match('/kopia/i', $c['image'] . ' ' . $c['name'])) {
                return fit(true, 'yes', ['kopia' => $c['name']]);
            }
        }
        return fit(true, 'no_kopia');
    },
    'start' => function (): void {
        $GLOBALS['backup'] = readJson(deskFile('backup'));
        backupScan();
    },
    'actions' => [
        'refresh' => fn (array $r) => ['ok' => true, 'state' => backupScan()],
        'start'   => fn (array $r) => backupStart(textField($r, 'mode')),
        'start_cancel' => fn (array $r) => backupQueueCancel(),             // 1.60.1: a start queued for the next minute
        'abort'   => fn (array $r) => backupAbort(),
        'unmount' => fn (array $r) => backupUnmount(),
        'log'     => fn (array $r) => backupLog(textField($r, 'log')),
        'setup_plan'  => fn (array $r) => backupSetupPlan(optBool($r, 'measure')),
        'setup_get'   => fn (array $r) => backupSetupGet(),
        'setup_apply' => fn (array $r) => backupSetupApply($r['decisions'] ?? null, $r['plan_time'] ?? null, $r['place_local'] ?? null, $r['dropped'] ?? null, $r['answered'] ?? null),
        'setup_forget' => fn (array $r) => backupSetupForget(),
        'ignore_look' => fn (array $r) => backupIgnoreLook($r['units'] ?? null),      // 2.0.4: what new ignore rules take, before Apply (agent/desks/backup-ignore.php)
        'place_make'  => fn (array $r) => backupPlaceMake(optText($r, 'pool')),       // 2026-10-21: the setup's first step - '' the array
        'orphans_look'   => fn (array $r) => backupOrphansLook(),                    // engine 2.51: old Kopia sources of gone units
        'orphans_get'    => fn (array $r) => ['ok' => true, 'orphans' => backupOrphans()],
        'orphans_delete' => fn (array $r) => backupOrphansDelete(idList($r, 'sources'), optText($r, 'listed')),
        'part_accept'    => fn (array $r) => backupPartAccept(textField($r, 'key')),       // engine 2.87: «that's intended», a part is gone for good
        'unheld_accept'  => fn (array $r) => backupUnheldMeant(idList($r, 'keys'), true),  // … and folders no snapshot can hold are in no backup on purpose
        'unheld_undo'    => fn (array $r) => backupUnheldMeant(idList($r, 'keys'), false),
        'kopia_accept'   => fn (array $r) => backupKopiaAccept(textField($r, 'repo')),     // engine 2.56: «yes, this repository is new»
        'kopia_restart'  => fn (array $r) => backupKopiaRestart(),     // engine 2.68: the offsite storage takes nothing - «Restart Kopia…» after a confirmation
        'setup_decline' => fn (array $r) => backupDecline(textField($r, 'key'), $r['value'] ?? null),          // 1.60.1: a declined proposal stays declined
        'setup_decline_undo' => fn (array $r) => backupDeclineUndo(textField($r, 'key')),
        'schedule'    => fn (array $r) => backupSetSchedule(cronField($r)),       // null: off — said, never a missing key
        // his let-go dialog's «Also clear away what he kept here» (agent/desks/backup-letgo.php): the look, then the clearing
        'letgo_look'  => fn (array $r) => backupLetGoLook(),
        'letgo_clear' => fn (array $r) => backupLetGoClear($r),          // hands the clearing to atd (job backup-letgo)
        'letgo_job'   => fn (array $r) => backupLetGoJobState($r),       // is a job that wrote nothing for a while still alive?
        // 2.0.0: a new backup target on a USB disk - the look at the disks, the formatting (agent/desks/backup-format.php)
        'target_disks'      => fn (array $r) => backupTargetDisks($r),
        'target_format'     => fn (array $r) => backupTargetFormat($r),          // hands the formatting to atd (job backup-format)
        'target_format_job' => fn (array $r) => backupTargetFormatJob($r),
        'target_remove'     => fn (array $r) => backupTargetRemove($r),          // out of targets.ini only - never a wipe
        // an unencrypted one (agent/desks/backup-target-files.php): its retention, «that's right» to a loss, a gone unit's states deleted
        'target_keep'       => fn (array $r) => backupTargetKeep($r),
        'target_confirm'    => fn (array $r) => backupTargetConfirm($r),
        'target_forget'     => fn (array $r) => backupTargetForget($r),          // hands it to atd (the engine's --target-forget)
        'target_forget_job' => fn (array $r) => backupTargetForgetJob($r),
        // a gone app's or VM's package into Ms. Dustdevil's storeroom (agent/desks/backup-gone.php)
        'package_aside' => fn (array $r) => backupPackageAside($r),
        // engine 2.62's nc_datadir_readable: Nextcloud's data folder root closed again after the dialog (agent/desks/backup-ncopen.php)
        'nc_open_close' => fn (array $r) => backupNcClose($r),
        // «Make it a dataset of its own…» (1.60.1): the dialog's facts, then one of Mr. Restori's jobs (agent/desks/restore-dataset.php)
        'dataset_look' => fn (array $r) => mdLook(['kind' => optText($r, 'kind'), 'name' => optText($r, 'name'), 'share' => optText($r, 'share'), 'dir' => optText($r, 'dir'), 'stack' => optText($r, 'stack')]),
        'dataset_make' => fn (array $r) => mdStart(['kind' => optText($r, 'kind'), 'name' => optText($r, 'name'), 'share' => optText($r, 'share'), 'dir' => optText($r, 'dir'), 'stack' => optText($r, 'stack'),
                                                    'no_fresh_ok' => boolField($r, 'no_fresh_ok')]),
        // «Back into a plain folder…» (2026-10-29): the way back, an app's folder that is a dataset of its own (restore-dataset.php)
        'folder_look' => fn (array $r) => mfLook(['kind' => optText($r, 'kind'), 'name' => optText($r, 'name'), 'share' => optText($r, 'share'), 'dir' => optText($r, 'dir'), 'stack' => optText($r, 'stack')]),
        'folder_make' => fn (array $r) => mfStart(['kind' => optText($r, 'kind'), 'name' => optText($r, 'name'), 'share' => optText($r, 'share'), 'dir' => optText($r, 'dir'), 'stack' => optText($r, 'stack'),
                                                   'no_fresh_ok' => boolField($r, 'no_fresh_ok')]),
    ],
    'jobs'    => ['backup-kopia-cache' => fn (array $args) => backupKopiaCacheJob($args),       // 2.0.2: how big Kopia's own cache is
                  'backup-letgo' => fn (array $args) => backupLetGoJob($args),
                  'backup-format' => fn (array $args) => backupFormatJob($args),
                  // the scheduled backup (job.sh, before the engine): waits while Ms. Moverelli's run goes (agent/lib/nightorder.php)
                  'backup-order' => fn (array $args) => nightOrderBackupJob(),
                  // the start queued for the next minute (backupQueue()'s script) asks first: 3 — he isn't hired, not started
                  'backup-hired' => fn (array $args) => backupHiredJob(),
                  // a backup started by hand while a live fetch of Jack Streamer copies: waits for it first (backupStart())
                  'backup-live'  => function (array $args): int { $w = nightOrderLiveWait(); echo $w ?? ''; return $w === null ? 3 : 0; }],
    'tick'    => function (): void {
        backupLockTick();             // engine 2.56: Object Lock and Kopia's maintenance, asked a few times a day
        backupWatchTick();            // engine 2.68: the Kopia server's log - does the offsite storage still take writes?
        backupSharesTick();           // a share made, changed or removed in Unraid: his state looked at again at once
        backupPlaceLocalSettle();     // «stays here» of an Apply: kept once the engine wrote its settings
        backupFirstTick();            // never set up here: packages that come (fetched from offsite) are on his page at once
        backupPartsTick();            // engine 2.87: a part that was missing is back - the page says so without a run
        backupSilentTick();           // a run gone silent: the page's sentence, a hint, one warning
        backupLaterTick();            // 2.0.4: something new left open for 30 days: reminded of once
        backupKopiaCacheTick();       // 2.0.2: Kopia's cache was measured: the partner's row says it
        backupUsbTick();              // 2.0.0: a USB disk plugged in or pulled (sysfs names, once a minute)
    },
    'checks' => fn () => backupChecks(),
    'metrics' => fn (): array => backupMetrics(),
    // let go (agent/lib/letgo.php): his schedule's line, a start queued for the next minute, his marks in RAM and his
    // declined proposals go - but for whom the backup place stays away from: that belongs to settings.ini, which stays. The engine's folder stays as it is (settings.ini and its records are what Mr. Restori finds
    // and restores the kept backups by — the owner decides what of it goes), his let-go journals stay (Ms. Dustdevil finds
    // her storerooms by them), every backup copy stays: the packages, Kopia's offsite copies, the partners'
    'letgo'   => [
        'busy'  => fn (): ?string => backupLetGoBusy() ?? (backupLetGoRunning() ? 'backup_letgo_running' : null),
        'clear' => function (): array {
            backupPlaceLocalSettle();
            backupDeclineKeepPlace();
            if (backupQueued() === null) {
                return [];
            }
            @touch(RUN_DIR . '/backup-queued.cancel');
            @unlink(RUN_DIR . '/' . BACKUP_QUEUE_FILE);
            return ['the start queued for the next minute'];
        },
        'files' => fn (): array => [DATA_DIR . '/backup/declined-reset.json', DATA_DIR . '/backup/place-local.json', RUN_DIR . '/backup-silent.json', RUN_DIR . '/' . BACKUP_PARTNER_RATE_FILE,
                                    RUN_DIR . '/backup-upload.json', RUN_DIR . '/backup-rough.json', backupKopiaCacheFile()],
    ],
]);

/**
 * Mr. Backupsy's numbers for Prometheus (lib/metrics.php, once a minute) —
 * only from the engine's state files: last-run.json (the last real backup
 * run), history.jsonl (the last one that went well), status.json and the lock
 * (a run going on now), skipped.json (a run that couldn't start because the
 * lock was busy, engine 2.20; read only when it is there and in its shape).
 */
function backupMetrics(?string $state = null): array
{
    $state ??= BACKUP_DATA_DIR . '/state';
    if (!is_dir($state)) {
        return [];
    }
    $word = fn (mixed $v, string $else = 'other') => is_string($v) && preg_match('/^[a-z0-9_]{1,40}$/D', $v) ? $v : $else;
    $out = [];
    $last = metricsCached("$state/last-run.json", fn (string $f) => readJson($f));
    if ($last && ($last['result'] ?? '') !== 'running') {
        $result = $word($last['result'] ?? null);
        $finished = (int) ($last['finished'] ?? 0);
        $ok = in_array($result, ['ok', 'warnings'], true);
        $out[] = metricsGauge('uso_backup_last_success', 'Whether the last real backup run went well (ok or with warnings)', $ok);
        $out[] = metricsGauge('uso_backup_last_result', 'The result of the last real backup run (ok, warnings, errors, failed, aborted)', [[['result' => $result], 1]]);
        if ($finished > 0) {
            $out[] = metricsGauge('uso_backup_last_run_end_timestamp_seconds', 'When the last real backup run ended', $finished);
            $out[] = metricsGauge('uso_backup_last_duration_seconds', 'How long the last real backup run took', max(0, $finished - (int) ($last['started'] ?? $finished)));
        }
        $out[] = metricsGauge('uso_backup_last_downtime_seconds', 'How long containers and VMs were held in the last real backup run', (int) ($last['downtime_s'] ?? 0));
        $out[] = metricsGauge('uso_backup_last_errors', 'Errors in the last real backup run', (int) ($last['errors'] ?? 0));
        $out[] = metricsGauge('uso_backup_last_warnings', 'Warnings in the last real backup run', (int) ($last['warnings'] ?? 0));
        if ($asleepRun = backupAsleepRun($last['asleep'] ?? null)) {
            $out[] = metricsGauge('uso_backup_last_asleep_shares', 'Shares the last real backup run left out because their pool slept (asleep_pools = skip)', $asleepRun['units']);
        }
        $kopia = is_array($last['kopia'] ?? null) ? $last['kopia'] : [];
        if (!empty($kopia['enabled'])) {
            $done = array_filter((array) ($kopia['done'] ?? []), 'is_array');
            $went = count(array_filter($done, fn ($d) => ($d['ok'] ?? false) === true));
            $planned = count((array) ($kopia['planned'] ?? []));
            $skipped = count(backupKopiaSkipped($kopia, false));       // engine 2.24: an array stop ended the run
            $asleep = count(backupKopiaSkipped($kopia, true));         // engine 2.28: their pool slept (never in the plan)
            $samples = [[['result' => 'ok'], $went], [['result' => 'failed'], max(0, max(count($done), $planned) - $went - $skipped)]];
            if ($skipped > 0) {
                $samples[] = [['result' => 'skipped'], $skipped];
            }
            if ($asleep > 0) {
                $samples[] = [['result' => 'asleep'], $asleep];
            }
            $out[] = metricsGauge('uso_backup_last_kopia_sources', 'Kopia sources of the last real backup run: copied (ok), not (failed, or never reached), skipped (the array was being stopped - the next run does them), asleep (their pool slept, asleep_pools = skip)',
                $samples);
        }
        $packages = is_array($last['packages'] ?? null) ? $last['packages'] : [];
        if (!empty($packages['written'])) {
            $out[] = metricsGauge('uso_backup_last_packages_bytes', 'What the last real backup run wrote into the packages of apps and VMs', (int) ($packages['written_bytes'] ?? 0));
            $each = [];
            foreach ((array) ($packages['list'] ?? []) as $p) {
                if (is_array($p) && is_string($p['name'] ?? null) && $p['name'] !== '' && ($p['result'] ?? '') !== 'planned') {
                    $each[] = [['kind' => $word($p['kind'] ?? null), 'name' => $p['name']], (int) ($p['bytes'] ?? 0)];
                }
            }
            $out[] = metricsGauge('uso_backup_package_bytes', 'The size of each package (app, VM, flash) in the backup place after the last real backup run', $each);
        }
    }
    $success = metricsCached("$state/history.jsonl", fn (string $f) => backupMetricsLastSuccess($f));
    if ($success > 0) {
        $out[] = metricsGauge('uso_backup_last_success_timestamp_seconds', 'When the last real backup run that went well (ok or with warnings) ended', $success);
    }

    // a run going on now: status.json says so, its process lives and the engine holds its lock (not a killed run's leftover)
    $status = metricsCached("$state/status.json", fn (string $f) => readJson($f));
    $running = is_array($status) && ($status['result'] ?? '') === 'running' && (int) ($status['pid'] ?? 0) > 1
        && posix_kill((int) $status['pid'], 0) && flockHeld("$state/lock");
    $out[] = metricsGauge('uso_backup_running', 'Whether the backup engine is running now (a backup, a check or a dry run)', $running);
    if ($running) {
        $out[] = metricsGauge('uso_backup_current_phase', 'The run going on now: its mode and phase', [[['mode' => $word($status['mode'] ?? null), 'phase' => $word($status['phase'] ?? null)], 1]]);
        $out[] = metricsGauge('uso_backup_current_started_timestamp_seconds', 'When the run going on now started', (int) ($status['started'] ?? 0));
    }

    $skipped = metricsCached("$state/skipped.json", fn (string $f) => readJson($f));
    if (is_array($skipped) && is_int($skipped['time'] ?? null) && $skipped['time'] > 0) {
        $out[] = metricsGauge('uso_backup_last_skipped_timestamp_seconds', 'When a run last could not start because the engine was busy, with its mode and reason',
            [[['mode' => $word($skipped['mode'] ?? null), 'reason' => $word($skipped['reason'] ?? null)], $skipped['time']]]);
    }
    return $out;
}

/**
 * The ⟦Container Path⟧ the check's «how» proposes for the snapshots (2026-12-12, the tester of 1.99.8: «e.g. /uso» on a new
 * server whose repository's sources were made under another path - every source would start anew): the mapping's there (only
 * its access mode is wrong), else the one the repository's sources of this identity were made under (the setup's plan,
 * engine 2.87.4 `kopia.old_root`), else /uso
 *
 * @param array<mixed>|null $mapping
 */
function backupKopiaContainerPath(?array $mapping, string $data): string
{
    $ok = fn ($p) => is_string($p) && preg_match('#^/[^\x00-\x1f\x7f]{1,200}$#D', $p) ? (rtrim($p, '/') ?: '/') : null;
    return $ok($mapping['Destination'] ?? null) ?? $ok(readJson("$data/state/setup-plan.json")['kopia']['old_root'] ?? null) ?? '/uso';
}

/** The end of the newest real backup run in history.jsonl that went well (ok or with warnings), 0 when there is none */
function backupMetricsLastSuccess(string $file): int
{
    $lines = @file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    for ($i = count($lines) - 1; $i >= 0; $i--) {
        $run = json_decode($lines[$i], true);
        if (is_array($run) && ($run['mode'] ?? 'backup') === 'backup' && in_array($run['result'] ?? '', ['ok', 'warnings'], true)) {
            return (int) ($run['finished'] ?? 0);
        }
    }
    return 0;
}

// ===================================================================== a run gone silent

/**
 * A run that may hang, the same rule as Mr. Restori's job (OFFICE_JOB_STALE, 30 min; never a kill or a stop). The engine's
 * `updated` alone can't say it: status_write comes at each phase, source and VM, so it stands still for days while Kopia
 * uploads one big source, and every 10 s during a partner's send whether a byte moved or not. So what moved is:
 *  - anything in status.json but `updated` itself (a partner's byte count, the next phase, source, VM …);
 *  - during an upload (kopia.current) Kopia's own reads and writes: it runs in its container, below no process of the run,
 *    while the run's own bash polls beside it (the engine's watchdog ends an upload that stays quiet for 15 min at 1 MiB;
 *    this rule is for when that can't: docker top silent counts as moving there);
 *  - during a partner's send (partner.current) only the bytes: the run's polling and status_write are work of their own;
 *  - else the run's process tree (dumps, rsync, tar, zfs): CPU and bytes as officeLifeStep() counts them.
 * With those a long upload, a large single file or a big dump never counts as silent, so the limit stays the one rule.
 * $status: the run going on, not asked to stop; else null. $now, $work: the tests'.
 *
 * @return array{id: string, since: int, minutes: int}|null
 */
function backupSilentStep(?array $status, float $now, ?callable $work = null): ?array
{
    $run = is_string($status['run'] ?? null) ? $status['run'] : '';
    if ($run === '') {
        unset($GLOBALS['backupLife'], $GLOBALS['backupSilent']);
        return null;
    }
    if (($GLOBALS['backupLife']['run'] ?? null) !== $run) {
        $GLOBALS['backupLife'] = ['run' => $run, 'watch' => []];
    }
    $quiet = officeLifeStep($GLOBALS['backupLife']['watch'], $now, array_diff_key($status, ['updated' => 1]), $work ?? fn (): ?array => backupRunWork($status));
    return $GLOBALS['backupSilent'] = $quiet > OFFICE_JOB_STALE ? ['id' => $run, 'since' => time() - $quiet, 'minutes' => intdiv($quiet, 60)] : null;
}

/** The work that counts for the part of a run going on (backupSilentStep()) */
function backupRunWork(array $status, string $proc = '/proc'): ?array
{
    if (is_array($status['partner']['current'] ?? null)) {
        return ['cpu' => 0, 'io' => 0];
    }
    if (is_string($status['kopia']['current'] ?? null)) {
        $kopia = officeProcWork([], ['kopia'], $proc);
        return $kopia === null ? null : ['cpu' => 0, 'io' => $kopia['io']];
    }
    return officeProcWork([(int) ($status['pid'] ?? 0)], [], $proc);
}

/** Once a minute: its status (a small state file), and the one warning; true when it looked */
function backupSilentTick(): bool
{
    static $last = null;
    $at = hrtime(true) / 1e9;
    if ($last !== null && $at - $last < OFFICE_LIFE_EVERY) {
        return false;
    }
    $last = $at;
    if (backupHomeAsleep(BACKUP_DATA_DIR)) {
        return false;
    }
    $state = BACKUP_DATA_DIR . '/state';
    $status = readJson("$state/status.json");
    $running = is_array($status) && ($status['result'] ?? '') === 'running' && (int) ($status['pid'] ?? 0) > 1
        && posix_kill((int) $status['pid'], 0) && flockHeld("$state/lock");
    $silent = backupSilentStep($running && backupAbortAsked(true, $status) === null ? $status : null, $at);
    if ($silent !== null) {
        backupSilentTell($silent);
    }
    // 2026-11-22 (the owner's Dashboard at 07:55: «Mit Warnungen · gestern 02:03» after tonight's run): a run that ended is
    // his state anew at once — Unraid's Dashboard (src/dashboard.php) reads backup.json, which only his start, his page
    // and his actions wrote: a scheduled run showed there only once someone looked
    static $done = null;
    $ended = backupRunEnded(is_array($status) ? $status : null, $running, $GLOBALS['backup'] ?? null, $done);
    if ($ended !== null && is_file(deskFile('backup'))) {
        $done = $ended;
        logLine("Backup: run {$ended[0]} ended ({$ended[1]}) - his look taken anew for the Dashboard");
        backupScan();
    }
    return true;
}

/**
 * A run that ended since his state was written (backupSilentTick(), once a minute): the engine's status.json (its interface,
 * never a log line) names a run and a result other than the state he keeps — [run, result], else null. Nothing while one
 * runs, before his first look (no state yet: his page's first look does it), for an engine of an older interface, and
 * never twice for the same end ($done: the last one taken — a state that can't follow, a sleeping home, never loops).
 *
 * @return array{0: string, 1: string}|null
 */
function backupRunEnded(?array $status, bool $running, ?array $known, ?array $done = null): ?array
{
    if ($running || $status === null || !is_array($known) || ($status['interface'] ?? 0) < BACKUP_INTERFACE) {
        return null;
    }
    $run = $status['run'] ?? null;
    $result = $status['result'] ?? null;
    if (!is_string($run) || $run === '' || !is_string($result) || $result === '' || $result === 'running') {
        return null;
    }
    $was = is_array($known['status'] ?? null) ? $known['status'] : [];
    if ([$run, $result] === [$was['run'] ?? null, $was['result'] ?? null] || [$run, $result] === $done) {
        return null;
    }
    return [$run, $result];
}

/** One warning per run (officeSilentFirst()); true when it went */
function backupSilentTell(array $silent): bool
{
    if (!officeSilentFirst(RUN_DIR . '/backup-silent.json', $silent['id'])) {
        return false;
    }
    logLine("Backup: run {$silent['id']} - no sign of life for {$silent['minutes']} minutes; I leave it alone");
    $lang = officeNotifyLang();
    officeNotify(officeNotifyText('backup', 'notify.job_stale.subject', [], $lang), officeNotifyText('backup', 'notify.job_stale', ['n' => $silent['minutes']], $lang),
        'warning', '', officeNotifyLink('#/backup'), 'backup', 'job_stale');
    return true;
}

// ===================================================================== state

function backupScan(): array
{
    $dir = BACKUP_SCRIPT_DIR;
    $data = BACKUP_DATA_DIR;
    $state = ['time' => time(), 'found' => false, 'dir' => $dir, 'data' => $data, 'asleep' => false];

    $old = $GLOBALS['backup'] ?? [];
    if (($old['found'] ?? false) && backupHomeAsleep($data)) {
        // the engine's data sits on a sleeping disk: keep what we knew. Nothing known yet: looked at all the same, else
        // the page would say «the engine is missing» until a disk wakes (its scripts lie in RAM, with the plugin)
        $state = ['time' => time(), 'asleep' => true] + $old + $state;
        // the schedule lies on the flash: its next time anew, never «next backup 3 hours ago» from the kept state (B14)
        if (is_array($old['schedule'] ?? null)) {
            $state['schedule'] = backupSchedulePrev(array_diff_key(officeJobSchedule('backup'), ['script' => 1]) + $old['schedule']);
        }
        $GLOBALS['backup'] = $state;
        writeAtomic(deskFile('backup'), jsonEncode($state));
        return $state;
    }
    if (!is_file("$dir/backup.sh")) {
        $GLOBALS['backup'] = $state;
        writeAtomic(deskFile('backup'), jsonEncode($state));
        return $state;
    }

    $about = backupAbout($dir);
    $settings = backupReadSettings("$data/settings.ini");
    $setup = backupSetupStatus();
    // the lock is shared with setup.sh and Mr. Restori's restores: while they hold it, no backup is running
    // (an unknown holder - an engine before 2.20 writes no note - still counts as a run); nor while
    // backup.sh --recover brings back what a stopped run left, right after the array start (engine 2.25), nor while it
    // deletes a unit's states from a USB disk (--target-forget, 2.93)
    $holder = backupLockHolder();
    $running = $holder !== null && !$setup['running'] && !in_array($holder['holder'], ['setup', 'restore'], true)
        && !($holder['holder'] === 'backup' && in_array($holder['mode'], ['recover', 'target_forget'], true));
    $status = readJson("$data/state/status.json");
    if ($status && ($status['interface'] ?? 0) < BACKUP_INTERFACE) {
        $status = null;
    }
    // status.json says "running" but nobody holds the lock: killed hard (kill -9, reboot)
    if ($status && ($status['result'] ?? '') === 'running' && !$running) {
        $status['result'] = 'failed';
        $status['message'] = 'interrupted';
        $status['interrupted'] = true;
    }

    $logs = backupLogs();
    $history = backupHistory($logs, $running ? ($status['run'] ?? null) : null, $skips);
    $firstAll = true;
    $firstRun = backupFirstRun("$data/state/history.jsonl", $firstAll);

    $state += [
        'version'    => $about['version'] ?? null,
        'interface'  => $about['interface'] ?? 0,
        'compatible' => ($about['interface'] ?? 0) >= BACKUP_INTERFACE,
        'settings_found' => is_file("$data/settings.ini"),
        // engine 2.49 refuses a folder or settings.ini that isn't root's alone: the page says it with the command (the
        // Team Lead's must engine_trust), and the agent starts nothing the engine would refuse (backupCheckReady())
        'engine_trust' => backupTrustState($data),
        'running'    => $running,
        'status'     => $status,
        'step'       => $running && !$status ? lastLogStep("$data/logs/latest.log") : null,
        'since'      => $running ? (($holder['started'] ?? 0) ?: (@filemtime("$data/state/lock") ?: null)) : null,
        'holder'     => $holder,
        'paused'     => $running ? backupPaused($data) : null,
        'abort_asked' => backupAbortAsked($running, $status),     // «Abort» sent: the page says so until the run ends
        'silent'     => $running ? ($GLOBALS['backupSilent'] ?? null) : null,      // no sign of life for a long while (backupSilentStep())
        // a run the array stop ended leaves what it stopped noted for the next run (engine 2.24)
        'left'       => !$running && ($status['result'] ?? '') === 'aborted' && ($status['message'] ?? '') === 'array_stopping' ? backupPaused($data) : null,
        'history'    => $history,
        'first_run'  => $firstRun,
        'first_run_all' => $firstAll,
        'skips'      => $skips,
        // a backup waits for a live fetch of Jack Streamer (jack-live.php: the backup's hold is held only while it waits)
        'live_wait'  => function_exists('jackLiveHolds') && jackLiveHolds('backup'),
        'queued'     => backupQueued(),         // 1.60.1: a backup asked for within a taken minute - it starts at {at}                  // backup runs skipped because the lock was busy, newest first
        'skipped'    => backupSkipRow(readJson("$data/state/skipped.json")),   // the last attempt of any mode
        'estimates'  => backupEstimates($history),
        'upload'     => $running ? backupUpload($status, $history, $settings) : null,     // a first upload to Kopia going on now
        // the very first backup (no good run to go by): the sizes of its Kopia sources for a rough estimate (2026-10-15)
        'rough'      => $running && backupEstimates($history)['total'] === null ? backupRough($status, $settings) : null,
        'drift'      => backupDrift(),
        'settings'   => backupSettingsSummary($settings),
        'shares'     => $shares = backupShares($settings, $history),
        'items'      => backupKopiaItems($settings, $history),
        'vms'        => $vms = backupVms($settings),
        // new folders, apps and VMs waiting for a decision (engine 2.21); Docker silent (B15) or stopped: no apps asked, said
        'waiting'    => backupWaiting($settings, $vms, ($dk = backupDockerLook()) === 'up' ? null : [], docker: $dk),
        'containers' => backupContainers($settings),
        'partners'   => backupPartners($settings, $history, $running ? $status : null),   // engine 2.27: the last transfer per partner
        'place_home' => backupPlaceHome($settings),      // 2.0.1: units go to these partners, the backup place doesn't
        'place_why'  => backupPlaceWhy($settings),       // ... why it can't go to any (null: it can)
        'kopia_cache' => backupKopiaCacheKept($settings),       // 2.0.2: Kopia's own cache travels to a partner (null: it doesn't, or is small)
        'kopia_keys' => backupKopiaKeys($settings),             // 2.1.2: Kopia's keys, where they lie and whom they go to unencrypted
        'partner_left' => backupPartnerLeftSay($settings),      // 2.0.2: what the partners' copies are without (null: nothing, or known)
        'dumps'      => backupDumps(),           // run folders of engines before 2.18, until the first 2.18 run cleared them
        'packages'   => $pk = backupPackages($settings),
        // 2026-10-17: packages whose app or VM is gone (agent/desks/backup-gone.php) — set aside only by the settings' place
        'packages_gone' => $pk['from'] === 'settings' ? backupGoneList($pk) : [],
        'nc_open'    => backupNcOpen($history, $settings),    // 2026-10-19: Nextcloud data folders the last run found open, still open (backup-ncopen.php)
        'schedule'   => backupSchedule(),
        'logs'       => array_values(array_map(fn ($l) => ['name' => $l['name'], 'kind' => $l['kind'], 'time' => $l['time'], 'size' => $l['size']], $logs)),
        'mounted'    => backupMounted(backupSetting($settings, 'general', 'mount_root')),
        'setup'      => $setup,
        'drill'      => backupDrillLine(),       // Mr. Restori's drill: one line from its certificate
        'kopia_held' => backupKopiaHeld(),       // engine 2.56: the Kopia step held - the repository suddenly empty
        'parts_held' => backupPartsGood(backupPartsHeld(), backupResults(), $settings),   // engine 2.87: what isn't backed up because a part of it isn't there
        'offsite'    => backupOffsiteReach($settings),    // engine 2.66: «offsite unreachable since …» (B16)
        'kopia_writes' => backupKopiaWrites($settings),   // engine 2.68: does the offsite storage still take writes?
        'truth'      => backupTruthSummary(backupTruth(), $settings),   // what the results say beside settings.ini (the truth review P2)
        // 1.99.8 (F2): each row of «Is everything protected?» as every desk says it - his page only draws them
        'protection' => backupProtectionRows($settings, $shares, $vms, $pk['apps']),
        'retention'  => backupRetention($settings, $shares, $vms),       // 2026-10-30: what is kept how long, per unit (settings and pairs only)
        // 2.0.0: the backup targets of targets.ini, the USB disks plugged in (device links and sysfs only), a formatting going on or the last
        'targets'    => backupTargetsState(),
        'target_now' => $running ? backupTargetsNow($status) : [],      // a USB disk being written: how much lies on it now
        'usb'        => backupUsbSeen(),
        'format'     => ($fj = backupFormatJournals()[0] ?? null) !== null ? backupFormatView($fj) : null,
    ];
    $state['found'] = true;
    $GLOBALS['backup'] = $state;
    writeAtomic(deskFile('backup'), jsonEncode($state));
    return $state;
}

/**
 * A share made or removed in Unraid (2026-11-07: his page knew it only after the engine's next drift check, daily or on a
 * run): once a second the share files' stamp, as Ms. Moverelli's and Mr. Restori's ticks do (officeSharesStamp(): a glob and
 * a stat each on the flash); changed and calm, and the list of shares in shares.ini (RAM) is another → his state looked at
 * again (backupScan(), which never looks into a sleeping home; backupTruth() reads shares.ini) — the page's next look gets
 * it. The list, because shares.ini carries each share's free and used: Unraid writes it anew whenever a pool's space
 * changes (a test server: every 10-30 s, the stamp with it) and nothing about the shares changed then. Never the engine
 * asked. Not hired, or never looked at yet (a new data folder): his page's first look will do. $now, $h (shares_dir,
 * shares_ini, state_file, hired, scan) for the tests; the new state or null.
 */
function backupSharesTick(?float $now = null, ?array $h = null): ?array
{
    static $last = 0.0;
    $now ??= hrtime(true) / 1e9;
    if ($h === null && $now - $last < BACKUP_SHARES_EVERY) {
        return null;
    }
    $last = $now;
    $GLOBALS['backupSharesMemo'] ??= [];
    $ini = $h['shares_ini'] ?? OFFICE_SHARES_INI;
    $first = !isset($GLOBALS['backupSharesMemo']['stamp']);
    $due = officeSharesDue($GLOBALS['backupSharesMemo'], officeSharesStamp($h['shares_dir'] ?? OFFICE_SHARES_CFG_DIR, $ini), $now);
    if (!$first && !$due) {
        return null;
    }
    $names = array_keys(readCfg($ini, true));
    sort($names, SORT_STRING);
    $same = !$first && $names === ($GLOBALS['backupSharesMemo']['names'] ?? null);
    $GLOBALS['backupSharesMemo']['names'] = $names;
    if ($same) {
        return null;
    }
    $hired = $h['hired'] ?? fn (): bool => in_array('backup', staffHired($GLOBALS['agentStaffFile'] ?? null), true);
    if ($hired()) {
        try {
            backupDeclineForget(null, $h ?? []);        // 2.0.3: a share gone (also while the agent was away: his first look)
        } catch (Throwable $e) {
            logLine('Backup: the declined proposals could not be tidied: ' . $e->getMessage());
        }
    }
    if ($first) {
        return null;
    }
    if (!$hired() || !is_file($h['state_file'] ?? deskFile('backup'))) {
        return null;
    }
    logLine('Backup: the shares changed in Unraid - his look taken anew');
    return ($h['scan'] ?? 'backupScan')();
}

/**
 * Never set up here and packages come into the office's share (a new server, fetched back from offsite): his page says
 * «bring back first» before anybody starts the setup. Only while his last look says «not set up» and no engine ran here;
 * after that one array read per round. Awake disks only (backupPlaceStamp()). $now, $h (data, stamp, hired, state_file,
 * scan) for the tests; the new state or null.
 */
function backupFirstTick(?float $now = null, ?array $h = null): ?array
{
    static $last = 0.0;
    if (($GLOBALS['backup']['settings_found'] ?? null) !== false) {
        return null;
    }
    $now ??= hrtime(true) / 1e9;
    if ($h === null && $now - $last < BACKUP_FIRST_EVERY) {
        return null;
    }
    $last = $now;
    $hired = $h['hired'] ?? fn (): bool => in_array('backup', staffHired($GLOBALS['agentStaffFile'] ?? null), true);
    if (backupEverSet($h['data'] ?? BACKUP_DATA_DIR) || !$hired() || !is_file($h['state_file'] ?? deskFile('backup'))) {
        return null;
    }
    $GLOBALS['backupFirstMemo'] ??= [];
    if (!officeSharesDue($GLOBALS['backupFirstMemo'], ($h['stamp'] ?? 'backupPlaceStamp')(), $now)) {
        return null;
    }
    logLine('Backup: never set up here, and the packages in the office\'s share changed - his look taken anew');
    return ($h['scan'] ?? 'backupScan')();
}

/**
 * What the engine's results say beside settings.ini, for the rows of «Is everything protected?» (backupTruth()): runs
 * (backup runs in the history), no_snaps (shares whose file system takes no snapshot — the engine's drift, a newer plan,
 * or [share] method = live), new (shares new or renamed, not backed up until the setup takes them), cleared (when his
 * let-go cleared the engine's snapshots away, no backup run since; else null), targets (2.0.0: each extra target with
 * its level and source => when its newest good copy arrived there),
 * unheld (what no snapshot can hold).
 */
function backupTruthSummary(array $t, array $settings): array
{
    $noSnaps = array_keys($t['no_snaps']);
    foreach ($settings as $section => $_) {
        if (str_starts_with((string) $section, 'share|') && backupSetting($settings, (string) $section, 'method') === 'live') {
            $noSnaps[] = substr((string) $section, 6);
        }
    }
    $noSnaps = array_values(array_unique(array_map('strval', $noSnaps)));
    sort($noSnaps, SORT_NATURAL | SORT_FLAG_CASE);
    $new = array_values(array_filter(array_map('strval', array_keys($t['new'])), fn ($n) => !isset($settings["share|$n"])));
    sort($new, SORT_NATURAL | SORT_FLAG_CASE);
    $targets = [];
    foreach ((array) ($t['targets'] ?? []) as $id => $tg) {
        $targets[] = ['id' => (string) $id, 'name' => (string) $tg['name'], 'level' => (string) $tg['level'], 'good' => (object) $tg['good']];
    }
    return ['runs' => $t['runs'], 'no_snaps' => $noSnaps, 'new' => $new, 'docker_off' => ($t['kopia']['docker_off'] ?? false) === true,
            'cleared' => is_int($t['cleared'] ?? null) ? $t['cleared'] : null, 'targets' => $targets, 'unheld' => $t['unheld'] ?? [],
            'main' => ['level' => $t['kopia']['level'] ?? null, 'storage' => (string) ($t['kopia']['storage'] ?? '')],
            'last_start' => (int) ($t['last_start'] ?? 0)];
}

/**
 * Engine 2.27: the partner offices settings.ini sends to, each with its units and the last run that had it (from the
 * history, newest first: what went, how much, how fast, what was skipped or failed and why) - and, while a run sends
 * to it, what it sends now (status.json partner.current: the unit, since, bytes so far). 1.60.1: `ended`, `anew`, `apply`
 * (and `from`) - what waits for «Apply» (partnerApplyPending(); $wait for the tests), a pair with nothing yet as a row too.
 * 2.0.2: `space` - what its copies take there, as it said last (backupPartnerSpace(); $pstate for the tests)
 */
function backupPartners(array $settings, array $history, ?array $status = null, ?array $wait = null, ?array $unitLast = null, ?array $pstate = null): array
{
    $out = [];
    $pstate ??= function_exists('partnerStateRead') ? partnerStateRead() : [];
    $unitLast ??= backupTruth()['partner'];
    $cur = is_array($status['partner']['current'] ?? null) ? $status['partner']['current'] : null;
    foreach (backupPartnersFromSettings($settings) as $p) {
        $last = null;
        foreach ($history as $run) {
            foreach ($run['partner'] ?? [] as $x) {
                if ($x['id'] === $p['id']) {
                    $last = $x + ['run' => $run['run'], 'time' => $run['finished'] ?: $run['started']];
                    break 2;
                }
            }
        }
        $p['last'] = $last;
        // per unit its newest try over the whole history (the last run may not have tried a unit): {ok, why, code, time}
        $p['unit_last'] = (object) ($unitLast[$p['id']] ?? []);
        $p['space'] = backupPartnerSpace($pstate['pairs'][$p['id']] ?? null);
        $p['current'] = $cur && ($cur['id'] ?? '') === $p['id'] ? backupPartnerCurrent($status, $p['id']) : null;
        $p['ended'] = false;
        $p['anew'] = null;
        $p['choose'] = [];
        $p['apply'] = false;
        $out[] = $p;
    }
    // 1.60.1: what waits for «Apply» - a partner ended at the Team Lead (perhaps paired anew: `anew` gets its units), a
    // pair this office sends to that settings.ini gives nothing yet (a row of its own: nothing sent yet)
    $wait ??= function_exists('partnerApplyPending') ? partnerApplyPending($settings) : ['ended' => [], 'empty' => []];
    $ended = array_column($wait['ended'], null, 'id');
    foreach ($out as &$p) {
        if (isset($ended[$p['id']])) {
            $p['ended'] = true;
            $p['anew'] = $ended[$p['id']]['anew'];
            $p['choose'] = $ended[$p['id']]['choose'] ?? [];       // several pairs of its name: the setup asks which (2026-10-29)
            $p['apply'] = true;
        }
    }
    unset($p);
    foreach ($wait['empty'] as $e) {
        $i = array_search($e['id'], array_column($out, 'id'), true);
        if ($i !== false) {
            $out[$i]['apply'] = true;
            $out[$i]['from'] = $e['from'];
        } else {
            $out[] = ['id' => $e['id'], 'name' => $e['name'], 'address' => '', 'port' => 22, 'rate_mbit' => 0, 'units' => [], 'last' => null, 'unit_last' => (object) [],
                      'current' => null, 'ended' => false, 'anew' => null, 'choose' => [], 'apply' => true, 'from' => $e['from']];
        }
    }
    return $out;
}

/**
 * 2.0.2 (M11): what this server's copies take at a partner, by its last answer (the mutual watch's state.json, numbers only):
 * used, of quota (null: no limit), aside (its earlier copies, null from an older door), free (its pool), time (when it said so).
 * Null: it never said. The partner's numbers, never reckoned here.
 */
function backupPartnerSpace(mixed $entry): ?array
{
    $st = is_array($entry) && is_array($entry['status'] ?? null) ? $entry['status'] : [];
    $int = fn (mixed $v): ?int => is_int($v) && $v >= 0 ? $v : null;
    $used = $int($st['quota']['used_bytes'] ?? null);
    if ($used === null || !is_int($entry['status_time'] ?? null)) {
        return null;
    }
    return ['used' => $used, 'quota' => $int($st['quota']['bytes'] ?? null) ?: null, 'aside' => $int($st['quota']['aside_bytes'] ?? null),
            'free' => $int($st['pool']['free_bytes'] ?? null), 'time' => $entry['status_time']];
}

const BACKUP_KOPIA_CACHE_SAY  = 1 << 30;        // Kopia's own cache on its way to a partner: said from this size on
const BACKUP_KOPIA_CACHE_KEEP = 1800;           // seconds one look at it is kept (or until a run ended or the settings changed)

/**
 * 2.0.2 (F26): Kopia's cache lies in a share that goes to a partner (appdata/kopia/cache) and travels along - it fills itself
 * again, nobody ever needs it back, and after a restore out of Kopia it is gigabytes. {path: <share>/<folder>, bytes, container,
 * target: the path in the container, partners: their names}; null: no such container, no such folder, small, asleep, or it goes
 * nowhere. Read only: `du` on an awake place, in a job of its own (backupKopiaCacheJob(): on a slow disk it takes minutes, and the
 * agent never waits for one). $look (name -> docker inspect), $measure (path -> bytes, null: not known yet).
 */
function backupKopiaCache(array $settings, array $truth, ?callable $look = null, ?callable $measure = null, ?array $asleep = null): ?array
{
    $name = (string) backupSetting($settings, 'kopia', 'container', '');
    if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,127}$/D', $name) || !array_filter(array_column(backupPartnersFromSettings($settings), 'units'))) {
        return null;
    }
    $i = ($look ?? fn (string $n): ?array => backupDockerSilent() ? null : houseInspect($n))($name);
    if (!$i) {
        return null;
    }
    $target = '/app/cache';                     // the official image's; the others say it in KOPIA_CACHE_DIRECTORY
    foreach ((array) ($i['Config']['Env'] ?? []) as $e) {
        if (is_string($e) && preg_match('#^KOPIA_CACHE_DIRECTORY=(/[^\x00-\x1f]+)$#D', $e, $m)) {
            $target = rtrim($m[1], '/');
        }
    }
    $host = backupContainerHostPath((array) ($i['Mounts'] ?? []), $target);
    if ($host === null || !preg_match('#^/mnt/(?!addons/|disks/|remotes/)[^/]+/([^/]+)/(.+)$#D', $host, $m) || backupPathAsleep($host, $settings, $asleep ?? sleepingDisks())) {
        return null;
    }
    $names = array_values(array_unique(array_column(array_filter(backupProtectionPartners($settings, ['share' => $m[1], 'rel' => $m[2]], $truth), fn ($p) => $p['ok']), 'name')));
    if (!$names) {
        return null;
    }
    $bytes = ($measure ?? 'backupKopiaCacheSize')($host);
    return $bytes !== null && $bytes >= BACKUP_KOPIA_CACHE_SAY
        ? ['path' => "$m[1]/$m[2]", 'bytes' => $bytes, 'container' => $name, 'target' => $target, 'partners' => $names] : null;
}

function backupKopiaCacheFile(): string
{
    return RUN_DIR . '/backup-kopia-cache.json';
}

/** The size as the job measured it last - null: not yet; asked for when it is older than the last run, or a day */
function backupKopiaCacheSize(string $dir): ?int
{
    $j = readJson(backupKopiaCacheFile());
    $mine = is_array($j) && ($j['path'] ?? null) === $dir && is_int($j['time'] ?? null) ? $j : null;
    clearstatcache();
    $fresh = $mine !== null && $mine['time'] >= max((int) @filemtime(BACKUP_DATA_DIR . '/state/last-run.json'), time() - 86400);
    if (!$fresh && time() - (int) ($GLOBALS['backupKopiaCacheAsked'] ?? 0) >= 3600) {
        $GLOBALS['backupKopiaCacheAsked'] = time();
        try {
            ($GLOBALS['backupKopiaCacheLaunch'] ?? 'hostLaunch')('backup-kopia-cache', [PHP_BINARY, OFFICE_DIR . '/agent/agent.php', 'job', 'backup-kopia-cache', $dir]);
        } catch (Throwable $e) {
            logLine('Mr. Backup: the size of Kopia\'s cache could not be measured: ' . $e->getMessage());
        }
    }
    return is_int($mine['bytes'] ?? null) ? $mine['bytes'] : null;
}

/**
 * `du` on that one folder, quietly and with an end (half an hour). It holds folders open on a pool, so the array stop has to be able to end
 * it: RUN_DIR/cache.open names this job (agent.sh drill_release, as for the drill), its TERM ends `du` before the job goes - and
 * once the array is being stopped it neither begins nor goes on ($ended). Null: not measured. $cmd, $stopping: the tests'.
 */
function backupKopiaCacheDu(string $dir, ?array $cmd = null, ?callable $stopping = null, bool &$ended = false): ?int
{
    $stopping ??= fn (): bool => !officeSharesKnown();
    $mark = ($GLOBALS['cacheRunDir'] ?? RUN_DIR) . '/cache.open';
    $ended = false;
    $was = [];
    foreach (function_exists('pcntl_signal') ? [SIGTERM, SIGINT, SIGHUP] : [] as $sig) {
        $was[$sig] = pcntl_signal_get_handler($sig);
        pcntl_signal($sig, function () use (&$ended): void { $ended = true; });
    }
    $async = $was ? pcntl_async_signals(true) : false;
    $out = '';
    $code = -1;
    $p = null;
    $pipes = [];
    try {
        @mkdir(dirname($mark), 0700, true);
        writeAtomic($mark, getmypid() . "\n", 0600, 0, 0);          // before it begins: from here on a stop finds it
        $ended = $ended || $stopping();
        $p = $ended ? false : proc_open($cmd ?? ['nice', '-n', '19', 'du', '-s', '-B1', '--', $dir], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, '/',
            ['PATH' => '/usr/local/sbin:/usr/sbin:/sbin:/usr/local/bin:/usr/bin:/bin', 'LC_ALL' => 'C']);
        $until = hrtime(true) + 1800 * 1e9;
        $look = 0;
        while (is_resource($p)) {
            $st = proc_get_status($p);
            if (!$st['running']) {
                $code = $st['exitcode'];
                $out = (string) stream_get_contents($pipes[1], 4096);
                break;
            }
            $ended = $ended || (++$look % 10 === 0 && $stopping());
            if ($ended || hrtime(true) > $until) {
                break;
            }
            usleep(100000);
        }
    } catch (Throwable $e) {
        logLine('Mr. Backup: Kopia\'s cache not measured: ' . $e->getMessage());
    } finally {
        if (is_resource($p)) {
            if (proc_get_status($p)['running']) {
                proc_terminate($p, SIGTERM);
                runDied($p) || proc_terminate($p, SIGKILL);
            }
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
    return $code === 0 && preg_match('/^(\d+)\s/', $out, $m) ? (int) $m[1] : null;
}

/** The job: what the folder takes goes into RAM */
function backupKopiaCacheJob(array $args): int
{
    $dir = (string) ($args[0] ?? '');
    if (!preg_match('#^/mnt/(?!addons/|disks/|remotes/)[^/]+/[^/]+/.+$#D', $dir) || str_contains("$dir/", '/../') || !is_dir($dir) || is_link($dir)) {
        return 1;
    }
    $ended = false;
    $bytes = backupKopiaCacheDu($dir, null, null, $ended);
    if ($ended) {
        return 1;                               // the array stops: nothing said, asked again once it runs
    }
    writeAtomic(backupKopiaCacheFile(), jsonEncode(['path' => $dir, 'bytes' => $bytes, 'time' => time()]), 0600, 0, 0);
    return $bytes === null ? 1 : 0;
}

/** Measured since the state was made: the state anew */
function backupKopiaCacheTick(): void
{
    clearstatcache(true, backupKopiaCacheFile());
    $at = (int) @filemtime(backupKopiaCacheFile());
    if ($at !== ($GLOBALS['backupKopiaCacheSeen'] ??= $at)) {
        $GLOBALS['backupKopiaCacheSeen'] = $at;
        unset($GLOBALS['backupKopiaCacheMemo']);
        backupScan();
    }
}

/** backupKopiaCache(), looked at once per run, change of the settings, or BACKUP_KOPIA_CACHE_KEEP */
function backupKopiaCacheKept(array $settings): ?array
{
    clearstatcache();
    $stamp = (int) @filemtime(BACKUP_DATA_DIR . '/state/last-run.json') . ':' . (int) @filemtime(BACKUP_DATA_DIR . '/settings.ini');
    $memo = $GLOBALS['backupKopiaCacheMemo'] ?? null;
    $now = hrtime(true) / 1e9;
    if ($memo === null || $memo['stamp'] !== $stamp || $now - $memo['at'] > BACKUP_KOPIA_CACHE_KEEP) {
        $memo = $GLOBALS['backupKopiaCacheMemo'] = ['stamp' => $stamp, 'at' => $now, 'cache' => backupKopiaCache($settings, backupTruth())];
    }
    return $memo['cache'];
}

// ---- declined proposals (1.60.1, a user: a «Leave out» came back at every plan) -----------------------------------------
const BACKUP_DECLINE_KEY = '/^(?!partner\|)[a-z_]+(?:\|[^|\x00-\x1f]{1,128})?\|[a-z_]+$/D';     // a settings.ini key as the plan names it, never a [partner] one
const BACKUP_DECLINE_MAX = 500;

/**
 * 2.0.1: the partners settings.ini sends units to but not the backup place - then the apps' dumps and templates lie only
 * here. Nothing is changed by itself: the overview says it once, the setup proposes it. {partners: names, ids, why: the
 * plan's reason why the place can't travel, null when it can}, or null: nothing to say - no such partner, or each of them
 * decided («stays here», kept per partner; can't travel: «Weiss ich, danke» for these partners). Only what really goes counts:
 * not a share or VM at «off», not a partner let go at the Team Lead ($ended: their ids; the run skips them)
 *
 * @param array<string, array{value:mixed, time:int}>|null $declined
 * @param array<string, mixed>|null $plan the last look's
 * @param list<string>|null $ended
 * @return array{partners:list<string>, ids:list<string>, why:?string}|null
 */
function backupPlaceHome(array $settings, ?array $declined = null, ?array $plan = null, ?array $ended = null): ?array
{
    $home = [];
    foreach (backupPartnersFromSettings($settings) as $p) {
        $units = array_filter(array_map('strval', (array) ($p['units'] ?? [])), fn ($u) => !preg_match('/^(share|vm):(.+)$/D', $u, $m)
            || backupSetting($settings, "$m[1]|$m[2]", 'mode', $m[1] === 'vm' ? 'snapshot' : 'off') !== 'off');
        if ($units && !in_array('place', $units, true)) {
            $home[(string) $p['id']] = (string) $p['name'];
        }
    }
    if (!$home) {
        return null;
    }
    $declined ??= backupDeclined();
    $list = fn (string $key): array => is_array($declined[$key]['value'] ?? null) ? $declined[$key]['value'] : [];
    $ended ??= function_exists('partnerApplyPending') ? array_column(partnerApplyPending($settings)['ended'], 'id') : [];
    $home = array_diff_key($home, array_flip([...array_filter($list('general|partner_place'), 'is_string'), ...$ended]));
    $why = $home ? backupPlaceWhy($settings, $plan) : null;
    if (!$home || ($why !== null && !array_diff(array_map('strval', array_keys($home)), $list('notice|place_cannot')))) {
        return null;
    }
    return ['partners' => array_values($home), 'ids' => array_map('strval', array_keys($home)), 'why' => $why];
}

/** 2.0.2: backupPartnerLeft() with what «I know, thanks» was said to (its key among the declined proposals, a list of keys) */
function backupPartnerLeftSay(array $settings): ?array
{
    $known = backupDeclined()['notice|partner_left']['value'] ?? [];
    $ended = function_exists('partnerApplyPending') ? array_column(partnerApplyPending($settings)['ended'], 'id') : [];
    return backupPartnerLeft($settings, backupTruth(), is_array($known) ? array_values(array_filter($known, 'is_string')) : [], array_map('strval', $ended));
}

/**
 * 2.1.2: Kopia's own keys on their way off this server unencrypted (lib/kopiakeys.php), for his page: the look itself, `known` (the
 * keys of «I know, thanks»: "<pair id>|goes", "<pair id>|past") and `past` - the partners a transfer really brought them to and none
 * brings them to any more: only then «change the keys, let the old copies be deleted» is of use. Kept in declined.json
 * (`notice|kopia_keys_seen`, "<pair id>|<folder|env>|<share>|<folder in it>|<name>"), written only when it changed. Null: nothing of
 * the kind, or not known (Docker silent or off, Kopia's container gone) - then nothing is claimed to be over. $keys, $still
 * (share, folder -> does a folder Kopia used before still lie there with its keys?): the tests'.
 */
function backupKopiaKeys(array $settings, ?array $keys = null, ?callable $still = null): ?array
{
    $keys ??= kopiaKeysKept($settings);
    if ($keys === null) {
        return null;
    }
    $all = backupDeclined();
    $list = fn (string $k): array => array_values(array_filter((array) ($all[$k]['value'] ?? []), 'is_string'));
    $seen = $list('notice|kopia_keys_seen');
    $known = $list('notice|kopia_keys_known');
    $was = [$seen, $known];
    $now = [];
    foreach ($keys['partners'] as $p) {
        $now[$p['id']] = true;
        foreach ($p['got'] as $what) {
            $of = "$p[id]|$what|" . ($what === 'env' ? backupSetting($settings, 'general', 'dumps_share', '') . '|' : "$keys[share]|$keys[rel]") . '|';
            if (!array_filter($seen, fn ($x) => str_starts_with($x, $of))) {
                $seen[] = $of . $p['name'];
            }
            $known = array_values(array_diff($known, ["$p[id]|past"]));         // they go there again: once that ends, it is said again
        }
    }
    if ([$seen, $known] !== $was) {
        $put = fn (string $k, array $v): array => $v ? [$k => ['value' => array_slice($v, -200), 'time' => $all[$k]['time'] ?? time()]] : [];
        $all = $put('notice|kopia_keys_seen', $seen) + $put('notice|kopia_keys_known', $known) + array_diff_key($all, ['notice|kopia_keys_seen' => 1, 'notice|kopia_keys_known' => 1]);
        try {
            backupDeclineWrite($all);
        } catch (Throwable $e) {
            logLine('Mr. Backup: where Kopia\'s keys went could not be noted: ' . $e->getMessage());
        }
    }
    $still ??= function (string $share, string $rel) use ($settings): bool {
        $dir = "/mnt/user/$share/$rel";
        return backupChildDataset($share, $rel) === null
            && (backupPathAsleep("$dir/x", $settings, sleepingDisks()) || (bool) array_filter(@scandir($dir) ?: [], fn ($f) => (bool) preg_match('/\.(config|kopia-password)$/D', $f)));
    };
    $past = [];
    foreach ($seen as $x) {
        $m = explode('|', $x, 5);
        if (count($m) !== 5 || isset($now[$m[0]]) || in_array("$m[0]|past", $known, true)) {
            continue;
        }
        [$id, $what, $share, $rel, $name] = $m;
        // Kopia moved its config folder: the one it used before may still lie there and go along
        if ($what === 'folder' && [$share, $rel] !== [$keys['share'], $keys['rel']] && $still($share, $rel)) {
            continue;
        }
        $past[$id] = ['id' => $id, 'name' => $name, 'shares' => array_values(array_unique([...($past[$id]['shares'] ?? []), $share]))];
    }
    return $keys + ['past' => array_values($past), 'known' => $known];
}

/** Of the last look at the server (setup-plan.json) what the overview goes by: its shares, containers and VMs - read anew only once the file changed */
function backupPlanParts(): array
{
    $part = fn (?array $j, string $k, array $of): array => array_map(fn ($x) => array_intersect_key($x, array_flip($of)), array_filter(is_array($j[$k] ?? null) ? $j[$k] : [], 'is_array'));
    return metricsCached(BACKUP_DATA_DIR . '/state/setup-plan.json', fn (string $f) => ['shares' => ($j = readJson($f))['shares'] ?? null,
        'containers' => $part($j, 'containers', ['name', 'binds']), 'vms' => $part($j, 'vms', ['name', 'disks'])]);
}

/** Why the backup place can't go to a partner, as the last look at the server says (setup-plan.json) - null: it can, or not known */
function backupPlaceWhy(array $settings, ?array $plan = null): ?string
{
    $plan ??= backupPlanParts();
    $row = array_column(is_array($plan['shares'] ?? null) ? $plan['shares'] : [], null, 'name')[(string) backupSetting($settings, 'general', 'dumps_share')] ?? null;
    if (!is_array($row) || ($row['partner_ok'] ?? null) !== false) {
        return null;
    }
    return is_string($row['partner_why'] ?? null) && preg_match('/^[a-z_]{1,40}$/D', $row['partner_why']) ? $row['partner_why'] : 'no_dataset';
}

/**
 * What the page needs to say what goes to a partner with the backup place - the whole share does (engine: the unit `place` is
 * its dataset): `place_other` what lies in the share beside the place ([] nothing, null not known: its pool sleeps; in the
 * office's own share nothing counts), `place_flash` when the flash archive in it was written (null: none - it stays there when
 * the flash is saved another way later), `place_left` (the office's share only) the bytes of restore/ and the found packages
 *
 * @param array<string, bool> $asleep sleepingDisks()
 * @return array{place_other:?list<string>, place_flash:?int, place_left?:int}
 */
function backupPlaceHolds(array $share, array $asleep, string $mnt = '/mnt'): array
{
    $name = (string) ($share['name'] ?? '');
    $own = $name === BACKUP_OFFICE_SHARE;
    $dir = $own ? BACKUP_DESK_DIR : 'unraid-backup';
    $out = ['place_other' => [], 'place_flash' => null];
    $other = [];
    foreach (array_filter(array_map('trim', explode(',', (string) ($share['locations'] ?? '')))) as $base) {
        if (!preg_match('/^[A-Za-z0-9_.-]+$/D', $base)) {
            continue;
        }
        if (baseAsleep($base, $asleep)) {
            $out['place_other'] = null;
            continue;
        }
        $t = @filemtime("$mnt/$base/$name/$dir/flash/flash.tar.gz");
        $out['place_flash'] = $t ? max($t, (int) $out['place_flash']) : $out['place_flash'];
        if ($own) {
            $paths = array_filter(["$mnt/$base/$name/restore", ...(glob("$mnt/$base/$name/$dir/found-*", GLOB_ONLYDIR) ?: [])], 'is_dir');
            [$exit, $text] = $paths ? run(['timeout', '3', 'du', '-s', '-B1', '-x', ...array_values($paths)], 5) : [1, ''];
            $out['place_left'] = ($out['place_left'] ?? 0) + ($exit === 0 && preg_match_all('/^(\d+)\t/m', $text, $m) ? array_sum(array_map('intval', $m[1])) : 0);
            continue;
        }
        foreach (@scandir("$mnt/$base/$name") ?: [] as $n) {
            if ($n[0] !== '.' && $n !== $dir && !storeroomName($n)) {
                $other[$n] = true;
            }
        }
    }
    $other = array_map('strval', array_keys($other));
    natcasesort($other);
    if (!$own && ($other || $out['place_other'] !== null)) {
        $out['place_other'] = array_slice(array_values($other), 0, 200);
    } elseif ($own) {
        $out['place_other'] = [];
    }
    return $out;
}

/** Where the declines lie: his folder in the data folder (root only; tests point it elsewhere) */
function backupDeclineFile(): string
{
    return ($GLOBALS['backupDeclineDir'] ?? DATA_DIR . '/backup') . '/declined.json';
}

/** key => {value, time[, missing: the plan that first didn't find it any more (backupDeclineForget())][, told: reminded of it (backupLaterTick())]}: only entries in exactly that shape */
function backupDeclined(): array
{
    $j = readJson(backupDeclineFile());
    $out = [];
    foreach (is_array($j['keys'] ?? null) ? $j['keys'] : [] as $k => $d) {
        if (is_string($k) && preg_match(BACKUP_DECLINE_KEY, $k) && is_array($d) && array_key_exists('value', $d) && backupDeclineValueOk($d['value']) && is_int($d['time'] ?? null)) {
            $out[$k] = ['value' => $d['value'], 'time' => $d['time']] + array_filter(['missing' => $d['missing'] ?? null, 'told' => $d['told'] ?? null], 'is_int');
        }
    }
    return $out;
}

/** A proposal's value as the page has it: null, a string, or a list of strings */
function backupDeclineValueOk(mixed $v): bool
{
    if ($v === null || (is_string($v) && strlen($v) <= 400)) {
        return true;
    }
    return is_array($v) && array_is_list($v) && count($v) <= 200 && !array_filter($v, fn ($x) => !is_string($x) || strlen($x) > 400);
}

function backupDeclineWrite(array $all): void
{
    $dir = dirname(backupDeclineFile());
    if (!is_dir($dir) && !@mkdir($dir, 0700, true)) {
        throw new Problem('setup_bad_decisions', ['detail' => $dir]);
    }
    writeAtomic(backupDeclineFile(), jsonEncode(['v' => 1, 'keys' => (object) $all]) . "\n", 0600, 0, 0);
}

/** «Leave out» in the apply dialog: remembered with the value proposed (the newest BACKUP_DECLINE_MAX) */
function backupDecline(string $key, mixed $value): array
{
    if (!preg_match(BACKUP_DECLINE_KEY, $key) || !backupDeclineValueOk($value)) {
        throw new Problem('bad_request');
    }
    $all = backupDeclined();
    unset($all[$key]);
    $all[$key] = ['value' => $value, 'time' => time()];
    uasort($all, fn ($a, $b) => $b['time'] <=> $a['time']);
    backupDeclineWrite(array_slice($all, 0, BACKUP_DECLINE_MAX, true));
    return ['ok' => true, 'declined' => (object) backupDeclined()];
}

/**
 * 2.0.3: a «Leave out» ends with the thing it was said of — a new share, app or VM that later gets the same name is proposed
 * like any other. Looked at with every plan ($plan: the engine's, for all three) and when Unraid's shares change
 * (backupSharesTick(), the shares alone). Forgotten only what is known to be gone, never what just can't be seen:
 *   a share      not in Unraid's list (shares.ini) and without a cfg on the flash while the array runs — a sleeping pool's
 *                is listed, a missing pool's keeps its cfg — and the plan didn't find it either
 *   an app       (also a container's `dump`/`nextcloud`) Docker answered for this plan, and it knows no container and no
 *                Compose project of that name; a stack brought down still has its project on the flash, its containers' names
 *                begin with it or stand in its compose files
 *   a VM         the VM service answered and doesn't list it
 * An app or a VM only at the second plan in a row without it (`missing`) — one being made anew just then, a docker.img made
 * anew, is no end; and Docker without a single container says nothing about any of them.
 * Nothing declined after that plan was made. $h (the tests): shares_ini, shares_dir, array, stacks.
 *
 * @return list<string> the keys forgotten
 */
function backupDeclineForget(?array $plan = null, array $h = []): array
{
    $all = backupDeclined();
    if ($plan !== null && ($still = backupLaterStill($all, $plan)) !== $all) {
        backupDeclineWrite($all = $still);
    }
    $of = [];
    foreach ($all as $key => $d) {
        if (preg_match('/^(share|app|vm|dump|nextcloud)\|([^|]+)\|/', $key, $m) && ($plan === null || $d['time'] < (int) ($plan['time'] ?? 0))) {
            $of[$m[1]][$key] = $m[2];
        }
    }
    if (!$of) {
        return [];
    }
    $names = fn (string $list, string $field = 'name'): array => array_flip(array_filter(array_column(is_array($plan[$list] ?? null) ? $plan[$list] : [], $field), fn ($n) => is_string($n) && $n !== ''));
    $gone = $away = [];
    $looked = [];
    $dir = $h['shares_dir'] ?? OFFICE_SHARES_CFG_DIR;
    $ini = readCfg($h['shares_ini'] ?? OFFICE_SHARES_INI, true);
    if ($ini && is_dir($dir) && ($h['array'] ?? fn (): bool => arrayRunning())()) {
        $there = $ini + array_flip(array_filter(array_column($ini, 'name'), 'is_string'));
        foreach (is_array($plan['shares'] ?? null) ? $plan['shares'] : [] as $s) {
            if (is_string($s['name'] ?? null) && ($s['exists'] ?? null) !== false) {
                $there[$s['name']] = true;
            }
        }
        $gone += array_filter($of['share'] ?? [], fn (string $n): bool => !isset($there[$n]) && !is_file("$dir/$n.cfg"));
    }
    if (($plan['docker_service'] ?? null) === true && is_array($plan['containers'] ?? null) && $plan['containers']) {
        $plain = fn (string $n): string => (string) preg_replace('/[^a-z0-9]/', '', strtolower($n));       // Compose shortens a stack's name its own way
        $there = [];
        foreach (array_keys($names('containers') + $names('containers', 'project')) as $n) {
            $there[$plain((string) $n)] = true;
        }
        $down = [];
        foreach (($h['stacks'] ?? fn (): array => waComposeProjects([]))() as $p) {
            if (!isset($there[$plain($p['project'])])) {
                $down[] = [$plain($p['project']), $plain($p['name']), implode("\n", array_map(fn (string $f): string => (string) @file_get_contents($f), $p['files']))];
            }
        }
        $looked = ($of['app'] ?? []) + ($of['dump'] ?? []) + ($of['nextcloud'] ?? []);
        $away = array_filter($looked, function (string $n) use ($there, $down, $plain): bool {
            foreach ($down as [$project, $name, $files]) {
                if (($project !== '' && str_starts_with($plain($n), $project)) || $plain($n) === $name || str_contains($files, $n)) {
                    return false;
                }
            }
            return !isset($there[$plain($n)]);
        });
    }
    if (($plan['vm_service'] ?? null) === true && is_array($plan['vms'] ?? null)) {
        $there = $names('vms');
        $looked += $of['vm'] ?? [];
        $away += array_filter($of['vm'] ?? [], fn (string $n): bool => !isset($there[$n]));
    }
    $was = $all;
    foreach (array_keys($looked) as $key) {
        $first = $all[$key]['missing'] ?? null;
        if (!isset($away[$key])) {
            unset($all[$key]['missing']);
        } elseif ($first === null || $first > (int) $plan['time']) {
            $all[$key]['missing'] = (int) $plan['time'];
        } elseif ($first < (int) $plan['time']) {
            $gone[$key] = $away[$key];
        }
    }
    if ($gone || $all !== $was) {
        backupDeclineWrite(array_diff_key($all, $gone));
    }
    if ($gone) {
        logLine('Backup: declined proposals forgotten, what they were about is gone: ' . implode(', ', array_keys($gone)));
    }
    return array_map('strval', array_keys($gone));
}

/**
 * 2.0.4: a new thing left open in the setup's dialog («Decide later»: share|<name>|decide_later, vm|…, app|… with its new
 * containers, share|<name>|folders_later with a share's new folders) is left open only while it is new: once settings.ini
 * knows it - decided here, in another tab, in a terminal - or the folder waits no more, the note ends. Nothing left open
 * after that plan was made; a share asleep right now says nothing about its folders. The whole list of known containers that 2.0.3
 * left out (docker|known) still holds for the new ones in it: a name goes with its container - a second one of that name is asked about.
 *
 * @param array<string, array{value:mixed, time:int}> $all
 * @return array<string, array{value:mixed, time:int}>
 */
function backupLaterStill(array $all, array $plan): array
{
    $o = is_array($plan['O'] ?? null) ? $plan['O'] : [];
    $rows = array_column(is_array($plan['shares'] ?? null) ? $plan['shares'] : [], null, 'name');
    $there = ($plan['docker_service'] ?? null) === true ? array_filter(array_column(is_array($plan['containers'] ?? null) ? $plan['containers'] : [], 'name'), 'is_string') : [];
    foreach ($all as $key => $d) {
        if ($d['time'] >= (int) ($plan['time'] ?? 0)) {
            continue;
        }
        if ($key === 'docker|known' && $there && is_array($d['value']) && ($open = array_diff($d['value'], (array) ($o['docker|known'] ?? []))) && ($gone = array_diff($open, $there))) {
            $all[$key]['value'] = array_values(array_diff($d['value'], $gone));
            if (count($gone) === count($open)) {
                unset($all[$key]);
            }
            continue;
        }
        if (!preg_match('/^(share|app|vm)\|([^|]+)\|(decide_later|folders_later)$/D', $key, $m)) {
            continue;
        }
        $value = is_array($d['value']) ? $d['value'] : [];
        if ($m[3] === 'folders_later') {
            $row = $rows[$m[2]] ?? null;
            if (!is_array($row) || !is_array($row['waiting'] ?? null) || !empty($row['pool_asleep'])) {
                continue;
            }
            $value = array_values(array_intersect($value, array_filter(array_column($row['waiting'], 'dir'), 'is_string')));
            if ($value) {
                $all[$key]['value'] = $value;
            } else {
                unset($all[$key]);
            }
        } elseif ($m[1] === 'app' ? !array_diff($value, (array) ($o['docker|known'] ?? [])) : isset($o["$m[1]|$m[2]|mode"])) {
            unset($all[$key]);
        }
    }
    return $all;
}

const BACKUP_LATER_EVERY = 3600;             // s between two looks for something left open so long
const BACKUP_LATER_REMIND = 30 * 86400;     // s after which it is said once

/**
 * 2.0.4: what the user left open on purpose is no news - the engine keeps quiet about it (left_open_load()). After 30 days one kind
 * word, a single time for each: noted with it (`told`), so it ends with it - decided meanwhile, gone, or left open anew (then the 30
 * days begin anew). Only kept once it was sent. $now, $h (settings, send, look: also within the hour) for the tests; the names said
 *
 * @return list<string>
 */
function backupLaterTick(?int $now = null, ?array $h = null): array
{
    static $last = 0.0;
    $mono = hrtime(true) / 1e9;
    if ($h === null && $last > 0 && $mono - $last < BACKUP_LATER_EVERY) {
        return [];
    }
    $last = $mono;
    $now ??= time();
    $all = backupDeclined();
    $due = array_filter($all, fn (array $d, string $k): bool => preg_match('/^(share|app|vm)\|[^|]+\|(decide_later|folders_later)$/D', $k) && !isset($d['told']) && $now - $d['time'] >= BACKUP_LATER_REMIND, ARRAY_FILTER_USE_BOTH);
    if (!$due || !in_array('backup', staffHired($GLOBALS['agentStaffFile'] ?? null), true)) {
        return [];
    }
    // decided since the last look at the server (a terminal, another tab)? Then there is nothing to say
    $o = [];
    foreach (backupReadSettings($h['settings'] ?? BACKUP_DATA_DIR . '/settings.ini') as $section => $lines) {
        foreach ($lines as $key => $values) {
            $o["$section|$key"] = $values;
        }
    }
    $due = array_intersect_key($due, backupLaterStill($due, ['O' => $o, 'time' => $now + 1]));
    if (!$due) {
        return [];
    }
    $names = [];
    foreach ($due as $k => $d) {
        [, $name, $what] = explode('|', $k);
        $names = [...$names, ...($what === 'folders_later' && is_array($d['value']) ? array_map(fn (string $f): string => "$name/$f", $d['value']) : [$name])];
    }
    $lang = officeNotifyLang();
    $list = implode(', ', array_slice($names, 0, 8)) . (count($names) > 8 ? ' … (+' . (count($names) - 8) . ')' : '');
    $sent = ($h['send'] ?? 'officeNotify')(officeNotifyText('backup', 'notify.left_open.subject', [], $lang), officeNotifyText('backup', 'notify.left_open', ['list' => $list], $lang),
        'normal', '', officeNotifyLink('#/backup/setup'), 'backup', 'left_open');
    if (!$sent) {
        return [];
    }
    foreach (array_keys($due) as $k) {
        $all[$k]['told'] = $now;
    }
    backupDeclineWrite($all);
    logLine('Backup: left open for 30 days, said once: ' . implode(', ', $names));
    return $names;
}

/**
 * 2.0.1: the partners the backup place stays away from by the user's word, as this Apply has them - ids the plan doesn't know
 * any more fall out. Kept under the place's key, the list of ids: 2.0.0 reads it as its own «Leave out»
 *
 * @param array<string> $ids
 */
function backupPlaceLocalSave(array $ids): void
{
    $key = 'general|partner_place';
    $ids = array_values($ids);
    $all = backupDeclined();
    if (($all[$key]['value'] ?? []) === $ids) {
        return;
    }
    unset($all[$key]);
    backupDeclineWrite($ids ? [$key => ['value' => $ids, 'time' => time()]] + $all : $all);
}

/** … as an Apply sent it, waiting for the engine's word on that Apply (backupPlaceLocalSettle()) */
function backupPlaceLocalFile(): string
{
    return dirname(backupDeclineFile()) . '/place-local.json';
}

/**
 * K25: what an Apply answers of the notes («Decide later», a «Leave out» of a new thing): key => what stays open of it, null for
 * none of it. Only keys there is a note for
 *
 * @return array<string, list<string>|null>
 */
function backupAnsweredOk(mixed $answered): array
{
    return array_filter(is_array($answered) ? $answered : [], fn (mixed $v, int|string $k): bool => preg_match('/^(share|app|vm|dump|nextcloud|docker)\|/', (string) $k) && preg_match(BACKUP_DECLINE_KEY, (string) $k)
        && ($v === null || (is_array($v) && backupDeclineValueOk($v))), ARRAY_FILTER_USE_BOTH);
}

/** … once the engine wrote them: the notes go, or are shortened with their day and reminder kept; one made anew since that Apply ($since) stays */
function backupAnsweredSettle(array $answered, int $since): void
{
    $all = $was = backupDeclined();
    foreach ($answered as $key => $left) {
        if (!isset($all[$key]) || $all[$key]['time'] > $since) {
            continue;
        }
        $open = is_array($left) && is_array($all[$key]['value']) ? array_values(array_intersect($all[$key]['value'], $left)) : [];
        if ($open) {
            $all[$key]['value'] = $open;
        } else {
            unset($all[$key]);
        }
    }
    if ($all !== $was) {
        backupDeclineWrite($all);
    }
}

/** @param array<string> $ids @param array<string, list<string>|null> $answered backupAnsweredOk() */
function backupPlaceLocalAsk(array $ids, array $answered = []): void
{
    $dir = dirname(backupPlaceLocalFile());
    if (!is_dir($dir) && !@mkdir($dir, 0700, true)) {
        throw new Problem('setup_bad_decisions', ['detail' => $dir]);
    }
    writeAtomic(backupPlaceLocalFile(), jsonEncode(['v' => 1, 'ids' => array_values($ids), 'time' => time()] + ($answered ? ['answered' => $answered] : [])) . "\n", 0600, 0, 0);
}

/**
 * «Stays here» is stored only once the engine wrote the settings of the Apply that carried it (state/setup-status.json,
 * `written`): refused or broken off before that, nothing was applied and nothing is remembered. $status: backupSetupStatus()
 */
function backupPlaceLocalSettle(?array $status = null): void
{
    clearstatcache(true, backupPlaceLocalFile());
    if (!is_file(backupPlaceLocalFile())) {
        return;
    }
    $ask = readJson(backupPlaceLocalFile());
    $status ??= backupSetupStatus();
    $since = is_int($ask['time'] ?? null) ? $ask['time'] : 0;
    if ($status['running'] || (int) ($status['started'] ?? 0) < $since) {
        if (abs(time() - $since) > 3600 && !$status['running']) {
            @unlink(backupPlaceLocalFile());               // that Apply never began
        }
        return;
    }
    if ($status['mode'] === 'apply' && $status['written'] === true && is_array($ask['ids'] ?? null)) {
        backupPlaceLocalSave(array_filter($ask['ids'], fn ($id) => is_string($id) && preg_match('/^[0-9a-f]{8}$/D', $id)));
        backupAnsweredSettle(backupAnsweredOk($ask['answered'] ?? null), $since);
    }
    @unlink(backupPlaceLocalFile());
}

/** Let go: of the declined proposals only the backup place's (2.0.1), the partners' gaps (2.0.2) and where Kopia's keys went (2.1.2) stay - they go with settings.ini, which stays */
function backupDeclineKeepPlace(): void
{
    $all = backupDeclined();
    $keep = array_intersect_key($all, ['general|partner_place' => 1, 'notice|place_cannot' => 1, 'notice|partner_left' => 1,
        'notice|kopia_keys_seen' => 1, 'notice|kopia_keys_known' => 1]);
    if ($keep && $keep !== $all) {
        backupDeclineWrite($keep);
    } elseif (!$keep) {
        @unlink(backupDeclineFile());
    }
}

/** «Propose again»: the decline forgotten */
function backupDeclineUndo(string $key): array
{
    if (!preg_match(BACKUP_DECLINE_KEY, $key)) {
        throw new Problem('bad_request');
    }
    $all = backupDeclined();
    unset($all[$key]);
    backupDeclineWrite($all);
    return ['ok' => true, 'declined' => (object) backupDeclined()];
}

/**
 * What goes to partner $id now, as backupPartnerRate() reckons it. Engine 2.73 sends several datasets at once while that
 * moves clearly more (status.json partner.streams, current = the one going on longest): then `units` (their names, the
 * longest first), `bytes`/`estimate` their sums (the estimate only when every one has its own). With 2.73 the rate is
 * what the run moved to that partner so far (the finished ones and those going on - one count that only grows, across
 * units and however many go at once), the time left that of those going on at that rate. An engine before 2.73: the
 * unit's own count, as before.
 */
function backupPartnerCurrent(array $status, string $id): array
{
    $cur = (array) $status['partner']['current'];
    $one = ['unit' => (string) ($cur['unit'] ?? ''), 'since' => (int) ($cur['since'] ?? 0), 'bytes' => (int) ($cur['bytes'] ?? 0),
            'estimate' => is_int($cur['estimate'] ?? null) && $cur['estimate'] > 0 ? $cur['estimate'] : null];
    if (!is_array($status['partner']['streams'] ?? null)) {
        return backupPartnerRate($one, $id);                // an engine before 2.73: this unit's own count
    }
    $streams = array_values(array_filter($status['partner']['streams'], fn ($x) => is_array($x) && ($x['id'] ?? null) === $id && is_string($x['unit'] ?? null)));
    $bytes = 0;
    $estimate = 0;
    foreach ($streams as $x) {
        $bytes += max(0, (int) ($x['bytes'] ?? 0));
        $estimate = $estimate !== null && is_int($x['estimate'] ?? null) && $x['estimate'] > 0 ? $estimate + $x['estimate'] : null;
    }
    $moved = $bytes;
    foreach ((array) ($status['partner']['done'] ?? []) as $d) {
        if (is_array($d) && ($d['id'] ?? null) === $id) {
            $moved += max(0, (int) ($d['bytes'] ?? 0));
        }
    }
    $key = "$id|run|" . (int) ($status['started'] ?? 0);
    if (count($streams) < 2) {
        return backupPartnerRate($one, $id, $moved, $key);
    }
    return backupPartnerRate(['unit' => $one['unit'], 'since' => $one['since'], 'bytes' => $bytes, 'estimate' => $estimate, 'units' => array_column($streams, 'unit')],
        $id, $moved, $key);
}

const BACKUP_PARTNER_RATE_FILE   = 'backup-partner-rate.json';   // in RUN_DIR: the samples of the transfer going on (RAM, gone with the agent)
const BACKUP_PARTNER_RATE_WINDOW = 600;                           // the median rate of the last 10 minutes (like Jack Emby's live panel)
const BACKUP_PARTNER_RATE_EVERY  = 10;                            // the engine writes current.bytes every 10 s (2.42)

/**
 * The rate of the transfer going on (engine 2.42: status.json partner.current.bytes every 10 s, current.estimate from
 * zfs send -nP before the send): every look keeps a sample [time, bytes] of the current unit in RAM, the speed is the
 * median of the rates between the samples of the last 10 minutes (Jack Emby's way, agent/desks/jack-progress.php
 * jackProgressSpeed()), the time left what is left of the estimate at that speed. Gives the current back with `rate`
 * (bytes/s, null before the second sample), `eta` (seconds, null without an estimate or a rate).
 */
function backupPartnerRate(array $cur, string $id, ?int $moved = null, ?string $key = null): array
{
    $file = RUN_DIR . '/' . BACKUP_PARTNER_RATE_FILE;
    $key ??= "$id|{$cur['unit']}|{$cur['since']}";
    $count = $moved ?? $cur['bytes'];        // 2.73, several at once: what the run moved to that partner so far
    $now = time();
    $kept = readJson($file);
    $samples = is_array($kept) && ($kept['key'] ?? null) === $key && is_array($kept['samples'] ?? null) ? $kept['samples'] : [];
    $last = $samples ? $samples[count($samples) - 1] : null;
    // a new count only (the engine writes every 10 s; the page asks every few seconds — the same bytes twice tell nothing)
    if ($last === null || ($count !== $last[1] && $now - $last[0] >= BACKUP_PARTNER_RATE_EVERY - 1)) {
        $samples[] = [$now, $count];
        $samples = array_values(array_filter($samples, fn ($x) => is_array($x) && $x[0] >= $now - BACKUP_PARTNER_RATE_WINDOW - BACKUP_PARTNER_RATE_EVERY));
        try {
            writeAtomic($file, jsonEncode(['key' => $key, 'samples' => array_slice($samples, -80)]), 0600, 0, 0);
        } catch (Throwable $e) {
            // RAM full or gone: no rate this round
        }
    }
    $rate = backupMedianRate($samples, $now);
    $cur['rate'] = $rate;
    $cur['eta'] = $rate !== null && $rate > 0 && $cur['estimate'] !== null ? (int) ceil(max(0, $cur['estimate'] - $cur['bytes']) / $rate) : null;
    return $cur;
}

/** The median of the rates between consecutive samples [time, bytes] within the window (null before two samples) */
function backupMedianRate(array $samples, int $now): ?float
{
    $rates = [];
    for ($i = 1; $i < count($samples); $i++) {
        [$a, $b] = [$samples[$i - 1], $samples[$i]];
        if ($b[0] > $a[0] && $a[0] >= $now - BACKUP_PARTNER_RATE_WINDOW - BACKUP_PARTNER_RATE_EVERY) {
            $rates[] = max(0, $b[1] - $a[1]) / ($b[0] - $a[0]);
        }
    }
    if (!$rates) {
        return null;
    }
    sort($rates);
    $n = count($rates);
    return $n % 2 ? $rates[intdiv($n, 2)] : ($rates[$n / 2 - 1] + $rates[$n / 2]) / 2;
}

/**
 * Mr. Restori's restore drill as Mr. Backupsy's one line shows it — read from its certificate (data/restore-drill.json,
 * interface 1) only: how the last complete drill went, when, how many items it proved of how many, what failed
 */
function backupDrillLine(?array $cert = null): ?array
{
    $cert ??= readJson(DATA_DIR . '/restore-drill.json');
    $last = ($cert['interface'] ?? 0) === 1 && is_array($cert['last'] ?? null) ? $cert['last'] : null;
    if (!$last || !in_array($last['result'] ?? '', ['passed', 'failed'], true)) {
        return null;
    }
    $failed = [];
    foreach ((array) ($cert['items'] ?? []) as $it) {
        if (is_array($it) && ($it['result'] ?? '') === 'failed' && is_string($it['name'] ?? null)) {
            $failed[$it['name']] = true;
        }
    }
    // a drill that proved nothing (every item «not checked» or asleep) is no «passed» (truth review T18)
    $unproven = $last['result'] === 'passed' && isset($last['proven']) && (int) $last['proven'] + (int) ($last['warnings'] ?? 0) === 0;
    return ['result' => $unproven ? 'unproven' : $last['result'], 'ended' => (int) ($last['ended'] ?? 0), 'proven' => (int) ($last['proven'] ?? 0),
            'total' => (int) ($last['items'] ?? 0), 'failed' => array_slice(array_keys($failed), 0, 4)];
}

/** Name, version and interface of the script ("backup.sh --about", since 2.5) */
function backupAbout(string $dir): array
{
    static $cache = [];
    $stamp = (int) @filemtime("$dir/lib/common.sh") . ':' . (int) @filemtime("$dir/backup.sh");
    if (($cache[$dir][0] ?? null) === $stamp) {
        return $cache[$dir][1];
    }
    $about = [];
    [$exit, $out] = run(['bash', "$dir/backup.sh", '--about'], 10);
    $j = $exit === 0 ? json_decode(trim($out), true) : null;
    if (is_array($j)) {
        $about = $j;
    } elseif (preg_match('/^UB_VERSION="([^"]+)"/m', (string) @file_get_contents("$dir/lib/common.sh"), $m)) {
        $about = ['version' => $m[1], 'interface' => 0];      // before 2.5
    }
    $cache[$dir] = [$stamp, $about];
    return $about;
}

/**
 * Is the script folder on a sleeping disk? Then reading it would wake the
 * disk up — every refresh. Only awake disks and pools are looked at.
 */
function backupHomeAsleep(string $dir, ?array $asleep = null, ?array $mounts = null, string $mnt = '/mnt', string $sharesDir = '/boot/config/shares'): bool
{
    $asleep ??= sleepingDisks();
    if (!in_array(true, $asleep, true)) {
        return false;
    }
    if (preg_match('#^/mnt/([^/]+)/#', $dir, $m) && !in_array($m[1], ['user', 'user0'], true)) {
        return $asleep[$m[1]] ?? false;
    }
    if (!preg_match('#^/mnt/user0?/(.+)$#', $dir, $m)) {
        return false;
    }
    // a share that lives on its pool only: that pool's sleep counts, not the array's — its folder isn't made before the first setup,
    // and «nowhere awake» was taken for «on a sleeping disk» (a user's report, 2026-12-15: «the engine is missing» on a new office)
    $cfg = readCfg("$sharesDir/" . explode('/', $m[1])[0] . '.cfg');
    if (($cfg['shareUseCache'] ?? '') === 'only' && ($cfg['shareCachePool'] ?? '') !== '' && array_key_exists($cfg['shareCachePool'], $asleep)) {
        return $asleep[$cfg['shareCachePool']];
    }
    foreach ($mounts ?? mountTable() as $mount) {
        if (preg_match('#^' . preg_quote($mnt, '#') . '/([^/]+)$#', $mount['mount'], $x) && !in_array($x[1], ['user', 'user0', 'disks', 'remotes', 'addons', 'rootshare'], true)
            && !($asleep[$x[1]] ?? false) && is_dir("$mnt/{$x[1]}/{$m[1]}")) {
            return false;
        }
    }
    return true;
}

function backupSettingsSummary(array $s): array
{
    $one = fn (string $section, string $key, ?string $default = null) => backupSetting($s, $section, $key, $default);
    $kopia = [];
    foreach (['latest', 'hourly', 'daily', 'weekly', 'monthly', 'annual'] as $k) {
        $kopia[$k] = $one('kopia', "keep_$k");
    }
    $names = fn (string $type) => array_values(array_map(fn ($k) => substr($k, strlen($type) + 1),
        array_filter(array_keys($s), fn ($k) => str_starts_with($k, "$type|"))));
    return [
        'server'        => $one('general', 'server'),
        'mount_root'    => $one('general', 'mount_root'),
        'view_root'     => $one('general', 'view_root'),
        'snap_prefix'   => backupSnapPrefixes($one('general', 'snap_prefix'))[0],     // what new snapshots are called
        'snap_prefixes' => backupSnapPrefixes($one('general', 'snap_prefix')),        // the engine's, older names too
        'btrfs_dir'     => $one('general', 'btrfs_snap_dir', '.btrfs-snap'),
        'dumps_share'   => $one('general', 'dumps_share'),
        'dumps_dir'     => backupDumpsPath((string) $one('general', 'dumps_share', '')),
        'keep_mounts'   => $one('general', 'keep_mounts', 'no') === 'yes',
        'zfs_retention' => $one('zfs', 'retention'),
        'btrfs_days'    => $one('btrfs', 'keep_days'),
        'docker_stop'   => $one('docker', 'stop', 'all'),
        'no_stop'       => array_values(array_unique(array_merge($s['docker']['no_stop'] ?? [], $s['docker']['skip'] ?? []))),   // skip: not backed up, keeps running too
        'flash'         => $one('flash', 'mode', 'off'),
        'libvirt'       => $one('libvirt', 'mode', 'tar'),
        'libvirt_img'   => readCfg('/boot/config/domain.cfg')['IMAGE_FILE'] ?? '/mnt/user/system/libvirt/libvirt.img',
        'kopia_enabled' => in_array(strtolower((string) $one('kopia', 'enabled', 'no')), ['yes', 'ja', '1', 'true'], true),
        'kopia_container' => $one('kopia', 'container'),
        'kopia_keep'    => $kopia,
        'kopia_ignore'  => array_values($s['kopia']['ignore'] ?? []),      // for every share without rules of its own (own_rules)
        'kopia_compression' => $one('kopia', 'compression', 'inherit'),
        'dumps'         => array_map(fn ($n) => ['container' => $n, 'type' => backupSetting($s, "dump|$n", 'type')], $names('dump')),
        'nextcloud'     => array_map(fn ($n) => ['container' => $n, 'preexisting' => backupSetting($s, "nextcloud|$n", 'preexisting_maintenance', 'abort')], $names('nextcloud')),
    ];
}

/**
 * Does a share's Kopia source have a list of ignore rules of its own? Then Kopia doesn't read the global ones there. The
 * user's rules; the engine's: folders of apps and VMs with a source of their own (in the backup place the one that keeps its
 * list from being empty), folders that stay local (new-local.json, kept-local.json). null: not known from here — on several
 * pools or disks a global rule read from the top may be written per pool into a list of its own.
 */
function backupShareOwnRules(array $s, string $share, ?string $state = null): ?bool
{
    if (array_filter($s["share|$share"]['kopia_ignore'] ?? [], fn ($r) => trim((string) $r) !== '')) {
        return true;
    }
    foreach (array_keys($s) as $key) {
        if (preg_match('/^(app|vm)\|/', (string) $key) && backupSetting($s, (string) $key, 'kopia', 'no') === 'yes'
            && ($share === backupSetting($s, 'general', 'dumps_share') || array_filter($s[$key]['folder'] ?? [], fn ($f) => str_starts_with((string) $f, "$share/")))) {
            return true;
        }
    }
    foreach (['new-local', 'kept-local'] as $f) {
        $j = readJson(($state ?? BACKUP_DATA_DIR . '/state') . "/$f.json");
        if (array_filter(is_array($j['folders'] ?? null) ? $j['folders'] : [], fn ($x) => is_array($x) && ($x['share'] ?? '') === $share)) {
            return true;
        }
    }
    $top = array_filter($s['kopia']['ignore'] ?? [], fn ($r) => str_contains(rtrim((string) $r, '/'), '/') && !preg_match('#^!?/?\*\*/#', (string) $r));
    return $top && str_contains((string) backupSetting($s, "share|$share", 'locations', ''), ',') ? null : false;
}

/** Shares as settings.ini knows them, with the last Kopia result of each */
function backupShares(array $s, array $history): array
{
    $last = [];
    foreach ($history as $run) {                       // newest first
        foreach ($run['kopia'] ?? [] as $k) {
            $last[$k['name']] ??= ['time' => $k['finished'] ?: $run['started'], 'ok' => $k['ok'], 'seconds' => $k['seconds']];
            if ($k['ok']) {
                $last[$k['name']]['good'] ??= $k['finished'] ?: $run['started'];
            }
        }
    }
    // file system of every pool and disk (/mnt/<name>): which local snapshots a share gets
    $baseFs = [];
    foreach (mountTable() as $m) {
        if (preg_match('#^/mnt/([^/]+)$#', $m['mount'], $x)) {
            $baseFs[$x[1]] = $m['fs'];
        }
    }
    $shares = [];
    foreach ($s as $key => $values) {
        if (!str_starts_with($key, 'share|')) {
            continue;
        }
        $name = substr($key, 6);
        $locations = array_values(array_filter(array_map('trim', explode(',', (string) backupSetting($s, $key, 'locations', '')))));
        $shares[] = [
            'name'       => $name,
            'mode'       => backupSetting($s, $key, 'mode', 'off'),
            'method'     => backupSetting($s, $key, 'method', 'auto'),
            'retention'  => backupSetting($s, $key, 'retention'),
            'kopia_retention' => backupSetting($s, $key, 'kopia_retention'),
            'ignores'    => $values['kopia_ignore'] ?? [],
            'own_rules'  => backupShareOwnRules($s, $name),         // then the global ones don't hold (null: not known)
            'excluded'   => $values['exclude_dataset'] ?? [],
            'locations'  => $locations,
            'fs'         => array_values(array_unique(array_map(fn ($l) => $baseFs[$l] ?? '', $locations))),
            'last'       => $last[$name] ?? null,
        ];
    }
    if (backupSetting($s, 'flash', 'mode') === 'snapshot') {
        $shares[] = ['name' => 'flash', 'mode' => 'kopia', 'method' => 'flash', 'retention' => null, 'kopia_retention' => null,
                     'ignores' => $s['flash']['kopia_ignore'] ?? [], 'own_rules' => true, 'excluded' => [], 'locations' => ['boot'], 'fs' => ['zfs'], 'last' => $last['flash'] ?? null, 'flash' => true];
    }
    usort($shares, fn ($a, $b) => strnatcasecmp($a['name'], $b['name']));
    return $shares;
}

/**
 * Apps and VMs with a Kopia source of their own (engine 2.19, lib/common.sh section 9): kind, name,
 * the folders it keeps, its own retention and rules, where Kopia finds it (<container path>/.apps|.vms/
 * <folder>, the container path from the policies the last check compared) and the last Kopia result
 * of "app:<name>" / "vm:<name>".
 */
function backupKopiaItems(array $s, array $history): array
{
    if (!in_array(strtolower((string) backupSetting($s, 'kopia', 'enabled', 'no')), ['yes', 'ja', '1', 'true'], true)) {
        return [];
    }
    $last = [];
    foreach ($history as $run) {                       // newest first
        foreach ($run['kopia'] ?? [] as $k) {
            if (preg_match('/^(app|vm):/', $k['name'])) {
                $last[$k['name']] ??= ['time' => $k['finished'] ?: $run['started'], 'ok' => $k['ok'], 'seconds' => $k['seconds']];
                if ($k['ok']) {
                    $last[$k['name']]['good'] ??= $k['finished'] ?: $run['started'];
                }
            }
        }
    }
    $paths = [];
    foreach (backupDrift()['policies'] ?? [] as $p) {
        if (in_array($p['kind'], ['app', 'vm'], true)) {
            $paths[$p['kind'] . ':' . $p['name']] = $p['path'];
        }
    }
    $items = [];
    foreach (['app', 'vm'] as $kind) {
        $names = array_map(fn ($k) => substr($k, strlen($kind) + 1), array_filter(array_keys($s), fn ($k) => str_starts_with($k, "$kind|")));
        sort($names, SORT_STRING);
        foreach ($names as $name) {
            if (backupSetting($s, "$kind|$name", 'kopia', 'no') !== 'yes') {
                continue;
            }
            $items[] = [
                'kind'      => $kind,
                'name'      => $name,
                'folders'   => array_values($s["$kind|$name"]['folder'] ?? []),
                'retention' => backupSetting($s, "$kind|$name", 'kopia_retention'),
                'ignores'   => array_values($s["$kind|$name"]['kopia_ignore'] ?? []),
                'path'      => $paths["$kind:$name"] ?? null,
                'last'      => $last["$kind:$name"] ?? null,
            ];
        }
    }
    return $items;
}

const BACKUP_KOPIA_KEEPS   = ['latest' => 7, 'hourly' => 0, 'daily' => 7, 'weekly' => 4, 'monthly' => 12, 'annual' => 3];   // the engine's defaults (lib/common.sh)

/**
 * «Retention at a glance» (2026-10-30): what is kept how long, per unit — settings.ini, the partners' last answers and the
 * pairs only (never a disk, never Kopia; $shares and $vms as backupShares()/backupVms() made them for the same state).
 * The rules are the engine's: a share's own «d w m» else [zfs] retention («7 4 6» unset), a share on btrfs [btrfs]
 * keep_days, a VM its own else its share's, an app its first folder's share, the flash as a package the backup place's;
 * Kopia per field its own else [kopia] keep_* (the engine's defaults unset), an app or VM without a source of its own
 * goes with its share. A partner's copies are kept by the partner's own rule (its door; never said to this office): here
 * which partner the unit goes to and how many copies it held at its last answer. `keep_theirs`: the pairs' «d w m» for
 * what this office keeps of a partner's. Off units are rows too.
 *
 * @param list<array> $shares
 * @param list<array> $vms
 * @param ?array $pstate partner/state.json, $pairs pairs.json (null: read them here — tests pass their own)
 */
function backupRetention(array $s, array $shares, array $vms, ?array $pstate = null, ?array $pairs = null): array
{
    $dwm = function (?string $r): ?array {
        return is_string($r) && preg_match('/^(\d+) (\d+) (\d+)$/D', trim($r), $m) ? ['d' => (int) $m[1], 'w' => (int) $m[2], 'm' => (int) $m[3]] : null;
    };
    $zfsSet = $dwm(backupSetting($s, 'zfs', 'retention'));
    $global = $zfsSet ?? ['d' => 7, 'w' => 4, 'm' => 6];
    $days = preg_match('/^\d+$/D', (string) backupSetting($s, 'btrfs', 'keep_days', '')) ? min(36500, (int) backupSetting($s, 'btrfs', 'keep_days')) : 7;     // at most what the engine holds
    $kopiaOn = in_array(strtolower((string) backupSetting($s, 'kopia', 'enabled', 'no')), ['yes', 'ja', '1', 'true'], true);
    $keep = [];
    $keepSet = false;
    foreach (BACKUP_KOPIA_KEEPS as $k => $def) {
        $v = backupSetting($s, 'kopia', "keep_$k");
        $keepSet = $keepSet || $v !== null;
        $keep[] = $v === null || trim($v) === '' ? $def : (preg_match('/^\d+$/D', trim($v)) ? (int) $v : null);    // null: «inherit» — Kopia's own
    }
    // a unit's own six (per field own or the global's); null: none of its own
    $kopiaOwn = function (?string $r) use ($keep): ?array {
        if (!is_string($r) || !preg_match('/^(\d+|inherit)( (\d+|inherit)){5}$/D', trim($r))) {
            return null;
        }
        $f = explode(' ', trim($r));
        return in_array(true, array_map(fn ($x) => $x !== 'inherit', $f), true)
            ? array_map(fn ($x, $i) => $x === 'inherit' ? $keep[$i] : (int) $x, $f, array_keys($f)) : null;
    };

    // the partners each unit goes to (settings.ini) and how many copies each held at its last answer (state.json)
    $pstate ??= function_exists('partnerStateRead') ? partnerStateRead() : ['pairs' => []];
    $byUnit = [];
    foreach (backupPartnersFromSettings($s) as $p) {
        $e = is_array($pstate['pairs'][$p['id']] ?? null) ? $pstate['pairs'][$p['id']] : [];
        $units = is_array($e['status']['units'] ?? null) ? $e['status']['units'] : null;
        foreach ($p['units'] as $u) {
            $snaps = $units !== null && is_array($units[$u] ?? null) ? ($units[$u]['snaps'] ?? null) : null;
            $byUnit[$u][] = ['id' => $p['id'], 'name' => $p['name'],
                             'holds' => is_array($snaps) ? count($snaps) : (is_int($snaps) ? $snaps : null),
                             'at' => is_int($e['status_time'] ?? null) ? $e['status_time'] : null];
        }
    }
    $place = (string) backupSetting($s, 'general', 'dumps_share', '');

    $units = [];
    $shareRow = [];
    foreach ($shares as $sh) {
        if (!empty($sh['flash'])) {
            continue;
        }
        $n = (string) $sh['name'];
        $mode = (string) ($sh['mode'] ?? 'off');
        $fs = array_values(array_filter((array) ($sh['fs'] ?? [])));
        $own = $dwm($sh['retention'] ?? null);
        if ($mode === 'off') {
            [$local, $how, $from] = [null, 'off', null];
        } elseif (($sh['method'] ?? '') === 'live' || ($fs && !array_intersect($fs, ['zfs', 'btrfs']))) {
            [$local, $how, $from] = [null, 'none', null];          // no snapshot: [share] method = live, or no file system that takes one
        } elseif ($fs && !in_array('zfs', $fs, true)) {
            [$local, $how, $from] = [['days' => $days], 'btrfs', 'global'];
        } else {
            [$local, $how, $from] = $own !== null ? [$own, 'own', null] : [$global, 'inherited', 'global'];
        }
        $k = $mode === 'kopia' && $kopiaOn ? ($kopiaOwn($sh['kopia_retention'] ?? null) ?? $keep) : null;
        $kHow = !$kopiaOn ? 'off' : ($mode !== 'kopia' ? 'not_offsite' : ($kopiaOwn($sh['kopia_retention'] ?? null) !== null ? 'own' : 'inherited'));
        $partners = array_merge($byUnit["share:$n"] ?? [], $n === $place ? ($byUnit['place'] ?? []) : []);
        $row = ['kind' => 'share', 'name' => $n, 'local' => $local, 'local_how' => $how, 'local_from' => $from,
                'kopia' => $k, 'kopia_how' => $kHow, 'kopia_from' => $kHow === 'inherited' ? 'global' : null,
                'partners' => $partners, 'partner_from' => null];
        $shareRow[$n] = $row;
        $units[] = $row;
    }
    // an app or a VM without a rule of its own goes with its share
    $via = function (array $row, ?string $share, bool $ownKopia, ?array $k, string $u) use ($shareRow, $byUnit, $kopiaOn): array {
        $sh = $share !== null ? ($shareRow[$share] ?? null) : null;
        if (!$ownKopia) {
            [$row['kopia'], $row['kopia_how'], $row['kopia_from']] = $sh && $sh['kopia'] !== null ? [$sh['kopia'], 'inherited', "share:$share"]
                : [null, $kopiaOn ? 'not_offsite' : 'off', null];
        } else {
            $row['kopia'] = $k;
        }
        $row['partners'] = $byUnit[$u] ?? [];
        if (!$row['partners'] && $sh && $sh['partners']) {
            [$row['partners'], $row['partner_from']] = [$sh['partners'], "share:$share"];
        }
        return $row;
    };
    $vmShare = array_column(array_map(fn ($v) => ['n' => (string) $v['name'], 's' => (string) ($v['share'] ?? '')], $vms), 's', 'n');
    $sections = fn (string $type) => array_values(array_map(fn ($k) => substr($k, strlen($type) + 1),
        array_filter(array_keys($s), fn ($k) => str_starts_with((string) $k, "$type|"))));
    $vmNames = $sections('vm');
    natcasesort($vmNames);
    foreach ($vmNames as $n) {
        $share = ($vmShare[$n] ?? '') !== '' ? $vmShare[$n] : null;
        $sh = $share !== null ? ($shareRow[$share] ?? null) : null;
        $own = $dwm(backupSetting($s, "vm|$n", 'retention'));
        if (backupSetting($s, "vm|$n", 'mode', 'snapshot') === 'off') {
            [$local, $how, $from] = [null, 'off', null];
        } elseif ($own !== null) {
            [$local, $how, $from] = [$own, 'own', null];
        } elseif ($sh !== null) {
            [$local, $how, $from] = [$sh['local'], $sh['local'] === null ? 'none' : 'inherited', $sh['local'] === null ? null : "share:$share"];
        } else {
            [$local, $how, $from] = [$global, 'inherited', 'global'];
        }
        $src = $kopiaOn && backupSetting($s, "vm|$n", 'kopia', 'no') === 'yes';
        $ko = $kopiaOwn(backupSetting($s, "vm|$n", 'kopia_retention'));
        $row = ['kind' => 'vm', 'name' => $n, 'local' => $local, 'local_how' => $how, 'local_from' => $from,
                'kopia' => null, 'kopia_how' => $src ? ($ko !== null ? 'own' : 'inherited') : 'not_offsite', 'kopia_from' => $src && $ko === null ? 'global' : null,
                'partners' => [], 'partner_from' => null];
        $units[] = $via($row, $share, $src, $src ? ($ko ?? $keep) : null, "vm:$n");
    }
    $appNames = $sections('app');
    natcasesort($appNames);
    foreach ($appNames as $n) {
        $first = (string) (array_values($s["app|$n"]['folder'] ?? [])[0] ?? '');
        $share = $first !== '' ? explode('/', ltrim($first, '/'))[0] : null;
        $sh = $share !== null ? ($shareRow[$share] ?? null) : null;
        [$local, $how, $from] = $sh !== null ? [$sh['local'], $sh['local'] === null ? 'none' : 'inherited', $sh['local'] === null ? null : "share:$share"]
            : [$global, 'inherited', 'global'];
        $src = $kopiaOn && backupSetting($s, "app|$n", 'kopia', 'no') === 'yes';
        $ko = $kopiaOwn(backupSetting($s, "app|$n", 'kopia_retention'));
        $row = ['kind' => 'app', 'name' => $n, 'local' => $local, 'local_how' => $how, 'local_from' => $from,
                'kopia' => null, 'kopia_how' => $src ? ($ko !== null ? 'own' : 'inherited') : 'not_offsite', 'kopia_from' => $src && $ko === null ? 'global' : null,
                'partners' => [], 'partner_from' => null];
        $units[] = $via($row, $share, $src, $src ? ($ko ?? $keep) : null, "app:$n");
    }
    // the flash: a package in the backup place (its history the place's snapshots, offsite and to a partner with it) or
    // a Kopia source of its own (the global keeps)
    $flash = (string) backupSetting($s, 'flash', 'mode', 'off');
    $pl = $shareRow[$place] ?? null;
    $row = ['kind' => 'flash', 'name' => 'flash', 'local' => null, 'local_how' => 'off', 'local_from' => null,
            'kopia' => null, 'kopia_how' => $kopiaOn ? 'not_offsite' : 'off', 'kopia_from' => null, 'partners' => [], 'partner_from' => null];
    if ($flash === 'tar') {
        $row = ['local' => $pl['local'] ?? null, 'local_how' => $pl === null ? 'none' : ($pl['local'] === null ? 'none' : 'inherited'),
                'local_from' => $pl !== null && $pl['local'] !== null ? "place:$place" : null,
                'kopia' => $pl['kopia'] ?? null, 'kopia_how' => $pl !== null && $pl['kopia'] !== null ? 'inherited' : $row['kopia_how'],
                'kopia_from' => $pl !== null && $pl['kopia'] !== null ? "place:$place" : null,
                'partners' => $byUnit['place'] ?? [], 'partner_from' => !empty($byUnit['place']) ? "place:$place" : null] + $row;
    } elseif ($flash === 'snapshot') {
        $row['local_how'] = 'none';
        if ($kopiaOn) {
            [$row['kopia'], $row['kopia_how'], $row['kopia_from']] = [$keep, 'inherited', 'global'];
        }
    }
    $units[] = $row;

    // differs: a rule of its own that isn't the global one
    $differ = 0;
    foreach ($units as &$u) {
        $u['differs'] = ($u['local_how'] === 'own' && $u['local'] !== $global) || ($u['kopia_how'] === 'own' && $u['kopia'] !== $keep);
        $differ += $u['differs'] ? 1 : 0;
    }
    unset($u);

    $theirs = [];
    foreach ($pairs ?? (function_exists('partnerPairs') ? partnerPairs() : []) as $p) {
        if (is_array($p['receive'] ?? null) && ($r = $dwm($p['receive']['retention'] ?? null)) !== null) {
            $theirs[] = ['id' => (string) $p['id'], 'name' => (string) $p['name'], 'retention' => $r];
        }
    }
    return ['local' => $global + ['set' => $zfsSet !== null], 'btrfs_days' => $days,
            'kopia' => ['on' => $kopiaOn, 'keep' => $keep, 'set' => $keepSet],
            'units' => $units, 'differ' => $differ, 'keep_theirs' => $theirs];
}

const BACKUP_DOCKER_LOOK   = 5;      // seconds Docker may take to say its version (B15)
const BACKUP_DOCKER_KEEP   = 30;     // an answer kept so long; a silence the house keeps (houseDockerSilent(), HOUSE_DOCKER_QUIET)

/**
 * Docker switched on but silent (B15, 2026-10-20: dockerd hung — every docker call of the desk waited its 20 s, a request
 * of the page held the agent's round for a minute)? The house's memo first (houseDockerSilent(): a docker call of the
 * house timed out lately), else `docker version` through houseDocker() with a short limit — a time-out there starts the
 * house's quiet time for every desk; an answer is kept a while (the monotonic clock). While it is silent the desk asks
 * Docker nothing else and says so. Docker switched off or not there: false (that is «Docker isn't running», not
 * silence). $GLOBALS['backupDockerProbe'] stands in for the tests.
 */
function backupDockerSilent(): bool
{
    static $until = 0.0;
    if (isset($GLOBALS['backupDockerProbe'])) {
        return !($GLOBALS['backupDockerProbe'])();
    }
    if (houseDockerSilent()) {
        return true;
    }
    if (bin('docker') === null || !file_exists('/var/run/docker.sock')) {
        return false;
    }
    $now = hrtime(true) / 1e9;
    if ($now < $until) {
        return false;
    }
    $until = $now + BACKUP_DOCKER_KEEP;
    return houseDocker(['version', '--format', '{{.Server.Version}}'], BACKUP_DOCKER_LOOK)[0] === 124;
}

/** Docker for the overview's look at new apps: 'silent' (B15: not asked now), 'off' (stopped: `docker ps` got no answer) or 'up' */
function backupDockerLook(): string
{
    return backupDockerSilent() ? 'silent' : (houseContainersKnown() === null ? 'off' : 'up');
}

/**
 * The containers for the overview: how many there are, how many run, which of the
 * running ones keep running for the snapshot (Kopia, docker|no_stop) — the engine
 * stops all other running ones (unless [docker] stop = none) — and the database dumps.
 */
function backupContainers(array $s): array
{
    if (backupDockerSilent()) {          // B15: said, never counted as none
        return ['up' => false, 'silent' => true, 'total' => 0, 'running' => 0, 'kept' => 0, 'stopped' => 0,
                'dumps' => count(array_filter(array_keys($s), fn ($k) => str_starts_with($k, 'dump|'))), 'kopia' => null];
    }
    $all = houseContainers();
    $running = array_keys(array_filter($all, fn ($c) => $c['running']));
    $keep = array_merge($s['docker']['no_stop'] ?? [], $s['docker']['skip'] ?? [], array_filter([backupSetting($s, 'kopia', 'container')]));
    $stopNone = backupSetting($s, 'docker', 'stop', 'all') === 'none';
    $kept = $stopNone ? $running : array_values(array_intersect($running, $keep));
    $kopia = (string) backupSetting($s, 'kopia', 'container', '');
    // up: Docker answers (its socket) — stopped, the page says so instead of nothing (1.43)
    return ['up' => bin('docker') !== null && file_exists('/var/run/docker.sock'),
            'total' => count($all), 'running' => count($running), 'kept' => count($kept),
            'stopped' => count($running) - count($kept), 'dumps' => count(array_filter(array_keys($s), fn ($k) => str_starts_with($k, 'dump|'))),
            'kopia' => $kopia === '' ? null : ['name' => $kopia, 'exists' => isset($all[$kopia]), 'running' => !empty($all[$kopia]['running'])]];
}

/**
 * The VMs and how the backup treats them: libvirt's list (live), [vm "<name>"] in
 * settings.ini, where their disks lie (from the last setup plan) and what the last
 * real run did with them (last-run.json, engine 2.16+). Empty while the VM service is off.
 */
function backupVms(array $s): array
{
    [$exit, $out] = run(['virsh', 'list', '--all', '--name'], 15);
    if ($exit !== 0) {
        return [];
    }
    $names = array_values(array_filter(array_map('trim', explode("\n", (string) $out)), fn ($n) => $n !== ''));
    $states = [];
    [$e2, $running] = run(['virsh', 'list', '--name'], 15);
    foreach (array_filter(array_map('trim', explode("\n", (string) $running))) as $n) {
        $states[$n] = 'running';
    }
    $plan = [];
    foreach (readJson(BACKUP_DATA_DIR . '/state/setup-plan.json')['vms'] ?? [] as $v) {
        if (is_array($v) && isset($v['name'])) {
            $plan[(string) $v['name']] = $v;
        }
    }
    $lastRun = readJson(BACKUP_DATA_DIR . '/state/last-run.json');
    $done = [];
    foreach ($lastRun['vms'] ?? [] as $v) {
        if (is_array($v) && isset($v['name'])) {
            $done[(string) $v['name']] = ['done' => (string) ($v['done'] ?? ''), 'seconds' => (int) ($v['seconds'] ?? 0),
                                          'snapshot' => !empty($v['snapshot']), 'time' => (int) ($lastRun['started'] ?? 0)];
        }
    }
    // a disk of it lies in a btrfs subvolume (engine 2.86.3): the plan says so, or the last check or run — whichever is newer
    $truth = backupTruth();
    $unheld = $truth['unheld_time'] !== null && $truth['unheld_time'] >= (int) @filemtime(BACKUP_DATA_DIR . '/state/setup-plan.json')
        ? array_merge([], ...array_column($truth['unheld'], 'vms')) : null;
    $vms = [];
    foreach ($names as $n) {
        $p = $plan[$n] ?? [];
        $share = '';
        foreach ($p['disks'] ?? [] as $d) {
            if (($d['share'] ?? '') !== '') {
                $share = (string) $d['share'];
                break;
            }
        }
        $vms[] = [
            'name'       => $n,
            'running'    => isset($states[$n]),
            'configured' => isset($s["vm|$n"]),
            'mode'       => backupSetting($s, "vm|$n", 'mode', 'snapshot'),
            'prepare'    => backupSetting($s, "vm|$n", 'prepare', 'none'),
            'retention'  => backupSetting($s, "vm|$n", 'retention'),
            'share'      => $share,
            'share_mode' => $share !== '' ? backupSetting($s, "share|$share", 'mode', 'off') : null,
            'snap'       => $p['snap'] ?? null,         // yes | block | live | missing | none - null: no plan yet
            'unheld'     => $unheld !== null ? in_array($n, $unheld, true) : !empty($p['unheld']),
            'own'        => array_values($p['own'] ?? []),
            'disks'      => array_values(array_map(fn ($d) => ['target' => (string) ($d['target'] ?? ''), 'source' => (string) ($d['source'] ?? ''),
                                'fs' => (string) ($d['fs'] ?? ''), 'dataset' => (string) ($d['dataset'] ?? '')], $p['disks'] ?? [])),
            'agent'      => $p['agent'] ?? null,
            'hostdev'    => (int) ($p['hostdev'] ?? 0),
            'tpm'        => !empty($p['tpm']),
            'last'       => $done[$n] ?? null,
        ];
    }
    usort($vms, fn ($a, $b) => strnatcasecmp($a['name'], $b['name']));
    return $vms;
}

// ===================================================================== history

/** @return array<string, array{name:string, kind:string, time:int, size:int, path:string}> newest first */
function backupLogs(): array
{
    $data = BACKUP_DATA_DIR;
    $logs = [];
    foreach (@scandir("$data/logs") ?: [] as $name) {
        if (!preg_match(BACKUP_LOG_NAME, $name, $m)) {
            continue;
        }
        $path = "$data/logs/$name";
        $time = isset($m[2]) && $m[2] !== ''
            ? (int) (DateTime::createFromFormat(strlen($m[3]) === 6 ? 'Ymd-His' : 'Ymd-Hi', "$m[2]-$m[3]")?->getTimestamp() ?: 0)
            : (int) @filemtime($path);
        $logs[$name] = ['name' => $name, 'kind' => $m[1] ?? 'unmount', 'time' => $time, 'size' => (int) @filesize($path), 'path' => $path];
    }
    uasort($logs, fn ($a, $b) => $b['time'] <=> $a['time']);
    return $logs;
}

/** The newest run in history.jsonl that checked the repository: its word («yes» / «no»), null when none did */
function backupKopiaLastWord(string $file): ?string
{
    $lines = @file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    foreach (array_reverse(array_slice($lines, -60)) as $line) {
        $j = json_decode($line, true);
        $state = is_array($j) ? ($j['kopia']['state'] ?? null) : null;
        if (in_array($state, ['yes', 'no'], true)) {
            return $state;
        }
    }
    return null;
}

/**
 * Finished backup runs, newest first: from history.jsonl, and for runs of
 * older versions (or before 2.5) read from their logs. Runs skipped because
 * the lock was busy (engine 2.20) are no runs: they go to $skips (newest first).
 */
/**
 * When the oldest backup run history.jsonl knows started (a skipped attempt is no run): older Kopia copies than that may be
 * another server's, e.g. the old one's before a move (the delete dialog of old sources says so, desk.js orphansPick()).
 * $all: the history still has every line (fewer than the engine's UB_HISTORY_MAX = 200), so that run is this server's first;
 * else it is only the oldest one kept. Null: no run of this server yet (between the first Apply and the end of the first run)
 * — every copy is then older (the second review, N2: the dialog lost its warning exactly then). The whole history is read only
 * when the file changed (a run adds a line): he looks often, a run ends once a night.
 */
function backupFirstRun(string $file, bool &$all = false): ?int
{
    static $memo = [];
    clearstatcache(true, $file);
    $st = @stat($file);
    $is = $st ? "$file:{$st['mtime']}:{$st['size']}:{$st['ino']}" : '-';
    if (($memo['is'] ?? null) === $is) {
        $all = $memo['all'];
        return $memo['first'];
    }
    $lines = @file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    $all = count($lines) < BACKUP_HISTORY_KEPT;
    $first = null;
    foreach ($lines as $line) {
        $j = json_decode($line, true);
        if (is_array($j) && ($j['result'] ?? '') !== 'skipped' && !empty($j['run']) && (int) ($j['started'] ?? 0) > 0) {
            $first = min($first ?? PHP_INT_MAX, (int) $j['started']);
        }
    }
    $memo = ['is' => $is, 'all' => $all, 'first' => $first];
    return $first;
}

function backupHistory(array $logs, ?string $runningRun, ?array &$skips = null, ?string $file = null): array
{
    $file ??= BACKUP_DATA_DIR . '/state/history.jsonl';
    $runs = [];
    $skips = [];
    // newest = finished last: history.jsonl gets a run's line when it ends, so a line is never older than the lines
    // before it — a run made after the clock was set back (B43: its start and name earlier) is still the last one
    $order = [];
    $key = PHP_INT_MIN;
    foreach (@file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $j = json_decode($line, true);
        if (is_array($j) && ($j['result'] ?? '') === 'skipped') {
            if ($skip = backupSkipRow($j)) {
                $skips[] = $skip;
            }
        } elseif (is_array($j) && !empty($j['run'])) {
            $runs[$j['run']] = backupRunFromStatus($j);
            $key = max($key === PHP_INT_MIN ? PHP_INT_MIN : $key + 1, $runs[$j['run']]['started']);
            $order[$j['run']] = $key;
        }
    }
    usort($skips, fn ($a, $b) => $b['time'] <=> $a['time']);
    $skips = array_slice($skips, 0, 20);
    foreach ($logs as $log) {
        if ($log['kind'] !== 'run') {
            continue;
        }
        $run = substr($log['name'], 4, 13);
        if (isset($runs[$run]) || $run === $runningRun) {
            continue;
        }
        $cache = $GLOBALS['backupLogCache'][$log['path']] ?? null;
        $stamp = $log['size'] . ':' . @filemtime($log['path']);
        if (!$cache || $cache[0] !== $stamp) {
            $cache = [$stamp, backupRunFromLog($log['path'], $run, $log['time'])];
            $GLOBALS['backupLogCache'][$log['path']] = $cache;
        }
        $runs[$run] = $cache[1];
    }
    uksort($runs, fn ($a, $b) => ($order[$b] ?? $runs[$b]['started']) <=> ($order[$a] ?? $runs[$a]['started']));
    return array_slice(array_values($runs), 0, BACKUP_HISTORY);
}

function backupRunFromStatus(array $j): array
{
    return [
        'run'        => (string) $j['run'],
        'started'    => (int) ($j['started'] ?? 0),
        'finished'   => (int) ($j['finished'] ?? 0),
        'result'     => (string) ($j['result'] ?? 'failed'),
        'message'    => (string) ($j['message'] ?? ''),
        // engine 2.65: the coded message's params (no_space_packages: place, free, need) - the shape of a warning's
        'message_params' => backupWarningItems([['code' => 'm', 'params' => $j['message_params'] ?? null]])[0]['params'],
        'errors'     => (int) ($j['errors'] ?? 0),
        'warnings'   => (int) ($j['warnings'] ?? 0),
        // engine 2.42: the warnings the office says in its own words (the VMs held otherwise than set up)
        'warning_items' => backupWarningItems($j['warning_items'] ?? null),
        'downtime'   => (int) ($j['downtime_s'] ?? 0),
        'dump_bytes' => (int) ($j['dump_bytes'] ?? 0),
        'packages'   => is_array($j['packages'] ?? null) ? ['apps' => (int) ($j['packages']['apps'] ?? 0), 'vms' => (int) ($j['packages']['vms'] ?? 0),
                            'errors' => (int) ($j['packages']['errors'] ?? 0), 'stale' => (int) ($j['packages']['stale'] ?? 0)] : null,
        'kopia'      => array_map(fn ($k) => ['name' => (string) $k['name'], 'ok' => (bool) $k['ok'], 'seconds' => (int) $k['seconds'], 'finished' => (int) ($k['finished'] ?? 0)],
                                  $j['kopia']['done'] ?? []),
        // engine 2.24: an array stop ended the run - the sources it didn't do are skipped (never failed), one maybe interrupted;
        // engine 2.28: those skipped because their pool slept (kopia.skipped_why) are apart - kopia_asleep
        'kopia_skipped' => backupKopiaSkipped($j['kopia'] ?? null, false),
        'kopia_asleep' => backupKopiaSkipped($j['kopia'] ?? null, true),
        // a run stopped by hand (or killed) in the middle of its uploads: how many sources of its plan it never got to - 0: a whole one
        'kopia_open' => backupKopiaOpen($j),
        // engine 2.28: what the run left out because it slept (asleep_pools = skip; null: not chosen, or an older engine)
        'asleep'     => backupAsleepRun($j['asleep'] ?? null),
        'kopia_interrupted' => is_string($j['kopia']['interrupted'] ?? null) && $j['kopia']['interrupted'] !== '' ? $j['kopia']['interrupted'] : null,
        'kopia_first' => null,
        // engine 2.70: the scheduled run waited for Ms. Moverelli's run before it started (agent/lib/nightorder.php)
        'order'      => nightOrderRow($j['order'] ?? null, 'waited_night') ?? nightOrderRow($j['order'] ?? null, 'waited_live'),
        // engine 2.27: the partner phase per partner (null: the run sent to no partner)
        'partner'    => backupPartnerRun($j['partner'] ?? null),
        // engine 2.63: per btrfs disk or pool what holds after the retention and the emergency brake (null: not looked)
        'btrfs'      => backupBtrfsRun($j['btrfs'] ?? null),
        'log'        => (string) ($j['log'] ?? ''),
        'version'    => (string) ($j['version'] ?? ''),
        'source'     => 'status',
    ];
}

/**
 * A run's coded warnings (engine 2.42, status.json warning_items: [{code, params: {key: value}}]) - the page says them
 * as warn_code.<code>. Only codes and params in the shape the engine writes, at most 20; everything else dropped.
 *
 * @return list<array{code: string, params: array<string, string>}>
 */
function backupWarningItems(mixed $items): array
{
    $out = [];
    foreach (is_array($items) ? array_slice($items, 0, 20) : [] as $w) {
        if (!is_array($w) || !is_string($w['code'] ?? null) || !preg_match('/^[a-z][a-z0-9_]{0,39}$/D', $w['code'])) {
            continue;
        }
        $params = [];
        foreach (is_array($w['params'] ?? null) ? $w['params'] : [] as $k => $v) {
            if (is_string($k) && preg_match('/^[a-z][a-z0-9_]{0,19}$/D', $k) && is_string($v) && preg_match('/^[^\x00-\x1f]{0,200}$/uD', $v)) {
                $params[$k] = $v;
            }
        }
        $out[] = ['code' => $w['code'], 'params' => $params];
    }
    return $out;
}

/**
 * How many Kopia sources a run planned and neither did nor left out on purpose: it was stopped by hand, or failed, before
 * them (an array stop names them itself, kopia_skipped). Only of a run that began to upload - one that ended before Kopia says nothing of it
 */
function backupKopiaOpen(array $j): int
{
    $k = $j['kopia'] ?? null;
    if (!is_array($k) || !in_array($j['result'] ?? null, ['aborted', 'failed'], true) || !is_array($k['done'] ?? null) || $k['done'] === []) {
        return 0;
    }
    $names = fn (mixed $l): array => array_filter((array) $l, 'is_string');
    return count(array_diff($names($k['planned'] ?? []), array_column(array_filter($k['done'], 'is_array'), 'name'), $names($k['skipped'] ?? [])));
}

/**
 * A run's skipped Kopia sources (status.json kopia.skipped): those the array stop skipped (engine 2.24 - no entry in
 * kopia.skipped_why), or with $asleep those skipped because their pool slept (engine 2.28 - why "asleep"). One held
 * because a part of it isn't there (2.87, why "part_missing") is in neither: the run's error names it
 */
function backupKopiaSkipped(mixed $kopia, bool $asleep): array
{
    if (!is_array($kopia)) {
        return [];
    }
    $why = is_array($kopia['skipped_why'] ?? null) ? $kopia['skipped_why'] : [];
    return array_values(array_filter((array) ($kopia['skipped'] ?? []),
        fn ($n) => is_string($n) && $n !== '' && ($why[$n] ?? null) !== 'part_missing' && (($why[$n] ?? null) === 'asleep') === $asleep));
}

/**
 * Per btrfs disk or pool what holds after a run's retention and emergency brake (engine 2.63, status.json "btrfs"):
 * {base, asleep: true} for one not looked at, else the retention (keep_days), the brake's floor, what is free, how many
 * of the engine's snapshots are left and the oldest, how many the brake released in this run, whether none was left
 * to release, the newest it ever released there and whether the retention holds. Only entries in exactly that shape,
 * at most 40; null when the run never got to its retention (or an older engine)
 *
 * @return list<array<string, mixed>>|null
 */
function backupBtrfsRun(mixed $b): ?array
{
    if (!is_array($b) || !array_is_list($b)) {
        return null;
    }
    $snap = fn ($v) => is_string($v) && preg_match('/^(\d{8}-\d{4})?$/D', $v);
    $out = [];
    foreach (array_slice($b, 0, 40) as $e) {
        if (!is_array($e) || !is_string($e['base'] ?? null) || !preg_match('/^[A-Za-z0-9_-]{1,40}$/D', $e['base'])) {
            continue;
        }
        if (($e['asleep'] ?? null) === true) {
            $out[] = ['base' => $e['base'], 'asleep' => true];
            continue;
        }
        $ints = ['keep_days', 'floor_gb', 'free_gb', 'kept', 'released'];
        if (($e['asleep'] ?? null) !== false || array_filter($ints, fn ($k) => !is_int($e[$k] ?? null) || $e[$k] < 0)
            || !$snap($e['oldest'] ?? null) || !$snap($e['brake_last'] ?? null) || !is_bool($e['none_left'] ?? null) || !is_bool($e['held'] ?? null)) {
            continue;
        }
        $out[] = ['base' => $e['base'], 'asleep' => false] + array_intersect_key($e, array_flip([...$ints, 'oldest', 'brake_last', 'none_left', 'held']));
    }
    return $out;
}

/**
 * What a run left out because it slept (engine 2.28, status.json "asleep" - [general] asleep_pools = skip): the pools
 * and disks, the shares with a part there (units: how many), the VMs not held, the containers kept running, the pools
 * woken all the same (the backup place's), per share the nights in a row it was left out, and those at or past
 * BACKUP_ASLEEP_NIGHTS (the engine warned once). Null when the run didn't leave anything out by choice (wake, older).
 * Only names in the shape the engine writes; everything else dropped.
 */
function backupAsleepRun(mixed $a): ?array
{
    if (!is_array($a) || ($a['mode'] ?? '') !== 'skip') {
        return null;
    }
    $names = fn ($l) => array_values(array_filter(is_array($l) ? $l : [], fn ($n) => is_string($n) && preg_match('/^[^\x00-\x1f\/]{1,120}$/D', $n)));
    $nights = [];
    foreach (is_array($a['nights'] ?? null) ? $a['nights'] : [] as $share => $n) {
        $share = (string) $share;            // a share called "2024" comes back from json_decode as an int key
        if (preg_match('/^[^\x00-\x1f\/]{1,120}$/D', $share) && is_int($n) && $n > 0) {
            $nights[$share] = $n;
        }
    }
    $shares = $names($a['shares'] ?? null);
    return [
        'pools'      => $names($a['pools'] ?? null),
        'shares'     => $shares,
        'units'      => count($shares),
        'vms'        => $names($a['vms'] ?? null),
        'containers' => $names($a['containers'] ?? null),
        'woken'      => $names($a['woken'] ?? null),
        'nights'     => $nights,
        'long'       => array_map('strval', array_keys(array_filter($nights, fn ($n) => $n >= BACKUP_ASLEEP_NIGHTS))),
    ];
}

/**
 * A run of a script version without status files, from its log. The log
 * lines are only meant for people (German before 2.13, English since); this
 * is a fallback, nothing else depends on it.
 */
function backupRunFromLog(string $path, string $run, int $started): array
{
    $r = ['run' => $run, 'started' => $started, 'finished' => 0, 'result' => 'failed', 'message' => 'interrupted',
          'errors' => 0, 'warnings' => 0, 'warning_items' => [], 'downtime' => 0, 'dump_bytes' => 0, 'packages' => null, 'kopia' => [], 'kopia_skipped' => [], 'kopia_asleep' => [], 'asleep' => null, 'btrfs' => null,
          'kopia_interrupted' => null, 'kopia_first' => null,
          'log' => basename($path), 'version' => '', 'source' => 'log'];
    $h = @fopen($path, 'r');
    if (!$h) {
        return $r;
    }
    $current = null;
    $lastError = null;
    $last = $started;
    while (($line = fgets($h)) !== false) {
        if (!preg_match('/^(\d{4}-\d\d-\d\d \d\d:\d\d:\d\d)  (.*)$/', rtrim($line), $m)) {
            continue;
        }
        $t = strtotime($m[1]) ?: $last;
        $last = $t;
        $text = $m[2];
        if (preg_match('/^=+ \S+ (\S+) - backup /', $text, $x)) {
            $r['version'] = $x[1];
        } elseif (preg_match('/^Kopia: (\S+)  \(/', $text, $x)) {
            $current = [$x[1], $t];
            $r['kopia_first'] ??= $t;
        } elseif ($current && preg_match('/^\s+ok \((\d+) s\)/', $text, $x)) {
            $r['kopia'][] = ['name' => $current[0], 'ok' => true, 'seconds' => (int) $x[1], 'finished' => $t];
            $current = null;
        } elseif ($current && (str_contains($text, "Kopia-Snapshot von '{$current[0]}' fehlgeschlagen") || str_contains($text, "Kopia snapshot of '{$current[0]}' failed"))) {
            $r['kopia'][] = ['name' => $current[0], 'ok' => false, 'seconds' => $t - $current[1], 'finished' => $t];
            $current = null;
        } elseif (preg_match('/(?:Unterbrechung|downtime) (\d+) s$/', $text, $x)) {
            $r['downtime'] = (int) $x[1];
        } elseif (preg_match('/^(?:FEHLER|ERROR): (.*)$/', $text, $x)) {
            $r['errors']++;
            $lastError = trim($x[1]);
        } elseif (preg_match('/^(?:WARNUNG|WARNING): /', $text)) {
            $r['warnings']++;
        } elseif (preg_match('/^Backup (erfolgreich|successful|mit .*beendet|finished with)/', $text, $x)) {
            $r['finished'] = $t;
            $r['message'] = '';
            $r['result'] = preg_match('/Fehler\(n\)|error\(s\)/', $text) ? 'errors' : (preg_match('/Warnung|warning/', $text) ? 'warnings' : 'ok');
        }
    }
    fclose($h);
    if ($r['result'] === 'failed') {
        $r['finished'] = $last;
        $r['message'] = $lastError ?? 'interrupted';     // die() logs its reason as the last error
    }
    return $r;
}

/**
 * Typical durations from the last good runs, for "ready at about …":
 * per Kopia source and for the part before Kopia starts. The newest runs
 * count: a first run uploads everything to Kopia and takes hours, the
 * incremental ones after it minutes — so the median of the last three, and
 * with fewer than three simply the newest.
 * Partners (2026-10-12, Benj: 99 % in the step Snapshots, the partner step not yet counted): `partner` = per
 * "<id>|<unit>" the seconds of its newest transfer (history's partner block, engine 2.27: done[].seconds; skipped
 * there = 0 only without a real transfer, a failed one says nothing), `prepare` = the part before the partner step (before Kopia less the
 * run's partner seconds; a run without Kopia: up to its end) — the page adds the units this run plans on its own.
 */
function backupEstimates(array $history): array
{
    $sources = [];
    $before = [];
    $prepare = [];
    $total = [];
    $partner = [];
    $skippedOnly = [];
    foreach ($history as $run) {
        // a unit's newest transfer counts, whatever became of the run after it — a real one before a newer skip (2026-10-17:
        // skipped yesterday, it sends two runs' worth today, never «0 s»); a unit only ever skipped: 0 (it likely is again)
        foreach ($run['partner'] ?? [] as $p) {
            foreach ($p['units'] ?? [] as $u) {
                $partner[$p['id'] . '|' . $u['unit']] ??= (int) $u['seconds'];
            }
            foreach ($p['skipped'] ?? [] as $u) {
                $skippedOnly[$p['id'] . '|' . $u['unit']] = 0;
            }
        }
        if ($run['result'] === 'failed' || $run['result'] === 'aborted') {
            continue;
        }
        foreach ($run['kopia'] as $k) {
            if ($k['ok'] && count($sources[$k['name']] ?? []) < 3) {
                $sources[$k['name']][] = $k['seconds'];
            }
        }
        $first = $run['kopia_first'];
        if ($first === null && $run['kopia']) {
            $k0 = $run['kopia'][0];
            $first = $k0['finished'] - $k0['seconds'];
        }
        if ($first && count($before) < 3) {
            $before[] = max(0, $first - $run['started']);
        }
        $sent = array_sum(array_map(fn ($p) => (int) ($p['seconds'] ?? 0), $run['partner'] ?? []));
        if (($first ?: $run['finished']) && count($prepare) < 3) {
            $prepare[] = max(0, ($first ?: $run['finished']) - $run['started'] - $sent);
        }
        if ($run['finished'] && count($total) < 3) {
            $total[] = $run['finished'] - $run['started'];
        }
    }
    // $v is newest first (the history is sorted that way)
    $median = function (array $v): ?int {
        if (count($v) < 3) {
            return $v ? (int) $v[0] : null;
        }
        sort($v);
        return (int) $v[1];
    };
    return [
        'sources' => array_map($median, $sources),
        'before'  => $median($before),
        'prepare' => $median($prepare),
        'total'   => $median($total),
        'partner' => $partner + $skippedOnly,
    ];
}

// ===================================================================== a first upload to Kopia

/**
 * The Kopia source going up now, when it goes to Kopia for the first time — nothing of it in the
 * repository yet, so all of it goes up once: hours, where other nights took minutes. Earlier runs
 * can't tell how long then; this does: the source's size (the ZFS snapshot Kopia reads,
 * backupSourceSize()), what the Kopia process has read so far (/proc/<pid>/io rchar) and its rate
 * between looks a few minutes apart (the page asks every few seconds while it is open; before a
 * second look: the average since the source started). Checked on a large server, 2026-10-06 (2.36 TB,
 * 9 h): at 13:21 it had read 2.39 TB of 2.41 TB (the files' own sizes; holes of sparse files are
 * read too, so it may run a little past logicalreferenced — then "any moment now"), ~38 MB/s, done
 * at 13:28 as reckoned; wchar (what it sent: 1.18 TB) was no measure — compression and content the
 * repository already had. So the rate is what Kopia reads; what it really sent so far (wchar) is told
 * beside it ('sent'), never used for the estimate. The looks live in RAM ($cache, RUN_DIR). Null while
 * no Kopia source is going up, or the one going up was there before.
 *
 * @return array{source: string, first: true, since: int, size: ?int, read: ?int, sent: ?int, rate: ?int, left: ?int, time: int}|null
 */
function backupUpload(?array $status, array $history, array $settings, ?string $cache = null): ?array
{
    $k = is_array($status['kopia'] ?? null) ? $status['kopia'] : [];
    $source = is_string($k['current'] ?? null) ? $k['current'] : '';
    $since = (int) ($k['current_since'] ?? 0);
    $run = (string) ($status['run'] ?? '');
    if (($status['phase'] ?? '') !== 'kopia' || $source === '' || $since <= 0 || $run === '') {
        return null;
    }
    $cache ??= RUN_DIR . '/backup-upload.json';
    $keep = function (array $c) use ($cache): void {
        try {
            @mkdir(dirname($cache), 0700, true);
            writeAtomic($cache, jsonEncode($c), 0600, 0, 0);
        } catch (Throwable $e) {
            // RAM only - without it the rate is the average since the source started
        }
    };
    $c = readJson($cache) ?? [];
    if (($c['run'] ?? null) !== $run) {
        $c = ['run' => $run, 'repo' => backupKopiaRepoSince($settings)];      // once per run (docker inspect)
        $keep($c);
    }
    if (!backupFirstUpload($source, $history, isset($c['repo']) ? (int) $c['repo'] : null)) {
        return null;
    }
    if (($c['source'] ?? null) !== $source) {
        $c = ['run' => $run, 'repo' => $c['repo'] ?? null, 'source' => $source, 'pid' => null, 'looks' => [],
              'size' => backupSourceSize($source, $settings, (string) ($status['snapshot'] ?? ''))];      // once per source
    }
    [$exact, $suffix] = backupKopiaSourcePath($source, backupDrift()['policies'] ?? null);
    $pid = (int) ($c['pid'] ?? 0);
    if ($pid <= 1 || !backupKopiaIsSnapshot($pid, $exact, $suffix)) {
        $pid = backupKopiaPid($exact, $suffix) ?? 0;
        if ($pid !== (int) ($c['pid'] ?? 0)) {
            $c['looks'] = [];                           // another process: its counter starts anew
        }
        $c['pid'] = $pid > 1 ? $pid : null;
    }
    [$read, $sent] = $pid > 1 ? backupProcIo($pid) : [null, null];
    [$c, $out] = backupUploadStep($c, $since, $read, time(), $sent);
    $keep($c);
    return $out;
}

/**
 * The very first backup has no earlier run to go by (2026-10-15: «No estimate yet» for hours): the page reckons a rough
 * one from the sizes of its Kopia sources and the rate measured in this run (the sources done: their real seconds; the
 * one going up: what it has read). This gives the sizes — of this run's snapshot (backupSourceSize()), during the Kopia
 * step only, at most ONE new source per call (the tick stays cheap), kept per run in RAM. {sizes: {source: bytes|null},
 * complete: every planned source looked at}; null outside the Kopia step. The caller asks only while no good run exists.
 * $size: the measure (tests pass their own).
 */
function backupRough(?array $status, array $settings, ?string $cache = null, ?callable $size = null): ?array
{
    $k = is_array($status['kopia'] ?? null) ? $status['kopia'] : [];
    $run = (string) ($status['run'] ?? '');
    $planned = array_values(array_filter((array) ($k['planned'] ?? []), fn ($n) => is_string($n) && $n !== ''));
    if (!in_array($status['phase'] ?? '', ['mounting', 'kopia'], true) || $run === '' || !$planned) {
        return null;
    }
    $cache ??= RUN_DIR . '/backup-rough.json';
    $size ??= fn (string $source): ?int => backupSourceSize($source, $settings, (string) ($status['snapshot'] ?? ''));
    $c = readJson($cache) ?? [];
    if (($c['run'] ?? null) !== $run || !is_array($c['sizes'] ?? null)) {
        $c = ['run' => $run, 'sizes' => []];
    }
    foreach ($planned as $n) {
        if (!array_key_exists($n, $c['sizes'])) {
            $c['sizes'][$n] = $size($n);
            try {
                @mkdir(dirname($cache), 0700, true);
                writeAtomic($cache, jsonEncode($c), 0600, 0, 0);
            } catch (Throwable $e) {
                // RAM only - without it the sizes are looked at again
            }
            break;
        }
    }
    $sizes = [];
    foreach ($planned as $n) {
        $v = $c['sizes'][$n] ?? null;
        $sizes[$n] = is_int($v) && $v >= 0 ? $v : null;
    }
    return ['sizes' => $sizes, 'complete' => count(array_intersect($planned, array_keys($c['sizes']))) === count($planned)];
}

/**
 * One look at a first upload: what the Kopia process has read now ($read), the looks before ([time,
 * read], oldest first) give the rate — from the oldest look of the last BACKUP_UPLOAD_KEEP that is at
 * least BACKUP_UPLOAD_LOOK old (or the newest older one), else the average since the source started
 * (after a minute). Left = what is not read yet of its size at that rate (0: any moment now). Keeps a
 * look every 20 seconds, one beyond BACKUP_UPLOAD_KEEP. $sent (what it wrote so far: wchar) only goes
 * along to the page.
 *
 * @return array{0: array, 1: array}  the cache to keep, what the page gets
 */
function backupUploadStep(array $c, int $since, ?int $read, int $now, ?int $sent = null): array
{
    $looks = array_values(array_filter((array) ($c['looks'] ?? []), fn ($l) => is_array($l) && count($l) === 2 && $l[0] < $now));
    $rate = null;
    if ($read !== null) {
        $within = $beyond = null;
        foreach ($looks as $l) {                                        // oldest first
            if ($now - $l[0] >= BACKUP_UPLOAD_LOOK && $l[1] <= $read) {
                if ($now - $l[0] <= BACKUP_UPLOAD_KEEP) {
                    $within ??= $l;                                     // the oldest within the window
                } else {
                    $beyond = $l;                                       // the newest one before it
                }
            }
        }
        $base = $within ?? $beyond;
        if ($base !== null) {
            $rate = ($read - $base[1]) / ($now - $base[0]);
        } elseif ($now - $since >= 60) {
            $rate = $read / ($now - $since);
        }
        if (!$looks || $now - end($looks)[0] >= 20) {
            $looks[] = [$now, $read];
        }
        $old = array_keys(array_filter($looks, fn ($l) => $now - $l[0] > BACKUP_UPLOAD_KEEP));
        if (count($old) > 1) {
            $looks = array_values(array_slice($looks, (int) end($old)));     // one look beyond the window is enough
        }
    }
    $c['looks'] = $looks;
    $size = isset($c['size']) ? (int) $c['size'] : null;
    $rate = $rate !== null && $rate > 0 ? (int) round($rate) : null;
    $left = $size !== null && $read !== null && $rate !== null ? (int) ceil(max(0, $size - $read) / $rate) : null;
    return [$c, ['source' => (string) ($c['source'] ?? ''), 'first' => true, 'since' => $since, 'size' => $size, 'read' => $read,
                 'sent' => $sent, 'rate' => $rate, 'left' => $left, 'time' => $now]];
}

/**
 * Has this Kopia source no snapshot in the repository yet? No earlier run copied it — counting only
 * runs since Kopia connected to the repository it uses now ($repoSince, backupKopiaRepoSince(); null
 * = unknown, every run counts): a new repository (another bucket) starts every source anew.
 */
function backupFirstUpload(string $source, array $history, ?int $repoSince): bool
{
    foreach ($history as $run) {
        if ($repoSince !== null && (int) ($run['started'] ?? 0) < $repoSince) {
            continue;
        }
        foreach ($run['kopia'] ?? [] as $k) {
            if (($k['name'] ?? null) === $source && !empty($k['ok'])) {
                return false;
            }
        }
    }
    return true;
}

/**
 * Since when the Kopia container uses its repository: the time of its repository.config
 * (KOPIA_CONFIG_PATH, else ~/.config/kopia/repository.config — written when Kopia connects to or
 * creates a repository, never by a snapshot), on the host through the container's mappings. Only
 * those two variables are read of its environment (the rest may hold keys). Null when it can't be
 * told (no container, the file not mapped, its disk asleep).
 */
function backupKopiaRepoSince(array $settings): ?int
{
    $name = (string) backupSetting($settings, 'kopia', 'container', '');
    if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,127}$/D', $name) || backupDockerSilent()) {
        return null;
    }
    $i = houseInspect($name);
    if (!$i) {
        return null;
    }
    $env = [];
    foreach ((array) ($i['Config']['Env'] ?? []) as $e) {
        if (is_string($e) && preg_match('/^(KOPIA_CONFIG_PATH|HOME)=(\/[^\x00-\x1f]*)$/D', $e, $m)) {
            $env[$m[1]] = $m[2];
        }
    }
    $config = $env['KOPIA_CONFIG_PATH'] ?? rtrim($env['HOME'] ?? '/root', '/') . '/.config/kopia/repository.config';
    $host = backupContainerHostPath((array) ($i['Mounts'] ?? []), $config);
    if ($host === null || backupPathAsleep($host, $settings, sleepingDisks())) {
        return null;
    }
    clearstatcache(true, $host);
    return @filemtime($host) ?: null;
}

/**
 * Where Kopia reads a source, in the container: the path the last check compared the policy at
 * (drift.json), and the end every such path has (<root>/<share>, /.apps/<app>, /.vms/<vm>, /_flash)
 * @return array{0: ?string, 1: string}
 */
function backupKopiaSourcePath(string $source, ?array $policies): array
{
    [$kind, $name] = preg_match('/^(app|vm):(.+)$/D', $source, $m) ? [$m[1], $m[2]] : ($source === 'flash' ? ['flash', ''] : ['share', $source]);
    $suffix = match ($kind) { 'app' => "/.apps/$name", 'vm' => "/.vms/$name", 'flash' => '/_flash', default => "/$name" };
    foreach ($policies ?? [] as $p) {
        if (($p['kind'] ?? '') === $kind && ($kind === 'flash' || ($p['name'] ?? '') === $name) && str_ends_with((string) ($p['path'] ?? ''), $suffix)) {
            return [(string) $p['path'], $suffix];
        }
    }
    return [null, $suffix];
}

/** Is $pid a "kopia … snapshot create <the source>" (the engine's docker exec, as the host sees it)? */
function backupKopiaIsSnapshot(int $pid, ?string $exact, string $suffix, string $proc = '/proc'): bool
{
    $argv = explode("\0", rtrim((string) @file_get_contents("$proc/$pid/cmdline", false, null, 0, 8192), "\0"));
    if (basename($argv[0]) !== 'kopia' || !in_array('snapshot', $argv, true) || !in_array('create', $argv, true)) {
        return false;
    }
    foreach (array_slice($argv, 1) as $a) {
        if ($exact !== null ? $a === $exact : str_ends_with($a, $suffix)) {
            return true;
        }
    }
    return false;
}

/** The Kopia process snapshotting the source now, or null */
function backupKopiaPid(?string $exact, string $suffix, string $proc = '/proc'): ?int
{
    foreach (@scandir($proc) ?: [] as $d) {
        if (ctype_digit($d) && (int) $d > 1 && backupKopiaIsSnapshot((int) $d, $exact, $suffix, $proc)) {
            return (int) $d;
        }
    }
    return null;
}

/** What a process has read so far (rchar of /proc/<pid>/io: files, plus a little from sockets and its cache) */
function backupProcRead(int $pid, string $proc = '/proc'): ?int
{
    return backupProcIo($pid, $proc)[0];
}

/**
 * What a process has read and written so far, in one look at /proc/<pid>/io: [rchar, wchar], each null
 * when not there. For a Kopia upload wchar is what it sent (to the repository, plus a little cache and
 * log) — about half of what it read on a large server (compression, content the repository already had).
 *
 * @return array{0: ?int, 1: ?int}
 */
function backupProcIo(int $pid, string $proc = '/proc'): array
{
    $io = (string) @file_get_contents("$proc/$pid/io");
    $get = fn (string $k): ?int => preg_match('/^' . $k . ':\s*(\d+)$/m', $io, $m) ? (int) $m[1] : null;
    return [$get('rchar'), $get('wchar')];
}

/**
 * How big a source is in the snapshot Kopia reads: logicalreferenced of every dataset of this run's
 * ZFS snapshot under its share (an app's folders: under each folder that is a dataset), on each place
 * settings.ini names for the share. A VM's own source goes by the apparent size of the files in its
 * folders instead (backupApparentSize(): one stat per file, never a read) — Kopia reads a sparse vdisk
 * whole, its holes as zeros, so a 1.6 TB vdisk holding 21 GB is 1.6 TB of reading, while its snapshot's
 * logicalreferenced says 21 GB (a Windows VM with a 1.6 TB sparse disk, 2026-10-07: 382 GB by the snapshot, 2 TB
 * read, 2.7 h — the estimate was off by that). Its package (XML, NVRAM, TPM: a few MB) isn't counted.
 * Null when it can't be told (a place that isn't ZFS or sleeps, a folder that is no dataset, the flash).
 * $mnt: where the places are mounted (/mnt/<place>/<share>; tests pass a folder of their own).
 */
function backupSourceSize(string $source, array $settings, string $snap, string $mnt = '/mnt'): ?int
{
    if (!preg_match('/^[A-Za-z0-9_.:-]{1,200}$/D', $snap) || $source === 'flash') {
        return null;
    }
    $parts = [];
    $vm = false;
    if (preg_match('/^(app|vm):(.+)$/D', $source, $m)) {
        $vm = $m[1] === 'vm';
        foreach ((array) ($settings["$m[1]|$m[2]"]['folder'] ?? []) as $f) {
            $parts[] = explode('/', (string) $f, 2) + [1 => ''];
        }
    } else {
        $parts[] = [$source, ''];
    }
    $asleep = sleepingDisks();
    $total = 0;
    foreach ($parts as [$share, $sub]) {
        $places = array_filter(array_map('trim', explode(',', (string) backupSetting($settings, "share|$share", 'locations', ''))));
        if (!$places) {
            return null;
        }
        foreach ($places as $place) {
            $ds = "$place/$share" . ($sub !== '' ? '/' . trim($sub, '/') : '');
            if (baseAsleep($place, $asleep) || !preg_match('#^[A-Za-z0-9][\w .:/-]{0,250}$#D', $ds) || str_contains($ds, '//')) {
                return null;
            }
            if ($vm) {
                $n = backupApparentSize("$mnt/$ds");
            } else {
                [$exit, $out] = run(['zfs', 'list', '-Hp', '-t', 'snapshot', '-r', '-o', 'name,logicalreferenced', $ds], 30);
                $n = $exit === 0 ? backupZfsSnapSum($out, $snap) : null;
            }
            if ($n === null) {
                return null;
            }
            $total += $n;
        }
    }
    return $parts ? $total : null;
}

/**
 * The apparent size of every regular file under a folder (st_size — a sparse file's full size, what
 * Kopia reads), one lstat per entry, links not followed, at most $max entries (more: null — a VM's
 * folder holds a few disk images, anything bigger isn't one). Null when the folder isn't there. A
 * missing folder, a dataset's hidden .zfs (never listed by readdir) and a sleeping place are the
 * caller's to think of.
 */
function backupApparentSize(string $dir, int $max = 5000): ?int
{
    if (!is_dir($dir) || is_link($dir)) {
        return null;
    }
    $total = 0;
    $seen = 0;
    $queue = [$dir];
    while ($queue) {
        $d = array_shift($queue);
        $h = @opendir($d);
        if ($h === false) {
            return null;
        }
        while (($e = readdir($h)) !== false) {
            if ($e === '.' || $e === '..') {
                continue;
            }
            if (++$seen > $max) {
                closedir($h);
                return null;
            }
            $p = "$d/$e";
            $st = @lstat($p);
            if ($st === false || ($st['mode'] & 0170000) === 0120000) {       // gone meanwhile, or a link
                continue;
            }
            if (($st['mode'] & 0170000) === 0040000) {
                $queue[] = $p;
            } elseif (($st['mode'] & 0170000) === 0100000) {
                $total += (int) $st['size'];
            }
        }
        closedir($h);
    }
    return $total;
}

/** The sum of a size column of "zfs list -Hp -o name,<size>" for the snapshots named @$snap, null when there is none */
function backupZfsSnapSum(string $out, string $snap): ?int
{
    $sum = null;
    foreach (explode("\n", $out) as $line) {
        $f = explode("\t", $line);
        if (count($f) === 2 && str_ends_with($f[0], "@$snap") && ctype_digit($f[1])) {
            $sum = ($sum ?? 0) + (int) $f[1];
        }
    }
    return $sum;
}

// ===================================================================== more state

/**
 * What is new and waits for the user's decision — only local and kept running so far (engine 2.21):
 *   folders  the engine's state/new-local.json (the last run that reached Kopia), without those decided since:
 *            in kopia_known or kopia_ignore of their share now, or the share no longer goes to Kopia; and (engine
 *            2.37) only in the app/VM shares - a data share's folder goes with its share (an engine 2.36's file
 *            may still name one until the next run)
 *   apps     containers not in [docker] known, grouped like the setup (a compose project or a single container);
 *            an app counts when none of its containers is known
 *   vms      VMs without a [vm "<name>"] section
 * Nothing before the first setup (no settings.ini) — then everything is still to be set up anyway.
 * `open` (2.1.1): of all that what the user left open on purpose («Decide later», backupWaitingOpen()) - it stands in the
 * lists too, the page asks loudly only for the rest.
 * $containers (name => compose project), $file and $appShares for the tests; otherwise docker ps, the engine's state
 * and backupAppShares().
 */
function backupWaiting(array $s, array $vms, ?array $containers = null, ?string $file = null, ?array $appShares = null, ?callable $there = null,
                       ?string $docker = null, ?array $declined = null, ?array $plan = null): array
{
    $out = ['folders' => [], 'apps' => [], 'vms' => []];
    // Docker stopped or silent (backupDockerLook()): new apps couldn't be looked for - the page says so, never «none new»
    if ($s && $docker !== null && $docker !== 'up' && ($s['docker']['known'] ?? [])) {
        $out['docker'] = $docker;
    }
    // a folder the last run noted that is gone by now waits for nothing (2026-10-10: the callout stayed until the next
    // run and «Decide…» found nothing to decide); looked at only where the share's disks are awake - never woken for it
    $there ??= function (string $share, string $folder) use ($s): bool {
        static $asleep = null;
        $asleep ??= sleepingDisks();
        return backupShareAsleep($share, $s, $asleep) || file_exists("/mnt/user/$share/$folder");
    };
    if (!$s) {
        return $out;
    }
    $kopiaOn = in_array(strtolower((string) backupSetting($s, 'kopia', 'enabled', 'no')), ['yes', 'ja', '1', 'true'], true);
    $j = readJson($file ?? BACKUP_DATA_DIR . '/state/new-local.json');
    $appShares ??= backupAppShares();
    foreach (is_array($j['folders'] ?? null) ? $j['folders'] : [] as $f) {
        $share = is_array($f) && is_string($f['share'] ?? null) ? $f['share'] : '';
        $folder = is_array($f) && is_string($f['folder'] ?? null) ? $f['folder'] : '';
        if ($share === '' || $folder === '' || preg_match('/[\x00-\x1f\/]/', $folder) || !$kopiaOn || !isset($appShares[$share])
            || backupSetting($s, "share|$share", 'mode') !== 'kopia' || !isset($s["share|$share"]['kopia_known'])
            || in_array('*', $s["share|$share"]['kopia_known'], true)) {
            continue;
        }
        $rule = '/' . $folder . '/';
        $escaped = '/' . preg_replace('/[*?\[\]\\\\]/', '?', $folder) . '/';
        if (in_array($rule, $s["share|$share"]['kopia_known'], true)
            || array_intersect([$rule, $escaped, rtrim($rule, '/'), rtrim($escaped, '/')], $s["share|$share"]['kopia_ignore'] ?? [])) {
            continue;
        }
        if (!$there($share, $folder)) {
            continue;
        }
        $out['folders'][] = ['share' => $share, 'folder' => $folder, 'bytes' => is_int($f['bytes'] ?? null) ? $f['bytes'] : null,
                             'first_seen' => is_int($f['first_seen'] ?? null) ? $f['first_seen'] : null];
    }
    $known = $s['docker']['known'] ?? [];
    if ($known) {
        if ($containers === null) {
            $containers = [];
            [$exit, $outp] = houseDocker(['ps', '-a', '--format', '{{.Names}}' . "\t" . '{{.Label "com.docker.compose.project"}}']);    // B15: the house's limit and memo
            foreach ($exit === 0 ? rows($outp) : [] as $r) {
                if (($r[0] ?? '') !== '') {
                    $containers[$r[0]] = (string) ($r[1] ?? '');
                }
            }
        }
        $kopia = (string) backupSetting($s, 'kopia', 'container', '');
        $apps = [];
        foreach ($containers as $name => $project) {
            if ($name === $kopia) {
                continue;
            }
            $app = $project !== '' ? $project : $name;
            $apps[$app] = ($apps[$app] ?? true) && !in_array($name, $known, true);
        }
        $out['apps'] = array_keys(array_filter($apps));
        natcasesort($out['apps']);
        $out['apps'] = array_values($out['apps']);
    }
    foreach ($vms as $v) {
        if (empty($v['configured'])) {
            $out['vms'][] = (string) $v['name'];
        }
    }
    $out['open'] = backupWaitingOpen($s, $out, $known ? $containers : [], $declined ?? backupDeclined(), $plan);
    return $out;
}

/**
 * Of what waits (backupWaiting()), what the user left open in the setup («Decide later», declined.json), by the same rules as the setup's
 * page (laterRead()): an app only while every new container of it is among those it was said of - one more, and it is asked about
 * again; also what 2.0.3 left out as the whole list of known containers. `apps` (a new container of a known app: its own name), `vms`,
 * `folders` (share/folder), `shares` (new ones are nowhere else on the overview), and `with`: the folders that belong to an app or VM
 * left open, by the last plan's binds and disks - they wait with it and are no question of their own. Nothing remembered here
 *
 * @param array<string, string>|null $containers name => compose project
 * @return array{folders: list<string>, with: list<string>, apps: list<string>, vms: list<string>, shares: list<string>}
 */
function backupWaitingOpen(array $s, array $waiting, ?array $containers, array $declined, ?array $plan = null): array
{
    $open = ['folders' => [], 'with' => [], 'apps' => [], 'vms' => [], 'shares' => []];
    $list = fn (string $key): array => is_array($declined[$key]['value'] ?? null) ? $declined[$key]['value'] : [];
    $known = $s['docker']['known'] ?? [];
    $kopia = backupSetting($s, 'kopia', 'container', '');
    $new = [];
    foreach ($containers ?? [] as $name => $project) {
        $name = (string) $name;
        if ($name !== $kopia && !in_array($name, $known, true)) {
            $new[$project !== '' ? $project : $name][] = $name;
        }
    }
    $cts = [];
    if (isset($waiting['docker'])) {                 // Docker not running: its containers can't be asked for, what was said of them holds
        foreach (array_keys($declined) as $key) {
            $cts = preg_match('/^app\|[^|]+\|decide_later$/D', (string) $key) ? [...$cts, ...$list((string) $key)] : $cts;
        }
    }
    foreach ($new as $app => $names) {
        if (!array_diff($names, $list("app|$app|decide_later")) || !array_diff($names, $list('docker|known'))) {
            $cts = [...$cts, ...$names];
            $open['apps'] = [...$open['apps'], ...(in_array((string) $app, $waiting['apps'], true) ? [(string) $app] : $names)];
        }
    }
    $open['vms'] = array_values(array_filter($waiting['vms'], fn (string $n): bool => isset($declined["vm|$n|decide_later"])));
    foreach (array_keys($declined) as $key) {
        if (preg_match('/^share\|([^|]+)\|decide_later$/D', (string) $key, $m) && !isset($s["share|$m[1]"]['mode'])) {
            $open['shares'][] = $m[1];
        }
    }
    foreach ($waiting['folders'] as $f) {
        if (in_array($f['folder'], $list("share|$f[share]|folders_later"), true)) {
            $open['folders'][] = "$f[share]/$f[folder]";
        }
    }
    $rest = array_filter($waiting['folders'], fn (array $f): bool => !in_array("$f[share]/$f[folder]", $open['folders'], true));
    if (!$rest || (!$cts && !$open['vms'])) {
        return $open;
    }
    $plan ??= backupPlanParts();
    $owners = [];                                    // share/folder => whether each app or VM that uses it was left open
    foreach (is_array($plan['containers'] ?? null) ? $plan['containers'] : [] as $c) {
        foreach (is_array($c['binds'] ?? null) ? $c['binds'] : [] as $b) {
            if (is_string($c['name'] ?? null) && is_string($b['share'] ?? null) && is_string($b['path'] ?? null) && $b['path'] !== '') {
                $owners[$b['share'] . '/' . explode('/', ltrim($b['path'], '/'))[0]][] = in_array($c['name'], $cts, true);
            }
        }
    }
    foreach (is_array($plan['vms'] ?? null) ? $plan['vms'] : [] as $v) {
        foreach (is_array($v['disks'] ?? null) ? $v['disks'] : [] as $d) {
            if (is_string($v['name'] ?? null) && is_string($d['source'] ?? null) && preg_match('~^/mnt/[^/]+/([^/]+)/([^/]+)/~', $d['source'], $m)) {
                $owners["$m[1]/$m[2]"][] = in_array($v['name'], $open['vms'], true);
            }
        }
    }
    foreach ($rest as $f) {
        $of = $owners["$f[share]/$f[folder]"] ?? [];
        if ($of && !in_array(false, $of, true)) {
            $open['with'][] = "$f[share]/$f[folder]";
        }
    }
    return $open;
}

function backupDrift(): array
{
    $data = BACKUP_DATA_DIR;
    $j = readJson("$data/state/drift.json");
    if ($j) {
        return ['time' => (int) ($j['time'] ?? 0), 'items' => array_values(array_filter($j['items'] ?? [], 'is_array')),
                'policies' => backupPolicies($j['policies'] ?? null)];
    }
    // before 2.5: drift.txt with level words (German before 2.13)
    $items = [];
    foreach (@file("$data/state/drift.txt", FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        if (preg_match('/^(FEHLER|WARNUNG|ERROR|WARNING|INFO)\s+(.*)$/', $line, $m)) {
            $items[] = ['level' => ['FEHLER' => 'error', 'WARNUNG' => 'warn', 'ERROR' => 'error', 'WARNING' => 'warn', 'INFO' => 'info'][$m[1]], 'text' => $m[2]];
        }
    }
    return ['time' => (int) @filemtime("$data/state/drift.txt"), 'items' => $items, 'policies' => null];
}

/** 2.0.1: does a drift say that Kopia knows its repository and can't reach it (engine 2.66)? */
function backupDriftUnreachable(array $items): bool
{
    return in_array('kopia_unreachable', array_column($items, 'code'), true);
}

/**
 * Per Kopia target whether its policy matches settings.ini (drift.json, engine
 * 2.14+): kind root|share|flash (app|vm since 2.19), the share, the name (the
 * share, app or VM; older engines: the share), ok, skipped (the run left it out)
 * and the differences as codes. null = not compared (older engine, Kopia off or
 * not reachable).
 */
function backupPolicies(mixed $list): ?array
{
    if (!is_array($list)) {
        return null;
    }
    $str = fn ($v) => is_scalar($v) ? (string) $v : '';
    $out = [];
    foreach ($list as $p) {
        if (!is_array($p) || !in_array($p['kind'] ?? '', ['root', 'share', 'flash', 'app', 'vm'], true)) {
            continue;
        }
        $out[] = [
            'kind'    => $p['kind'],
            'share'   => $str($p['share'] ?? ''),
            'name'    => $str($p['name'] ?? ($p['share'] ?? '')),
            'path'    => $str($p['path'] ?? ''),
            'ok'      => !empty($p['ok']),
            'skipped' => !empty($p['skipped']),
            'differences' => array_values(array_map(fn ($d) => [
                'what' => $str($d['what'] ?? ''), 'item' => $str($d['item'] ?? ''),
                'have' => $str($d['have'] ?? ''), 'want' => $str($d['want'] ?? ''),
            ], array_filter($p['differences'] ?? [], 'is_array'))),
        ];
    }
    return $out;
}

/**
 * Where the engine keeps dumps and archives: <dumps_share>/unraid-backup, in the
 * office's share <share>/backup. Until the next run moved them: the place before the
 * last setup (state/dumps-previous), or the old folder in appdata.
 */
function backupDumpsDir(): string
{
    $settings = backupReadSettings(BACKUP_DATA_DIR . '/settings.ini');
    $new = backupDumpsPath(backupPlaceShare($settings)['share']);
    $previous = trim((string) @file_get_contents(BACKUP_DATA_DIR . '/state/dumps-previous'));
    foreach ([$new, $previous, BACKUP_DATA_DIR . '/dumps'] as $dir) {
        if ($dir && is_dir($dir) && glob("$dir/[0-9]*-[0-9]*", GLOB_ONLYDIR)) {
            return $dir;
        }
    }
    return $new ?? BACKUP_DATA_DIR . '/dumps';
}

/**
 * <run>/ folders of engines before 2.18: database dumps (+ manifest, flash and libvirt archives).
 * The first 2.18 run clears them away once its packages are in place.
 */
function backupDumps(): array
{
    $dumps = [];
    $settings = backupReadSettings(BACKUP_DATA_DIR . '/settings.ini');
    if (backupPlaceAsleep($settings, backupPlaceShare($settings)['share'])) {       // the place found without settings, too
        return $GLOBALS['backup']['dumps'] ?? [];     // never wake a disk to look
    }
    $dir = backupDumpsDir();
    foreach (@scandir($dir, SCANDIR_SORT_DESCENDING) ?: [] as $run) {
        if (!preg_match('/^\d{8}-\d{4}$/', $run)) {
            continue;
        }
        $files = [];
        $bytes = 0;
        foreach (@scandir("$dir/$run/db") ?: [] as $f) {
            if ($f[0] === '.' || !is_file("$dir/$run/db/$f")) {
                continue;
            }
            $size = (int) @filesize("$dir/$run/db/$f");
            $bytes += $size;
            $files[] = ['name' => $f, 'bytes' => $size];
        }
        $flash = glob("$dir/$run/flash*.tar*") ?: [];
        $libvirt = is_file("$dir/$run/libvirt.tar.gz") ? "$dir/$run/libvirt.tar.gz" : null;
        $dumps[] = [
            'run'      => $run,
            'time'     => (int) (DateTime::createFromFormat('Ymd-Hi', $run)?->getTimestamp() ?: 0),
            'path'     => "$dir/$run",
            'files'    => $files,
            'bytes'    => $bytes,
            'manifest' => is_dir("$dir/$run/manifest"),
            'flash'    => $flash ? basename($flash[0]) : null,
            'libvirt'  => $libvirt,
            'libvirt_bytes' => $libvirt ? (int) @filesize($libvirt) : null,
            'libvirt_vms' => $libvirt ? backupLibvirtArchive($libvirt) : [],
        ];
    }
    return $dumps;
}

/** Does the backup place's share lie on a disk that sleeps right now? ($share: the place's share, else the settings') */
function backupPlaceAsleep(array $settings, ?string $share = null): bool
{
    $share ??= (string) backupSetting($settings, 'general', 'dumps_share', '');
    return $share !== '' && backupShareAsleep($share, $settings, sleepingDisks());
}

/**
 * Does a share lie on a disk that sleeps? Its bases as settings.ini noted them at the setup and as
 * Unraid's share config allows them (pools, the array disks it may use) - looked up on the flash
 * and in Unraid's bookkeeping only, never on the disks themselves.
 */
function backupShareAsleep(string $share, array $settings, array $asleep): bool
{
    if (!in_array(true, $asleep, true)) {
        return false;
    }
    $bases = array_filter(array_map('trim', explode(',', (string) backupSetting($settings, "share|$share", 'locations', ''))));
    $cfg = preg_match('/^[\w .-]+$/', $share) ? readCfg("/boot/config/shares/$share.cfg") : [];
    foreach (['shareCachePool', 'shareCachePool2'] as $k) {
        if (($cfg[$k] ?? '') !== '' && ($cfg['shareUseCache'] ?? 'no') !== 'no') {
            $bases[] = $cfg[$k];
        }
    }
    if ($cfg && ($cfg['shareUseCache'] ?? 'no') !== 'only') {
        $include = array_filter(array_map('trim', explode(',', (string) ($cfg['shareInclude'] ?? ''))));
        $bases = array_merge($bases, $include ?: array_filter(array_keys($asleep), fn ($d) => preg_match('/^disk\d+$/', (string) $d)));
    }
    foreach (array_unique($bases) as $base) {
        if (baseAsleep((string) $base, $asleep)) {
            return true;
        }
    }
    return false;
}

/** Does a path under /mnt (a share's or a disk's) lie on a disk that sleeps? */
function backupPathAsleep(string $path, array $settings, array $asleep): bool
{
    if (preg_match('#^/mnt/user0?/([^/]+)#', $path, $m)) {
        return backupShareAsleep($m[1], $settings, $asleep);
    }
    if (preg_match('#^/mnt/([^/]+)/#', $path, $m) && !in_array($m[1], ['addons', 'disks', 'remotes', 'rootshare'], true)) {
        return baseAsleep($m[1], $asleep);
    }
    return false;
}

/**
 * The packages in the backup place (engine 2.18+): per app and VM what is in it and from which run,
 * which are stale (written by an earlier run than the last one, e.g. an app that is gone or no
 * longer backed up — the engine never deletes them), the server's and the flash's package, and how
 * many run folders of older engines still lie there. Not read while the share's disk sleeps. The place by the shared rule
 * (backupPlaceShare(): the settings — gone, where the last runs wrote, else the office's share; never set up, the office's
 * share when packages lie there); `from` says which, the page says «found without settings» for any but `settings` (read only: nothing is set aside from there).
 */
function backupPackages(array $settings, ?string $data = null): array
{
    static $cache = [];
    ['share' => $share, 'from' => $from] = backupPlaceShare($settings, $data ?? BACKUP_DATA_DIR);
    $base = backupDumpsPath($share);
    $empty = ['base' => $base, 'asleep' => false, 'found' => false, 'run' => null, 'time' => null, 'result' => null,
              'apps' => [], 'vms' => [], 'flash' => null, 'server' => null, 'old_runs' => 0];
    if ($base === null) {
        return $empty + ['from' => $from];
    }
    if (backupPlaceAsleep($settings, $share)) {
        return ['asleep' => true, 'from' => $from] + ($GLOBALS['backup']['packages'] ?? $empty);
    }
    $stamp = $from === 'packages' ? backupPackagesStamp($base)
        : implode(':', array_map(fn ($p) => (int) @filemtime("$base/$p"), ['', 'apps', 'vms', 'flash', 'server', 'server/run.json']));
    if (($cache[$base][0] ?? null) !== $stamp) {
        $cache = [$base => [$stamp, backupPackagesRead($base)]];
    }
    return ['from' => $from] + $cache[$base][1];
}

/** Reads the packages of a backup place (see backupPackages) */
function backupPackagesRead(string $base): array
{
    $time = fn (string $run) => preg_match('/^\d{8}-\d{4}$/', $run) ? (int) (DateTime::createFromFormat('Ymd-Hi', $run)?->getTimestamp() ?: 0) : 0;
    $str = fn ($v) => is_scalar($v) ? (string) $v : '';
    $files = fn (array $m) => array_values(array_map(fn ($f) => [
        'path' => $str($f['path'] ?? ''), 'bytes' => (int) ($f['bytes'] ?? 0), 'run' => $str($f['run'] ?? ''),
        'time' => $time($str($f['run'] ?? '')), 'what' => $str($f['what'] ?? ''), 'container' => $str($f['container'] ?? ''),
    ], array_filter((array) ($m['files'] ?? []), 'is_array')));
    $server = readJson("$base/server/run.json");
    $last = $str($server['run'] ?? '');
    $out = ['base' => $base, 'asleep' => false, 'found' => is_dir("$base/apps") || is_dir("$base/vms") || $server !== null,
            'run' => $last ?: null, 'time' => $last ? $time($last) : null, 'result' => $server['result'] ?? null,
            'apps' => [], 'vms' => [], 'flash' => null, 'server' => null, 'old_runs' => 0,
            // 1.99.8 (F1): what the engine's first run here found and moved aside whole (found-<day>/) - Mr. Restori offers it
            'found_aside' => array_map(fn ($n) => "$base/$n", backupFoundSets($base)),
            // the server that wrote them (run.json's host): on a new server the setup names it beside its old sources
            'host' => is_string($server['host'] ?? null) && preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,62}$/D', $server['host']) ? $server['host'] : null];
    // stale: written by a run before the last one that wrote packages
    $stale = fn (string $run) => $last !== '' && $run !== '' && strcmp($run, $last) < 0;
    foreach (['apps', 'vms'] as $sub) {
        foreach (@scandir("$base/$sub") ?: [] as $folder) {
            if ($folder[0] === '.' || !is_dir("$base/$sub/$folder")) {
                continue;
            }
            $m = readJson("$base/$sub/$folder/manifest.json") ?? [];
            $run = $str($m['run'] ?? '');
            $list = $files($m);
            $p = [
                'name'   => $str($m['name'] ?? '') ?: $folder,
                'folder' => $folder,
                'path'   => "$base/$sub/$folder",
                'run'    => $run,
                'time'   => $time($run),
                'result' => $str($m['result'] ?? ''),
                // engine 2.99.12: why it isn't «ok», as codes (pk.why.<code>) - an older engine's package says none
                'why'    => array_values(array_filter(array_map($str, (array) ($m['why'] ?? [])), fn ($c) => (bool) preg_match('/^[a-z_]{1,40}$/D', $c))),
                'stale'  => $stale($run),
                // the engine's own: its manifest in exactly the engine's shape (interface 1, this kind, this folder) - only
                // such a package is ever moved aside by the office (backupPackageAside())
                'engine_written' => ($m['interface'] ?? null) === 1 && ($m['kind'] ?? null) === substr($sub, 0, -1) && ($m['folder'] ?? null) === $folder
                    && is_string($m['engine'] ?? null) && is_string($m['run'] ?? null),
                'bytes'  => array_sum(array_column($list, 'bytes')),
                'files'  => $list,
            ];
            if ($sub === 'apps') {
                $p += [
                    'type'       => $str($m['type'] ?? ''),
                    'containers' => array_values(array_map(fn ($c) => ['name' => $str($c['name'] ?? ''), 'image' => $str($c['image'] ?? ''),
                                        'image_id' => $str($c['image_id'] ?? ''),
                                        'digest' => $str(($c['digests'] ?? [])[0] ?? ''), 'template' => $str($c['template'] ?? '')],
                                        array_filter((array) ($m['containers'] ?? []), 'is_array'))),
                    'dumps'      => array_values(array_map(fn ($d) => array_map($str, array_intersect_key($d, array_flip(
                                        ['container', 'type', 'state', 'login', 'user_var', 'password_var', 'client']))),
                                        array_filter((array) ($m['dumps'] ?? []), 'is_array'))),
                    'nextcloud'  => array_values(array_map(fn ($n) => ['container' => $str($n['container'] ?? ''), 'occ' => $str($n['occ'] ?? ''),
                                        'user' => $str($n['user'] ?? '') ?: 'www-data', 'same_as' => $str($n['same_as'] ?? '')],
                                        array_filter((array) ($m['nextcloud'] ?? []), 'is_array'))),
                    'compose_dir' => $str($m['compose']['manager_dir'] ?? ''),
                    // the folders it binds (<share>/<folder>, or a whole <share>) as the engine named them - who it is (backupGonePackages())
                    'dirs'       => array_values(array_filter(array_map($str, (array) ($m['dirs'] ?? [])), fn ($d) => $d !== '' && !preg_match('/[\x00-\x1f]/', $d))),
                    // engine 2.99.9: those of them that carry this package too (their .uso-backup) - null: an older engine didn't say
                    'inside'     => is_array($m['inside'] ?? null) ? array_values(array_filter(array_map($str, $m['inside']), fn ($d) => $d !== '' && !preg_match('/[\x00-\x1f]/', $d))) : null,
                    // engine 2.19: consistent copies of the media servers' databases, the apps' own backups
                    'sqlite'     => array_values(array_map(fn ($q) => ['container' => $str($q['container'] ?? ''), 'file' => $str($q['file'] ?? ''),
                                        'source' => $str($q['source'] ?? ''), 'path' => $str($q['path'] ?? ''), 'state' => $str($q['state'] ?? ''),
                                        'check' => $str($q['check'] ?? ''), 'present' => !empty($q['present'])],
                                        array_filter((array) ($m['sqlite'] ?? []), 'is_array'))),
                    'own_backups' => array_values(array_map(fn ($o) => ['kind' => $str($o['kind'] ?? ''), 'container' => $str($o['container'] ?? ''),
                                        'path' => $str($o['path'] ?? ''), 'files' => (int) ($o['files'] ?? 0), 'newest' => (int) ($o['newest'] ?? 0),
                                        'asleep' => !empty($o['asleep'])],
                                        array_filter((array) ($m['own_backups'] ?? []), fn ($o) => is_array($o) && in_array($o['kind'] ?? '', ['emby', 'jellyfin', 'plex', 'immich'], true)))),
                ];
                $out['apps'][] = $p;
            } else {
                $nvram = array_values(array_filter(array_column($list, 'path'), fn ($x) => str_starts_with($x, 'nvram/')));
                $p += [
                    'xml'        => $str($m['xml'] ?? ''),
                    'uuid'       => $str($m['uuid'] ?? ''),
                    'autostart'  => !empty($m['autostart']),
                    'nvram'      => array_map('basename', $nvram),
                    'tpm'        => (bool) array_filter(array_column($list, 'path'), fn ($x) => str_starts_with($x, 'tpm/')),
                    'snapshotdb' => in_array('snapshotdb/snapshots.db', array_column($list, 'path'), true),
                    'held'       => $str($m['held'] ?? ''),
                    'disks'      => array_values(array_map(fn ($d) => ['source' => $str($d['source'] ?? ''), 'snapshot' => $str($d['snapshot'] ?? ''),
                                        'bytes' => isset($d['bytes']) ? (int) $d['bytes'] : null], array_filter((array) ($m['disks'] ?? []), 'is_array'))),
                ];
                $out['vms'][] = $p;
            }
        }
    }
    usort($out['apps'], fn ($a, $b) => strnatcasecmp($a['name'], $b['name']));
    usort($out['vms'], fn ($a, $b) => strnatcasecmp($a['name'], $b['name']));
    $flash = readJson("$base/flash/manifest.json");
    if ($flash && is_file("$base/flash/flash.tar.gz")) {
        $f = array_values(array_filter($files($flash), fn ($x) => $x['path'] === 'flash.tar.gz'))[0] ?? null;
        $out['flash'] = ['path' => "$base/flash/flash.tar.gz", 'bytes' => (int) @filesize("$base/flash/flash.tar.gz"),
                         'run' => $f['run'] ?? $str($flash['run'] ?? ''), 'time' => $f['time'] ?? $time($str($flash['run'] ?? ''))];
    }
    if ($server) {
        $list = $files($server);
        $lv = array_values(array_filter($list, fn ($x) => $x['path'] === 'libvirt.tar.gz'))[0] ?? null;
        $out['server'] = [
            'path'      => "$base/server",
            'libvirt'   => $lv ? "$base/server/libvirt.tar.gz" : null,
            'libvirt_bytes' => $lv['bytes'] ?? null,
            'libvirt_time'  => $lv['time'] ?? null,
            'templates' => count(array_filter($list, fn ($x) => str_starts_with($x['path'], 'docker-templates/'))),
            'compose'   => array_values(array_unique(array_map(fn ($x) => explode('/', $x['path'])[1] ?? '',
                               array_filter($list, fn ($x) => str_starts_with($x['path'], 'compose/'))))),
        ];
    }
    // run folders of older engines the next run clears away (the engine's rule: nothing else in them)
    $out['old_runs'] = count(array_filter(@scandir($base) ?: [], fn ($n) => preg_match('/^\d{8}-\d{4}$/', $n) && is_dir("$base/$n") && !is_link("$base/$n")
        && !array_filter(array_diff(@scandir("$base/$n") ?: [], ['.', '..']), fn ($e) => !preg_match('/^(db|manifest|libvirt\.tar\.gz|flash.*\.tar.*)$/', $e))));
    return $out;
}

/**
 * The VMs in a libvirt archive (libvirt.tar.gz from the dumps): name, UUID,
 * and which of their files are in it — for ready-made restore commands.
 * Read once per archive (a few hundred KB).
 */
function backupLibvirtArchive(string $file): array
{
    static $cache = [];
    $stamp = $file . ':' . (int) @filemtime($file);
    if (isset($cache[$stamp])) {
        return $cache[$stamp];
    }
    [$exit, $list] = run(['tar', '-tzf', $file], 30);
    if ($exit !== 0) {
        return $cache[$stamp] = [];
    }
    $names = array_flip(array_map(fn ($l) => rtrim($l, '/'), explode("\n", trim($list))));
    $vms = [];
    foreach (array_keys($names) as $entry) {
        if (!preg_match('#^libvirt/qemu/([^/]+)\.xml$#', $entry, $m)) {
            continue;
        }
        [$e, $xml] = run(['tar', '-xzOf', $file, $entry], 20);
        $uuid = $e === 0 && preg_match('#<uuid>([0-9a-f-]{36})</uuid>#', $xml, $u) ? $u[1] : null;
        $nvram = $uuid ? array_values(array_filter(array_keys($names), fn ($n) => preg_match('#^libvirt/qemu/nvram/' . preg_quote($uuid, '#') . '_VARS[^/]*\.fd$#', $n))) : [];
        $vms[] = [
            'name'      => $m[1],
            'uuid'      => $uuid,
            'nvram'     => array_map('basename', $nvram),
            'tpm'       => $uuid && isset($names["libvirt/qemu/swtpm/tpm-states/$uuid"]),
            'autostart' => isset($names["libvirt/qemu/autostart/{$m[1]}.xml"]),
        ];
    }
    usort($vms, fn ($a, $b) => strnatcasecmp($a['name'], $b['name']));
    $cache = [$stamp => $vms];
    return $vms;
}

/** The nightly run's schedule: a line in the plugin's cron file, to be set once the setup is done */
function backupSchedule(): array
{
    // order_hint: the same minute as Ms. Moverelli's run, from before the save check (agent/lib/nightorder.php; a quiet line)
    return backupSchedulePrev(['script' => is_file(BACKUP_DATA_DIR . '/settings.ini')] + officeJobSchedule('backup') + ['order_hint' => nightOrderHint()]);
}

/**
 * The schedule's last due time (`prev`): when its cron line last fired - only while the cron file is older than that
 * moment (a schedule saved since then never had the chance: no «didn't run» for it). The page says a scheduled backup
 * that didn't run from it (the truth review T25: «last backup ok» and «next backup in 4 hours» while nothing ran for
 * 9 days). Null without a schedule. $file and $now for the tests.
 */
function backupSchedulePrev(array $sc, string $file = OFFICE_CRON, ?int $now = null): array
{
    $now ??= time();
    $cron = !empty($sc['enabled']) && is_string($sc['custom'] ?? null) ? $sc['custom'] : null;
    $prev = $cron !== null ? cronPrevious($cron, $now) : null;
    $since = @filemtime($file);
    $sc['prev'] = $prev !== null && $since !== false && $since < $prev ? $prev : null;
    return $sc;
}

/**
 * A Nextcloud container's data folder on the host: 'datadirectory' from its
 * config.php (read through the container's own mounts), mapped back to the
 * host. Null when it can't be found out - $asleep says when that is because
 * config.php or the folder lies on a sleeping disk (then nothing was read).
 */
function backupNextcloudDataDir(string $container, ?bool &$asleep = null, array $settings = []): ?string
{
    $asleep = false;
    $disks = sleepingDisks();
    $c = backupDockerSilent() ? null : houseInspect($container);       // B15: a silent Docker is not asked
    if (!$c) {
        return null;
    }
    $mounts = [];
    foreach ((array) ($c['Mounts'] ?? []) as $m) {
        if (!empty($m['Source']) && !empty($m['Destination'])) {
            $mounts[rtrim($m['Destination'], '/')] = rtrim($m['Source'], '/');
        }
    }
    $toHost = function (string $path) use ($mounts): ?string {
        $best = null;
        foreach ($mounts as $dest => $src) {
            if (($path === $dest || str_starts_with($path, "$dest/")) && ($best === null || strlen($dest) > strlen($best))) {
                $best = $dest;
            }
        }
        return $best === null ? null : $mounts[$best] . substr($path, strlen($best));
    };
    $config = $toHost('/var/www/html/config/config.php');
    if ($config && backupPathAsleep($config, $settings, $disks)) {
        $asleep = true;
        return null;
    }
    $text = $config ? (string) @file_get_contents($config, false, null, 0, 65536) : '';
    $dir = preg_match("/'datadirectory'\s*=>\s*'([^']+)'/", $text, $m) ? rtrim($m[1], '/') : '/var/www/html/data';
    $host = $toHost($dir);
    if ($host !== null && backupPathAsleep($host, $settings, $disks)) {
        $asleep = true;
        return null;
    }
    return $host !== null && is_dir($host) ? $host : null;
}

/**
 * What a running backup has paused right now — the engine notes it in state/
 * so it can put things back after a crash: stopped containers (state/stopped,
 * gone once they run again) and Nextclouds in maintenance mode.
 */
function backupPaused(string $data): array
{
    $read = function (string $file): array {
        $list = @file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        return array_values(array_unique(array_filter(array_map('trim', $list), fn ($x) => $x !== '' && preg_match('/^[\w.@-]{1,128}$/', $x))));
    };
    $stopped = $read("$data/state/stopped");
    $maint = $read("$data/state/maintenance");
    $vms = [];
    foreach (@file("$data/state/vms", FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $l) {
        $vm = explode('|', $l, 2)[0];
        if (($l[strlen($vm)] ?? '') === '|' && preg_match('/^[\w .@()-]{1,128}$/D', $vm)) {
            $vms[$vm] = true;
        }
    }
    return [
        'vms'               => array_keys($vms),      // VMs the run froze, paused or shut down (name|how)
        'stopped'           => $stopped,
        'stopped_since'     => $stopped ? (@filemtime("$data/state/stopped") ?: null) : null,
        'maintenance'       => $maint,
        'maintenance_since' => $maint ? (@filemtime("$data/state/maintenance") ?: null) : null,
    ];
}

/** Sets the nightly run (cron) or switches it off (null / '') — the plugin's cron file */
function backupSetSchedule(?string $cron): array
{
    if ($cron !== null && !is_file(BACKUP_DATA_DIR . '/settings.ini')) {
        throw new Problem('backup_no_settings');
    }
    nightOrderSaveCheck('backup', $cron);           // never on Ms. Moverelli's minute (agent/lib/nightorder.php)
    $live = officeJobSetSchedule('backup', $cron);
    logLine('Mr. Backup: schedule ' . ($cron !== null ? "set to $cron" : 'switched off') . ($live ? '' : ' (not in the crontab yet)'));
    return ['ok' => true, 'live' => $live, 'state' => backupScan()];
}

/** Mounts the script left under its mount root (keep_mounts, or a run that died) */
function backupMounted(?string $root): array
{
    if (!$root) {
        return [];
    }
    $found = [];
    foreach (mountTable() as $m) {
        if (under($m['mount'], $root) && $m['mount'] !== rtrim($root, '/')) {
            $found[] = $m['mount'];
        }
    }
    return $found;
}

// ===================================================================== actions

function backupCheckReady(): string
{
    $dir = BACKUP_SCRIPT_DIR;
    $data = BACKUP_DATA_DIR;
    if (!is_file("$dir/backup.sh")) {
        throw new Problem('backup_missing', ['dir' => $dir]);
    }
    if ((backupAbout($dir)['interface'] ?? 0) < BACKUP_INTERFACE) {
        throw new Problem('backup_too_old', ['version' => backupAbout($dir)['version'] ?? '?']);
    }
    // the engine (2.49) would refuse at once (exit 4, an alert) and write no status: «Look again» or Apply would answer
    // ok and show the old plan as fresh (scenario B14 perms, 2026-10-19) - refused here with what to do
    $trust = backupTrustState($data);
    if ($trust !== null) {
        throw new Problem('engine_untrusted', ['path' => $trust['path'], 'cmd' => $trust['cmd']]);
    }
    $holder = backupLockHolder();
    if ($holder !== null) {
        throw new Problem(match (true) {
            backupSetupStatus()['running'] || $holder['holder'] === 'setup' => 'setup_running',
            $holder['holder'] === 'restore' => 'restore_running',
            $holder['mode'] === 'target_forget' => 'target_forget_running',
            default => 'backup_running',
        });
    }
    return $dir;
}

/** Hands a backup engine command to the host's atd (see hostLaunch()) */
function backupLaunch(array $args, array $env = []): void
{
    // always say where its data lies: the folder the office reads, as the user set it (the engine would find the
    // plugin's DATA_DIR itself — the same path, never the pool path the agent may use)
    rstDropIdle();          // a backup target Mr. Restori keeps open for the next click: let go - the run takes its targets alone
    hostLaunch('backup-job', array_merge(['/bin/bash'], $args), ['UB_DATA' => BACKUP_DATA_DIR_USER] + $env);
}

function backupStart(string $mode): array
{
    if (!isset(BACKUP_MODES[$mode])) {
        throw new Problem('unknown_target', ['target' => $mode]);
    }
    $dir = backupCheckReady();
    $data = BACKUP_DATA_DIR;
    if (!is_file("$data/settings.ini")) {
        throw new Problem('backup_no_settings');
    }
    // started here it never waits: refused while Ms. Moverelli's run goes (agent/lib/nightorder.php)
    if (in_array($mode, ['backup', 'nokopia'], true) && (nightOrderHost()['night_running'])()) {
        throw new Problem('backup_night_running');
    }
    // one a minute only for a real backup (its snapshots carry the minute, 1.60.1): taken - it starts at the next minute,
    // queued through atd (backupQueue()), cancellable; the engine refuses a second one in a minute all the same
    if (($wait = backupMinuteTaken($mode, $data)) !== null) {
        return backupQueue($mode, $dir, $wait);
    }
    // a live fetch of Jack Streamer copies: a backup waits for it (nightOrderLiveWait(): 60 min, then 90 min the copy ended) — never beside it
    if (in_array($mode, ['backup', 'nokopia'], true) && function_exists('jackLiveRunning')
        && (jackLiveRunning() || jackLiveHolds('backup'))) {
        if (!jackLiveHolds('backup')) {          // one waiting start is enough: a second click starts nothing more
            backupLaunch(['-c', 'o=$("$1" "$2" job backup-live 2>/dev/null); [ $? = 3 ] && exit 0; shift 2; '
                . '[[ "$o" =~ ^waited_live:[0-9]{1,6}$ ]] && export UB_ORDER="$o"; exec /bin/bash "$@"',
                'backup-live', PHP_BINARY, OFFICE_DIR . '/agent/agent.php', $dir . '/backup.sh', ...BACKUP_MODES[$mode]]);
            logLine("Backup: started backup.sh ($mode) via at — it waits for a live fetch of Jack Streamer first");
        }
        return ['ok' => true, 'started' => false, 'waits' => 'live', 'state' => backupScan()];
    }
    $before = (int) (readJson("$data/state/status.json")['started'] ?? 0);
    $skipBefore = readJson("$data/state/skipped.json");
    $t0 = time();
    backupLaunch(array_merge([$dir . '/backup.sh'], BACKUP_MODES[$mode]));
    logLine("Backup: started backup.sh ($mode) via at");

    // wait a moment until it took the lock and wrote its status - or found the lock taken after all
    // (something took it between our look and its start: engine 2.20 says so in skipped.json)
    $seen = false;
    $skipped = null;
    for ($i = 0; $i < 40 && !$seen && !$skipped; $i++) {
        usleep(250000);
        clearstatcache();
        $status = readJson("$data/state/status.json");
        $seen = (int) ($status['started'] ?? 0) > $before;
        $skip = readJson("$data/state/skipped.json");
        if ($skip && $skip !== $skipBefore && (int) ($skip['time'] ?? 0) >= $t0 - 1) {
            $skipped = backupSkipRow($skip);
        }
    }
    if ($skipped) {
        logLine("Backup: backup.sh ($mode) was skipped - $skipped[reason]");
    }
    return ['ok' => true, 'started' => $seen, 'skipped' => $skipped, 'state' => backupScan()];
}

const BACKUP_QUEUE_FILE = 'backup-queued.json';     // in RUN_DIR: a backup asked for within a taken minute, {at, mode}

/** The queued start, while it waits (null once it ran, was cancelled or is long past) */
function backupQueued(): ?array
{
    $q = readJson(RUN_DIR . '/' . BACKUP_QUEUE_FILE);
    if (!is_array($q) || !is_int($q['at'] ?? null) || !isset(BACKUP_MODES[$q['mode'] ?? '']) || $q['at'] < time() - 30 || file_exists(RUN_DIR . '/backup-queued.cancel')) {
        return null;
    }
    return ['at' => $q['at'], 'mode' => $q['mode']];
}

/**
 * A real backup within a taken minute: handed to atd for the next minute (a shell that sleeps, then looks for a cancel).
 * It lives in atd's queue, not in the agent: an agent restart meanwhile doesn't lose it (its note in RUN_DIR stays too);
 * a reboot within that minute does (atd's queue and RUN_DIR are RAM) - then nothing starts and nothing is said.
 */
function backupQueue(string $mode, string $dir, int $wait): array
{
    if (backupQueued() !== null) {
        throw new Problem('backup_queued', ['time' => date('H:i', backupQueued()['at'])]);
    }
    $at = time() + $wait + 1;
    $cancel = RUN_DIR . '/backup-queued.cancel';
    $file = RUN_DIR . '/' . BACKUP_QUEUE_FILE;
    @unlink($cancel);
    writeAtomic($file, jsonEncode(['at' => $at, 'mode' => $mode]), 0600, 0, 0);
    $cmd = implode(' ', array_map('shellQuote', array_merge(['/bin/bash', "$dir/backup.sh"], BACKUP_MODES[$mode])));
    // still hired? (1.99.7, the review: let go within that minute, the cancel his clearing writes may come only at the Team
    // Lead's next tick) — exit 3 of `job backup-hired`: not started; the office not answering: it starts as asked
    $hired = implode(' ', array_map('shellQuote', [PHP_BINARY, OFFICE_DIR . '/agent/agent.php', 'job', 'backup-hired']));
    $script = 'sleep ' . ($wait + 1) . '; if [ -e ' . shellQuote($cancel) . ' ]; then rm -f ' . shellQuote($cancel) . '; exit 0; fi; rm -f '
        . shellQuote($file) . "; $hired; [ \$? -eq 3 ] && exit 0; exec $cmd";
    hostLaunch('backup-queued', ['/bin/sh', '-c', $script], ['UB_DATA' => BACKUP_DATA_DIR_USER]);
    logLine("Backup: $mode asked for within a taken minute - queued for " . date('H:i', $at));
    return ['ok' => true, 'started' => false, 'queued' => ['at' => $at, 'mode' => $mode], 'state' => backupScan()];
}

/** `job backup-hired` (backupQueue()'s script, right before it starts the engine): 0 hired, 3 not (said in the log) */
function backupHiredJob(?string $staff = null): int
{
    if (deskHired('backup', $staff)) {
        return 0;
    }
    logLine("Backup: the start queued for the next minute not started — Mr. Backupsy isn't hired");
    return 3;
}

/** «Cancel»: the queued start won't run */
function backupQueueCancel(): array
{
    if (backupQueued() !== null) {
        @touch(RUN_DIR . '/backup-queued.cancel');
        @unlink(RUN_DIR . '/' . BACKUP_QUEUE_FILE);
        logLine('Backup: the queued start was cancelled');
    }
    return ['ok' => true, 'state' => backupScan()];
}

/**
 * One run a minute (QA 2026-10-08, finding 3): the engine's run id, its log and its snapshots' name carry the minute
 * (`uso-backup-YYYYMMDD-HHMM`) — a second run in the same minute failed with «ZFS snapshot … failed» and left two
 * history lines with one id. Taken: the last run (status.json, any mode) has the id the engine would take now, or the
 * log this mode would write is there (backup.sh refuses then too, engine 2.34). The seconds until the next minute, or null.
 */
function backupMinuteTaken(string $mode, string $data, ?int $now = null): ?int
{
    // 1.60.1: a tour or a dry run makes no snapshot - never held back (its log carries the second, engine 2.45)
    if (!in_array($mode, ['backup', 'nokopia'], true)) {
        return null;
    }
    $now ??= time();
    $id = date('Ymd-Hi', $now);
    $status = readJson("$data/state/status.json");
    if ((($status['run'] ?? null) === $id && in_array($status['mode'] ?? 'backup', ['backup', ''], true)) || is_file("$data/logs/run-$id.log")) {
        return 60 - (int) date('s', $now);
    }
    return null;
}

/** Where the agent notes an abort it sent (RAM): {pid, at} */
function backupAbortFile(): string
{
    return RUN_DIR . '/backup-abort.json';
}

/** When the running backup.sh was asked to stop, or null (none asked, or that run is over) */
function backupAbortAsked(bool $running, ?array $status): ?int
{
    $a = readJson(backupAbortFile());
    if (!$running || !is_array($a) || (int) ($a['pid'] ?? 0) <= 0 || (int) ($a['pid'] ?? 0) !== (int) ($status['pid'] ?? -1)) {
        return null;
    }
    return (int) ($a['at'] ?? 0) ?: null;
}

/** SIGTERM to the running backup.sh — its trap cleans up (Kopia, containers, mounts) */
function backupAbort(): array
{
    $dir = BACKUP_SCRIPT_DIR;
    $data = BACKUP_DATA_DIR;
    if (!flockHeld("$data/state/lock")) {
        throw new Problem('backup_not_running');
    }
    $pid = (int) (readJson("$data/state/status.json")['pid'] ?? 0);
    if (!backupIsScript($pid, $dir)) {
        $pid = 0;
        foreach (glob('/proc/[0-9]*', GLOB_ONLYDIR) ?: [] as $proc) {
            $p = (int) basename($proc);
            if (backupIsScript($p, $dir) && !backupIsScript((int) backupParent($p), $dir)) {
                $pid = $p;
                break;
            }
        }
    }
    if (!$pid) {
        throw new Problem('backup_no_process');
    }
    if (!posix_kill($pid, SIGTERM)) {
        throw new Problem('command_failed', ['detail' => "kill $pid"]);
    }
    logLine("Backup: sent SIGTERM to backup.sh (PID $pid)");
    // the abort said on the page until the run ends — the engine's trap runs only once its current command returns
    // (a «docker stop -t 60» takes its minute; 2026-10-10: «hängt es ohne Welle»); in RAM, for this PID only
    writeAtomic(backupAbortFile(), jsonEncode(['pid' => $pid, 'at' => time()]), 0600);
    usleep(500000);
    return ['ok' => true, 'pid' => $pid, 'state' => backupScan()];
}

function backupIsScript(int $pid, string $dir): bool
{
    if ($pid <= 1) {
        return false;
    }
    $args = explode("\0", (string) @file_get_contents("/proc/$pid/cmdline"));
    foreach (array_slice($args, 0, 3) as $arg) {
        if ($arg === "$dir/backup.sh" || ($arg !== '' && @realpath($arg) === @realpath("$dir/backup.sh"))) {
            return true;
        }
    }
    return false;
}

function backupParent(int $pid): int
{
    return preg_match('/^PPid:\s+(\d+)/m', (string) @file_get_contents("/proc/$pid/status"), $m) ? (int) $m[1] : 0;
}

/** Releases leftover snapshot mounts ("backup.sh --unmount") — never during a run */
function backupUnmount(): array
{
    $dir = backupCheckReady();
    $root = backupSetting(backupReadSettings(BACKUP_DATA_DIR . '/settings.ini'), 'general', 'mount_root');
    if (!backupMounted($root)) {
        return ['ok' => true, 'state' => backupScan()];
    }
    backupLaunch([$dir . '/backup.sh', '--unmount']);
    logLine('Backup: started backup.sh --unmount via at');
    for ($i = 0; $i < 60 && backupMounted($root); $i++) {
        usleep(500000);
    }
    $left = backupMounted($root);
    if ($left) {
        throw new Problem('backup_unmount_left', ['n' => count($left), 'path' => $left[0]]);
    }
    return ['ok' => true, 'state' => backupScan()];
}

function backupLog(string $name): array
{
    $logs = backupLogs();
    if (!isset($logs[$name])) {
        throw new Problem('unknown_target', ['target' => $name]);
    }
    $path = $logs[$name]['path'];
    $size = (int) @filesize($path);
    $h = @fopen($path, 'r');
    if (!$h) {
        throw new Problem('command_failed', ['detail' => "cannot read $name"]);
    }
    if ($size > BACKUP_LOG_BYTES) {
        fseek($h, $size - BACKUP_LOG_BYTES);
        fgets($h);              // start at a full line
    }
    $text = (string) stream_get_contents($h);
    fclose($h);
    return ['ok' => true, 'name' => $name, 'size' => $size, 'cut' => $size > BACKUP_LOG_BYTES, 'text' => $text];
}

// ===================================================================== checks (for the caretaker)

/** What Mr. Backup needs from the server, and what the user still has to do */
/**
 * As the engine's ub_data_trusted() (backup/lib/common.sh, 2.49) sees its folder: a real folder of root's that nobody
 * else can write, settings.ini a plain root-owned file likewise — else it refuses to run. ok null: no folder yet.
 *
 * @return array{ok: ?bool, path: string, cmd: string}
 */
function backupEngineTrust(string $data): array
{
    clearstatcache();
    $mine = fn (array|false $st, int $type): bool => $st !== false && ($st['mode'] & 0170000) === $type && $st['uid'] === 0 && !($st['mode'] & 0022);
    $dir = @lstat($data);
    if ($dir === false) {
        return ['ok' => null, 'path' => '', 'cmd' => ''];
    }
    $bad = !$mine($dir, 0040000) ? $data : null;
    if ($bad === null && ($ini = @lstat("$data/settings.ini")) !== false && !$mine($ini, 0100000)) {
        $bad = "$data/settings.ini";
    }
    $q = $bad !== null ? shellQuote($bad) : '';
    return ['ok' => $bad === null, 'path' => (string) $bad, 'cmd' => $bad !== null ? "chown root:root $q && chmod go-w $q" : ''];
}

/**
 * The engine's refusal of its folder as Mr. Backupsy's state carries it: null while the engine trusts it (or there is no
 * folder yet), else {code: engine_untrusted, path, cmd} - the same path and command as the Team Lead's must engine_trust.
 *
 * @return array{code: string, path: string, cmd: string}|null
 */
function backupTrustState(string $data): ?array
{
    $t = backupEngineTrust($data);
    return $t['ok'] === false ? ['code' => 'engine_untrusted', 'path' => $t['path'], 'cmd' => $t['cmd']] : null;
}

/**
 * The shares settings.ini keeps at «local» (mode snapshot) while the last plan found no snapshot possible there (method
 * live: XFS or btrfs-less disks, a share over XFS and ZFS, a locked dataset) or the user set method live - the run backs
 * them up with nothing (its drift share_snapshot_no_fs). Settings and plan only, nothing on the disks.
 *
 * @return list<string>
 */
function backupLocalWithoutSnapshot(array $settings, array $plan): array
{
    $method = [];
    foreach (is_array($plan['shares'] ?? null) ? $plan['shares'] : [] as $sh) {
        if (is_array($sh) && is_string($sh['name'] ?? null) && is_string($sh['method'] ?? null)) {
            $method[$sh['name']] = $sh['method'];
        }
    }
    $out = [];
    foreach ($settings as $section => $_) {
        if (!str_starts_with((string) $section, 'share|') || backupSetting($settings, (string) $section, 'mode') !== 'snapshot') {
            continue;
        }
        $name = substr((string) $section, 6);
        $m = $method[$name] ?? '';
        if ($m === 'live' || ($m === 'snap' && backupSetting($settings, (string) $section, 'method') === 'live')) {
            $out[] = $name;
        }
    }
    sort($out, SORT_NATURAL | SORT_FLAG_CASE);
    return $out;
}

/**
 * Apps whose data shares go less far than the app (a user, app «s3» to Kopia, its bucket share s3-tom only local): a
 * restore elsewhere brings the app back without its data. The apps as the setup page sees them (setupModel in desk.js:
 * a compose stack or a single container, Kopia's and the office's own left out), from the last plan's containers and
 * their binds (setup-plan.json, nothing asked of Docker) and settings.ini. A data share: a writable bind into a share
 * that is no app home (Unraid's app/VM shares, a share with folders of three or more containers), not appdata, system,
 * domains, isos, the office's share or the backup place, a share that exists ($exists); read-only binds and a media
 * server's libraries are not «its data». The app's level as the setup reads it (setupInitLevels): skipped = not backed
 * up, Kopia when it has a source of its own or all its folders' shares go there; its partners its own and those of its
 * folders' shares (a folder that is no dataset of its own travels with its share). Settings and plan only.
 *
 * @param list<string> $exists  the shares there are now (null: every share in the plan)
 * @return array{kopia: array<string, list<string>>, off: array<string, list<string>>, partner: array<string, array<string, list<string>>>}
 *         app => its shares; partner: partner id => app => shares
 */
function backupAppShareGaps(array $settings, array $plan, ?array $exists = null): array
{
    $out = ['kopia' => [], 'off' => [], 'partner' => []];
    $shares = [];
    foreach (is_array($plan['shares'] ?? null) ? $plan['shares'] : [] as $sh) {
        if (is_array($sh) && is_string($sh['name'] ?? null)) {
            $shares[$sh['name']] = $sh;
        }
    }
    $list = fn (string $section, string $key): array => array_values(array_filter($settings[$section][$key] ?? [], 'is_string'));
    $mode = fn (string $s): string => (string) backupSetting($settings, "share|$s", 'mode', 'off');
    $kopiaOn = backupSetting($settings, 'kopia', 'enabled') === 'yes';
    $skip = $list('docker', 'skip');
    $place = backupPlaceShare($settings)['share'];       // settings gone: where the last runs wrote is never offered either
    $never = array_map('strtolower', ['appdata', 'system', 'domains', 'isos', BACKUP_OFFICE_SHARE, $place]);
    // an app's home: Unraid names it for app configs or VMs, or three or more containers keep folders in it
    $home = [];
    foreach ($shares as $n => $sh) {
        $cts = array_unique(array_map(fn ($f) => is_array($f) ? (string) ($f['container'] ?? '') : '', is_array($sh['folders'] ?? null) ? $sh['folders'] : []));
        $home[$n] = !empty($sh['app_share']) || count($cts) >= 3;
    }
    $apps = [];
    foreach (is_array($plan['containers'] ?? null) ? $plan['containers'] : [] as $c) {
        if (!is_array($c) || !is_string($c['name'] ?? null) || !empty($c['kopia']) || ($c['why'] ?? '') === 'office') {
            continue;
        }
        $app = is_string($c['project'] ?? null) && $c['project'] !== '' ? $c['project'] : $c['name'];
        $apps[$app][] = $c;
    }
    ksort($apps, SORT_NATURAL | SORT_FLAG_CASE);
    foreach ($apps as $app => $members) {
        if (!array_diff(array_column($members, 'name'), $skip)) {
            continue;                                   // not backed up at all: nothing goes less far than it
        }
        $folders = [];
        $data = [];
        foreach ($members as $c) {
            $media = is_string($c['media'] ?? null) && $c['media'] !== '';
            foreach (is_array($c['binds'] ?? null) ? $c['binds'] : [] as $b) {
                $s = is_array($b) && is_string($b['share'] ?? null) ? $b['share'] : null;
                if ($s === null || !isset($shares[$s]) || strtolower($s) === 'system') {
                    continue;
                }
                if ($home[$s]) {
                    $dir = explode('/', (string) ($b['path'] ?? ''))[0];
                    if ($dir !== '') {
                        $folders["$s|$dir"] = [$s, $dir];
                    }
                } elseif (in_array(strtolower($s), $never, true)) {
                    continue;
                } elseif (($b['rw'] ?? false) === true && !$media && ($exists === null || in_array($s, $exists, true))) {
                    $data[$s] = true;
                }
            }
        }
        if (!$data) {
            continue;
        }
        $ignored = fn (string $s, string $dir): bool => in_array("/$dir/", $list("share|$s", 'kopia_ignore'), true);
        $onKopia = $folders && !array_filter($folders, fn ($f) => $mode($f[0]) !== 'kopia' || $ignored($f[0], $f[1]));
        $kopia = $kopiaOn && (backupSetting($settings, "app|$app", 'kopia') === 'yes' || $onKopia);
        $partners = $list("app|$app", 'partner');
        foreach ($folders as [$s, $dir]) {
            $own = array_filter(is_array($shares[$s]['children'] ?? null) ? $shares[$s]['children'] : [], fn ($k) => basename((string) $k) === $dir);
            if (!$own) {
                array_push($partners, ...$list("share|$s", 'partner'));
            }
        }
        $partners = array_values(array_unique($partners));
        $names = array_keys($data);
        sort($names, SORT_NATURAL | SORT_FLAG_CASE);
        foreach ($names as $s) {
            $has = $list("share|$s", 'partner');
            if ($mode($s) === 'off' && !$has) {
                $out['off'][$app][] = $s;               // the app backed up, its data not at all - said once, the strongest
                continue;
            }
            if ($kopia && $mode($s) !== 'kopia') {
                $out['kopia'][$app][] = $s;
            }
            foreach (array_diff($partners, $has) as $p) {
                $out['partner'][$p][$app][] = $s;
            }
        }
    }
    ksort($out['partner']);
    return $out;
}

/** «s3 (s3-tom), dropnook (drop, photos)»: app => shares as one line, the same in every language */
function backupAppShareList(array $apps): string
{
    return implode(', ', array_map(fn ($a, $s) => "$a (" . implode(', ', $s) . ')', array_keys($apps), $apps));
}

/**
 * The Team Lead's word on backupAppShareGaps(): one finding per kind (not offsite with Kopia, not to a partner - one per
 * partner, not backed up at all), each listing every app concerned; all in place: one finding in place. Recommended,
 * never a must: the user decides about the share (owner 2026-10-17). The link: the setup's step with the shares.
 */
function backupAppShareFindings(array $settings, array $plan, ?array $exists = null): array
{
    $gaps = backupAppShareGaps($settings, $plan, $exists);
    $out = [];
    foreach (['off', 'kopia'] as $kind) {
        if ($gaps[$kind]) {
            $out[] = finding("app_share_$kind", 'recommended', false, ['apps' => backupAppShareList($gaps[$kind]), 'n' => count($gaps[$kind])], '#/backup/setup/shares');
        }
    }
    foreach ($gaps['partner'] as $id => $apps) {
        $name = (string) backupSetting($settings, "partner|$id", 'name', (string) $id);
        $out[] = finding('app_share_partner', 'recommended', false, ['apps' => backupAppShareList($apps), 'n' => count($apps), 'partner' => $name], '#/backup/setup/shares');
    }
    return $out ?: [finding('app_share', 'recommended', true, [], '#/backup/setup/shares')];
}

function backupChecks(): array
{
    $data = BACKUP_DATA_DIR;
    $out = [];
    $settings = backupReadSettings("$data/settings.ini");
    $summary = backupSettingsSummary($settings);
    $kopiaOn = $summary['kopia_enabled'];
    // a run gone silent: a hint while it lasts (`job`: noting it holds for that run only)
    if (is_array($silent = $GLOBALS['backupSilent'] ?? null)) {
        $out[] = finding('job_stale', 'hint', false, ['minutes' => $silent['minutes'], 'job' => $silent['id']], '#/backup');
    }

    // its way is his «Set up…» (B42: the setup's script named on the Team Lead's page was a script name there)
    if (!is_file("$data/settings.ini") && backupPlaceShare([], $data)['from'] === 'packages') {
        $out[] = finding('setup_after', 'required', false, [], '#/restore');       // an earlier backup's packages lie here: back first
    } else {
        $out[] = finding('setup', 'required', is_file("$data/settings.ini"), [], '#/backup/setup');
    }
    // the engine (2.49) refuses a folder or settings.ini that isn't root's alone (ub_data_trusted) - said here, the command shown
    // no folder yet (nothing set up): nothing to trust or distrust, no «couldn't check» with an empty path (7.4 test 2026-10-16)
    $trust = backupEngineTrust($data);
    if ($trust['ok'] !== null) {
        $out[] = finding('engine_trust', 'required', $trust['ok'], ['path' => $trust['path'], 'cmd' => $trust['cmd']]);
    }
    $schedule = backupSchedule();
    if ($schedule['script']) {
        $out[] = finding('schedule', 'required', $schedule['enabled'], [], '#/backup/schedule');
    }

    // Kopia: a must for offsite copies, otherwise a recommendation
    $level = $kopiaOn ? 'required' : 'recommended';
    // B15: Docker silent - Kopia's container can't be looked at: «couldn't check», never «missing» or «stopped»
    $silent = backupDockerSilent();
    $known = $silent ? null : houseContainersKnown();
    $silent = $known === null;          // Docker stopped too (P3): its container can't be looked at — never «missing»
    $containers = $known ?? [];
    $name = $silent ? (($summary['kopia_container'] ?? '') ?: null) : $summary['kopia_container'];
    if (!$silent && (!$name || !isset($containers[$name]))) {
        $name = null;
        foreach ($containers as $c) {
            if (stripos($c['image'], 'kopia') !== false) {
                $name = $c['name'];
                break;
            }
        }
    }
    $out[] = finding('kopia', $level, $silent ? null : $name !== null, ['name' => $name ?? 'kopia'], 'apps');
    // Kopia runs in Docker, and Docker's image lies in Unraid's share system: missing, the Team Lead says what to do
    if (!$silent && $name === null && in_array('system', array_column(homeMissing()['missing'], 'share'), true)) {
        $out[] = finding('docker_system', $level, false, ['share' => 'system'], '#/caretaker/todo');
    }
    if ($name !== null) {
        $c = $containers[$name] ?? null;
        $out[] = finding('kopia_running', $level, $c === null ? null : $c['running'], ['name' => $name], 'docker');
        $inspect = $silent ? null : houseInspect($name);
        if ($inspect) {
            $env = [];
            foreach ($inspect['Config']['Env'] ?? [] as $e) {
                [$k, $v] = explode('=', $e, 2) + [1 => ''];
                $env[$k] = $v;
            }
            // linuxserver-style images run the server as PUID; without PUID the image decides (often root)
            $asRoot = !isset($env['PUID']) || $env['PUID'] === '0';
            $out[] = finding('kopia_root', $level, $asRoot, ['name' => $name, 'puid' => $env['PUID'] ?? '–'], 'docker');
            $root = rtrim($summary['mount_root'] ?: '/mnt/addons/' . BACKUP_OFFICE_SHARE . '/snapshots', '/');
            $mapping = null;
            foreach ($inspect['Mounts'] ?? [] as $m) {
                if (rtrim((string) ($m['Source'] ?? ''), '/') === $root) {
                    $mapping = $m;
                }
            }
            $ok = $mapping && empty($mapping['RW']) && in_array($mapping['Propagation'] ?? '', ['slave', 'rslave'], true);
            $out[] = finding('kopia_mapping', $level, $ok, ['name' => $name, 'path' => $root, 'container' => backupKopiaContainerPath($mapping, $data),
                'now' => $mapping ? (($mapping['RW'] ? 'rw' : 'ro') . ',' . ($mapping['Propagation'] ?: 'private')) : '–'], 'docker');
            $auto = backupKopiaAutostart($summary, $name, $inspect);
            if ($auto !== null) {
                $out[] = $auto;
            }
        }
        if ($kopiaOn) {
            // the engine finds out whether the repository answers; we read its last word
            // only "yes" and "no" are a word about the repository: a run ended before its check (engine 2.24 says "" then -
            // an array stop at its start; older engines said "no"), a --no-kopia run ("skip") says nothing
            $status = readJson("$data/state/status.json");
            $state = $status['kopia']['state'] ?? null;
            if (!in_array($state, ['yes', 'no'], true)) {
                // the last run said nothing about it (a check, a --no-kopia run): the newest run that did counts — a
                // night that uploaded 32 sources is not «couldn't check» because a check or a --no-kopia run came since
                $state = backupKopiaLastWord("$data/state/history.jsonl");
            }
            // 2.0.1: known, but its storage doesn't answer - never «connect the repository» (a new one over a good one)
            // (kopia-reach.json stands while the last run couldn't reach it, also when it went in the middle of its upload:
            // then the run's own check before had said «yes»)
            $away = backupOffsiteReach($settings) !== null || ($state === 'no' && backupDriftUnreachable(backupDrift()['items']));
            $out[] = $away ? finding('kopia_reach', 'required', false, ['name' => $name], '#/backup')
                : finding('kopia_repo', 'required', in_array($state, ['yes', 'no'], true) ? $state === 'yes' : null, ['name' => $name]);
            // engine 2.56: a repository suddenly empty holds the Kopia step until the user decides; Object Lock still extended
            $held = backupKopiaHeld();
            $out[] = finding('kopia_emptied', 'required', $held === null, $held === null ? [] : backupHeldParams($held), '#/backup');
            array_push($out, ...backupKopiaLockJudge(backupKopiaLockRead(), time(), $name));
            // engine 2.68: the offsite storage takes nothing (Kopia's server log, or a run's upload ended by its stall
            // watchdog) - said only once the engine looked; «unknown» (not the maintenance owner, no log) says nothing
            if ($f = backupWritesFinding(backupKopiaWrites($settings), $name)) {
                $out[] = $f;
            }
        }
    }

    if (is_file("$data/settings.ini")) {
        // engine 2.87: what isn't backed up because a part of it is missing or can't be read — nothing for the setup
        $parts = backupPartsHeld();
        $sources = array_values(array_unique(array_merge(...array_column($parts, 'sources'))));
        $out[] = finding('part_missing', 'required', !$parts, $parts ? ['parts' => implode(', ', array_slice(array_column($parts, 'name'), 0, 8)),
            'sources' => implode(', ', array_slice($sources, 0, 12)) . (count($sources) > 12 ? ', …' : '')] : [], '#/backup');
        // engine 2.86.3: a folder that should be in the backup and that no snapshot can hold — nothing for the setup either; not
        // one the user said is intended
        $unheld = array_values(array_filter(backupTruth()['unheld'], fn ($u) => !$u['accepted']));
        $out[] = finding('not_held', 'recommended', !$unheld, $unheld ? ['names' => backupUnheldNames($unheld)] : [], '#/backup');
        // (a repository that can't be reached is no setting to take over: kopia_reach above)
        $drift = array_filter(backupDrift()['items'], fn ($d) => in_array($d['level'] ?? '', ['warn', 'error'], true) && !backupDriftUnreachable([$d]));
        $out[] = finding('drift', 'recommended', !$drift, ['n' => count($drift)], '#/backup/setup');

        // 2026-10-17: a package whose app or VM is gone (the last look's, backupGoneList()) - a hint, «Into the storeroom» there
        $gone = $GLOBALS['backup']['packages_gone'] ?? null;
        if (is_array($gone)) {
            // a package whose app is now backed up under another name (moved_to) is no gone app - only said on the page
            $names = array_values(array_unique(array_map(fn ($g) => (string) ($g['name'] ?? ''), array_filter($gone, fn ($g) => is_array($g) && !isset($g['moved_to'])))));
            $out[] = finding('package_gone', 'hint', !$names, ['names' => implode(', ', array_slice($names, 0, 8)), 'n' => count($names)], '#/backup/prot');
        }

        // engine 2.55: a share at «local» where no snapshot is possible (the plan's method live) is backed up by nothing
        $plan = readJson("$data/state/setup-plan.json") ?? [];
        $noSnap = backupLocalWithoutSnapshot($settings, $plan);
        $out[] = finding('share_no_snapshots', 'recommended', !$noSnap, ['shares' => implode(', ', $noSnap), 'n' => count($noSnap)], '#/backup/setup');

        // an app's data share backed up less far than the app (the last plan's binds; the shares there now: Unraid's
        // config on the flash, so a share renamed since that plan isn't named)
        $cfgs = glob('/boot/config/shares/*.cfg') ?: [];
        array_push($out, ...backupAppShareFindings($settings, $plan,
            $cfgs ? array_map(fn ($f) => basename($f, '.cfg'), $cfgs) : null));

        // the packages in their own backup share, never in appdata — without one the engine refuses to run;
        // Unraid's share config (on the flash) says it exists, the share itself is only looked at while its disks are awake
        $ds = (string) ($summary['dumps_share'] ?? '');
        $dsName = $ds !== '' && !in_array(strtolower($ds), ['appdata', 'system', 'domains'], true);
        $dsCfg = $dsName && preg_match('/^[\w .-]+$/', $ds) && is_file("/boot/config/shares/$ds.cfg");
        $dsSleeps = $dsName && !$dsCfg && backupShareAsleep($ds, $settings, sleepingDisks());
        $dsBad = !$dsName || (!$dsCfg && !$dsSleeps && !is_dir("/mnt/user/$ds"));
        // its disks asleep: not looked at, so neither judged nor counted as something to do - said at the next look
        // while they are awake (2026-10-17: a must «couldn't check» stood under «Required» on the Team Lead's page)
        if (!$dsSleeps) {
            $out[] = finding('dumps_share', 'required', !$dsBad, ['share' => $ds], '#/backup/setup');
        }

        // nothing of ours directly in /mnt (Fix Common Problems rightly complains): the mounts go to
        // /mnt/addons; the setup moves them once Kopia's mapping follows, the next run tidies up
        $legacy = array_values(array_filter(['/mnt/backup-snapshots', '/mnt/btrfs-snap'], 'is_dir'));
        $mountRoot = (string) ($summary['mount_root'] ?? '');
        $inMnt = $legacy || preg_match('#^/mnt/[^/]+$#', $mountRoot) || preg_match('#^/mnt/[^/]+$#', (string) ($summary['view_root'] ?? ''));
        $out[] = finding('mnt_folders', 'recommended', !$inMnt, ['folders' => implode(', ', $legacy ?: [$mountRoot]),
            'path' => '/mnt/addons/' . BACKUP_OFFICE_SHARE . '/snapshots', 'name' => $summary['kopia_container'] ?: 'kopia'], '#/backup/setup');
        if (!$dsBad && $kopiaOn) {
            $mode = backupSetting($settings, "share|$ds", 'mode', 'off');
            $out[] = finding('dumps_offsite', 'recommended', $mode === 'kopia', ['share' => $ds, 'mode' => $mode], '#/backup/setup');
        }

        // Nextcloud refuses to work (and so its maintenance mode) when others can read its data folder —
        // and Unraid resets a share's root to 0777 nobody:users on saving share settings unless its group is
        // "users" (lasting fix: 33:100, 0750)
        array_push($out, ...backupNextcloudFindings($summary['nextcloud'], function (string $ct) use ($settings): array {
            $dir = backupNextcloudDataDir($ct, $sleeps, $settings);
            if ($sleeps || $dir === null) {
                return [null, null];
            }
            $mode = @fileperms($dir);
            return [$dir, $mode === false ? null : $mode];
        }));
    }

    return $out;
}

/**
 * Nextcloud's data folder readable by others (it refuses to work then): one finding per data folder (app and cron of
 * one Nextcloud share it). $look(container) → [the folder on the host, its permission bits] - [null, null] when it
 * wasn't looked at (its disk sleeps, no folder found), a folder with null bits when they couldn't be read: neither
 * judged nor counted as something to do (a must «couldn't check» with «?» in its text stood under «Required» on the
 * Team Lead's page, once per container - 2026-10-17); the next look while it's awake says it.
 *
 * @param list<array{container: string}> $ncs
 */
function backupNextcloudFindings(array $ncs, callable $look): array
{
    $out = [];
    $seen = [];
    foreach ($ncs as $nc) {
        [$dir, $mode] = $look((string) $nc['container']);
        if ($dir === null || $mode === null || isset($seen[$dir])) {
            continue;
        }
        $seen[$dir] = true;
        $out[] = finding('nextcloud_datadir', 'required', ($mode & 0007) === 0,
            ['name' => $nc['container'], 'path' => $dir, 'mode' => sprintf('%o', $mode & 0777)], 'userscripts');
    }
    return $out;
}

/**
 * Whether the Kopia container comes back by itself after a reboot or an array stop: Unraid stops every container
 * at the array stop and, when Docker comes up again, starts only what is on its autostart list — a Kopia left off
 * makes the next run skip the whole offsite part, and `kopia_running` only notices it afterwards (a large server,
 * 2026-10-07). A template container: a line in Unraid's autostart file, or Docker's own restart policy "always"
 * (Docker starts those itself when it comes up; "unless-stopped" doesn't — Unraid stopped it); a Compose stack's
 * container: Compose Manager's autostart of that stack. A must like `kopia_running`: without it the offsite backup
 * ends silently at the next reboot. The office only warns — it never starts Kopia itself (decided so).
 *
 * @param array $summary  backupSettingsSummary(): only while Kopia is on, and only for the container the settings name
 * @param array $inspect  docker inspect of that container
 * @return ?array  the finding, or null: Kopia off, another container, or a stack Compose Manager doesn't know
 *                 (nothing the office knows starts it — then nothing is said)
 */
function backupKopiaAutostart(array $summary, string $name, array $inspect, string $autostartFile = HOUSE_AUTOSTART, ?string $composeRoot = null): ?array
{
    if (empty($summary['kopia_enabled']) || $name !== ($summary['kopia_container'] ?? null)) {
        return null;
    }
    if (($inspect['HostConfig']['RestartPolicy']['Name'] ?? '') === 'always') {
        $auto = true;
    } else {
        $project = $inspect['Config']['Labels']['com.docker.compose.project'] ?? null;
        $auto = is_string($project) && $project !== ''
            ? houseComposeAutostart($project, $composeRoot)
            : isset(houseAutostart($autostartFile)[$name]);
    }
    return $auto === null ? null : finding('kopia_autostart', 'required', $auto, ['name' => $name], 'docker');
}

// ===================================================================== the offsite repository guarded (engine 2.56)

const BACKUP_GUARD_ENGINE = '2.56';
const BACKUP_LOCK_EVERY   = 6 * 3600;      // Object Lock on: Kopia's maintenance asked anew at most every 6 hours …
const BACKUP_LOCK_PLAIN   = 3 * 86400;     // … a repository without: every 3 days (a run writes it after its Kopia phase too)
const BACKUP_LOCK_RETRY   = 3600;          // Kopia couldn't be asked: again after an hour
const BACKUP_LOCK_LOOK    = 600;           // the tick looks at the file's age at most every 10 minutes
const BACKUP_LOCK_LATE    = 12 * 3600;     // a full maintenance later than its interval by more than this: late
const BACKUP_LOCK_MARGIN  = 2 * 86400;     // the locks run out within the larger of 2 days and a quarter of the period (at most half): a must
const BACKUP_REPO_ID      = '/^[0-9a-f]{16,128}$/D';

/** The hold of the Kopia step (state/kopia-held.json) in exactly the engine's shape — else null */
function backupKopiaHeld(?string $file = null): ?array
{
    $j = readJson($file ?? BACKUP_DATA_DIR . '/state/kopia-held.json');
    if (!is_array($j) || ($j['v'] ?? null) !== 1 || !is_string($j['repo'] ?? null) || !preg_match(BACKUP_REPO_ID, $j['repo'])
        || !is_string($j['identity'] ?? null) || !preg_match('/^[^\x00-\x1f]{1,200}$/uD', $j['identity'])) {
        return null;
    }
    foreach (['before', 'now', 'when', 'time'] as $k) {
        if (!is_int($j[$k] ?? null) || $j[$k] < 0) {
            return null;
        }
    }
    return ['repo' => $j['repo'], 'identity' => $j['identity'], 'before' => $j['before'], 'now' => $j['now'], 'when' => $j['when'],
            'time' => $j['time'], 'gone' => ($j['gone'] ?? false) === true];
}

/**
 * Engine 2.66 (B16): «offsite unreachable since …» — state/kopia-reach.json: the first real run whose Kopia check couldn't
 * reach the repository (kept from run to run, removed by the first run that reaches it) and the last one, in exactly the
 * engine's shape — else null. Only while Kopia is switched on in settings.ini.
 */
function backupOffsiteReach(array $settings, ?string $file = null): ?array
{
    if (!in_array(strtolower((string) backupSetting($settings, 'kopia', 'enabled', 'no')), ['yes', 'ja', '1', 'true'], true)) {
        return null;
    }
    $j = readJson($file ?? BACKUP_DATA_DIR . '/state/kopia-reach.json');
    if (!is_array($j) || ($j['v'] ?? null) !== 1) {
        return null;
    }
    foreach (['since', 'last'] as $k) {
        if (!is_int($j[$k] ?? null) || $j[$k] <= 0) {
            return null;
        }
    }
    foreach (['run', 'last_run'] as $k) {
        if (!is_string($j[$k] ?? null) || !preg_match('/^\d{8}-\d{4}$/D', $j[$k])) {
            return null;
        }
    }
    return ['unreachable_since' => $j['since'], 'run' => $j['run'], 'last' => $j['last'], 'last_run' => $j['last_run']];
}

/**
 * Engine 2.68: does the offsite storage still take what Kopia writes? state/kopia-watch.json (backup.sh --kopia-watch from
 * Kopia's server log, or a run's stall watchdog) in exactly the engine's shape — else null. Only while Kopia is switched
 * on in settings.ini. `state` ok | stuck | unknown; `since` (stuck) the first moment it took nothing; `by` server | run.
 */
function backupKopiaWrites(array $settings, ?string $file = null): ?array
{
    if (!in_array(strtolower((string) backupSetting($settings, 'kopia', 'enabled', 'no')), ['yes', 'ja', '1', 'true'], true)) {
        return null;
    }
    $j = readJson($file ?? BACKUP_DATA_DIR . '/state/kopia-watch.json');
    if (!is_array($j) || ($j['v'] ?? null) !== 1 || !in_array($j['state'] ?? null, ['ok', 'stuck', 'unknown'], true) || !is_int($j['time'] ?? null)) {
        return null;
    }
    $stuck = $j['state'] === 'stuck';
    if ($stuck && (!is_int($j['since'] ?? null) || $j['since'] <= 0)) {
        return null;
    }
    $storage = is_string($j['storage'] ?? null) && preg_match('/^[^\x00-\x1f<>]{0,120}$/uD', $j['storage']) ? $j['storage'] : '';
    return ['state' => $j['state'], 'since' => $stuck ? $j['since'] : null, 'by' => $stuck && ($j['by'] ?? '') === 'run' ? 'run' : ($stuck ? 'server' : null),
            'storage' => $storage, 'time' => $j['time'],
            // engine 2.99.9: the uploads go through, but Kopia's server itself has been silent for over a day - since when
            'silent' => $j['state'] === 'ok' && is_int($j['silent']['since'] ?? null) && $j['silent']['since'] > 0 ? $j['silent']['since'] : null,
            'why' => is_string($j['why'] ?? null) && preg_match('/^[a-z_]{0,20}$/D', $j['why']) ? $j['why'] : ''];
}

/** The finding's words of an offsite that takes nothing: since when (as the page says it), where, which container */
function backupWritesParams(array $w, ?string $name): array
{
    return ['since' => date('Y-m-d H:i', (int) $w['since']), 'since_t' => (int) $w['since'],
            'storage' => $w['storage'] !== '' ? $w['storage'] : '–', 'name' => $name ?? 'kopia'];
}

/**
 * The finding kopia_writes from the watch's record (backupKopiaWrites()): a must only while the storage takes nothing —
 * it clears by itself once the engine sees a write go through (the record says ok); «unknown» (not the maintenance owner,
 * no log, the container stopped before anything was seen) and no record say nothing at all. Pure.
 */
function backupWritesFinding(?array $w, ?string $name): ?array
{
    if ($w === null || !in_array($w['state'] ?? null, ['ok', 'stuck'], true)) {
        return null;
    }
    $stuck = $w['state'] === 'stuck';
    return finding('kopia_writes', 'required', !$stuck, $stuck ? backupWritesParams($w, $name) : ['name' => $name ?? 'kopia'], '#/backup');
}

const BACKUP_WATCH_ENGINE = '2.68';
const BACKUP_WATCH_EVERY  = 600;         // the Kopia server's log looked at (backup.sh --kopia-watch through atd) every 10 minutes

/**
 * His tick (engine 2.68): every 10 minutes the engine reads the Kopia server's own log (backup.sh --kopia-watch through
 * atd: one docker exec, the repository never opened) — only while Kopia is on, never with the engine's folder on a sleeping
 * disk; a run going on doesn't matter (nothing is locked or written in the repository). Not while he isn't hired: a let-go
 * Mr. Backupsy looks at nothing on his own (the look can tell Unraid «the offsite storage takes nothing»). $hired: the tests'.
 */
function backupWatchTick(?int $now = null, ?bool $hired = null): ?string
{
    static $launched = 0;
    $now ??= time();
    if ($now - $launched < BACKUP_WATCH_EVERY && $now >= $launched) {
        return null;
    }
    $launched = $now;
    if (!($hired ?? deskHired('backup'))) {
        return 'not_hired';
    }
    $dir = BACKUP_SCRIPT_DIR;
    $data = BACKUP_DATA_DIR;
    if (!is_file("$dir/backup.sh") || !is_file("$data/settings.ini") || backupHomeAsleep($data) || backupDockerSilent()
        || !backupSettingsSummary(backupReadSettings("$data/settings.ini"))['kopia_enabled']
        || version_compare((string) (backupAbout($dir)['version'] ?? '0'), BACKUP_WATCH_ENGINE, '<')) {
        return null;
    }
    backupLaunch(["$dir/backup.sh", '--kopia-watch']);
    return 'launched';
}

/**
 * «Restart Kopia…» (engine 2.68, on his page while the offsite storage takes nothing, after a confirmation): `docker
 * restart` of exactly the container settings.ini names — never by himself, never while the engine's lock is held (a run,
 * the setup, a restore or drill: backupCheckReady()). Afterwards the watch looks again; «stuck» ends only when a write
 * goes through (the restart alone proves nothing).
 */
function backupKopiaRestart(): array
{
    $dir = backupCheckReady();
    if (version_compare((string) (backupAbout($dir)['version'] ?? '0'), BACKUP_WATCH_ENGINE, '<')) {
        throw new Problem('backup_too_old', ['version' => backupAbout($dir)['version'] ?? '?']);
    }
    $settings = backupReadSettings(BACKUP_DATA_DIR . '/settings.ini');
    $name = backupSettingsSummary($settings)['kopia_container'] ?? null;
    if (!backupSettingsSummary($settings)['kopia_enabled'] || !is_string($name) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,127}$/D', $name)
        || !isset(houseContainers(true)[$name])) {
        throw new Problem('kopia_restart_gone');
    }
    [$exit, , $err] = houseDocker(['restart', '-t', '30', $name], 120);
    if ($exit !== 0) {
        logLine("Backup: Kopia's container $name could not be restarted (exit $exit): " . trim((string) $err));
        throw new Problem('kopia_restart_failed', ['name' => $name]);
    }
    logLine("Backup: Kopia's container $name restarted on the user's click (the offsite storage took nothing since "
        . (($w = backupKopiaWrites($settings)) && $w['since'] ? date('Y-m-d H:i', $w['since']) : '–') . ')');
    try {
        backupLaunch(["$dir/backup.sh", '--kopia-watch']);
    } catch (Throwable $e) {
        logLine('Backup: the look at Kopia after its restart could not start: ' . $e->getMessage());
    }
    return ['ok' => true, 'name' => $name, 'state' => backupScan()];
}

/** The finding's words of a hold: counts and the dates as the page says them */
function backupHeldParams(array $h): array
{
    return ['before' => (string) $h['before'], 'now' => (string) $h['now'], 'when' => date('Y-m-d H:i', $h['when']),
            'since' => date('Y-m-d H:i', $h['time']), 'when_t' => $h['when'], 'since_t' => $h['time']];
}

/**
 * «Yes, this repository is new» (one click on his page): the engine ends the hold of exactly the repository the page
 * showed and takes the count as it is (kopia-count.json by accepted) — behind its lock, so never during a run, setup or
 * restore. Another hold meanwhile (another repository) is refused: the page shows the new one first.
 */
function backupKopiaAccept(string $repo): array
{
    $dir = backupCheckReady();
    if (version_compare((string) (backupAbout($dir)['version'] ?? '0'), BACKUP_GUARD_ENGINE, '<')) {
        throw new Problem('backup_too_old', ['version' => backupAbout($dir)['version'] ?? '?']);
    }
    $held = backupKopiaHeld();
    if ($held === null || $held['repo'] !== $repo) {
        throw new Problem('kopia_held_stale');
    }
    [, $out] = run(['env', 'UB_DATA=' . BACKUP_DATA_DIR_USER, 'bash', "$dir/backup.sh", "--kopia-accept=$repo"], 30);
    $j = json_decode(trim((string) $out), true);
    if (!is_array($j) || ($j['ok'] ?? null) !== true) {
        $why = is_array($j) && is_string($j['why'] ?? null) && preg_match('/^[a-z_]{1,20}$/D', $j['why']) ? $j['why'] : 'no_answer';
        if ($why === 'busy') {
            throw new Problem('backup_running');
        }
        throw new Problem('command_failed', ['detail' => "backup.sh --kopia-accept: $why"]);
    }
    logLine("Backup: the user said the Kopia repository is new - the hold of the Kopia step ended ($held[before] snapshots on "
        . date('Y-m-d H:i', $held['when']) . ", $held[now] then; repository " . substr($repo, 0, 16) . ')');
    return ['ok' => true, 'state' => backupScan()];
}

const BACKUP_PARTS_EVERY = 10;           // s: how often the tick compares the mounts while a part is held

/**
 * When what a missing part holds back was last backed up well (the engine's results.json, nobody else asked): per part
 * `good` [oldest, newest] over its rows — a share that goes to Kopia, an app's and a VM's own source by Kopia's last good
 * upload, any other share by its last local snapshot — or null when one of them isn't known. Pure.
 */
function backupPartsGood(array $held, ?array $results, array $settings): array
{
    $kopia = in_array(strtolower((string) backupSetting($settings, 'kopia', 'enabled', 'no')), ['yes', 'ja', '1', 'true'], true);
    return array_map(function (array $h) use ($results, $settings, $kopia): array {
        $good = [];
        foreach ($h['rows'] as $row) {
            $share = str_starts_with($row, 'share:') ? substr($row, 6) : null;
            $good[] = $share !== null && !($kopia && backupSetting($settings, "share|$share", 'mode') === 'kopia')
                ? (int) ($results['local'][$row]['good'] ?? 0) : (int) ($results['kopia'][$share ?? $row]['good'] ?? 0);
        }
        return $h + ['good' => $good && min($good) > 0 ? [min($good), max($good)] : null];
    }, $held);
}

/**
 * What a missing part's return changes, as one word: the mounts of the pools, disks and datasets below /mnt (the kernel's
 * table, no disk asked) and settings.ini's time (a share set to «not backed up»)
 */
function backupPartsStamp(?array $mounts = null, ?int $settings = null): string
{
    $m = [];
    foreach ($mounts ?? mountTable() as $x) {
        if (preg_match('#^/mnt/(?!(?:user0?|addons|disks|remotes|rootshare)(?:/|$))#', $x['mount'])) {
            $m[] = $x['mount'] . ' ' . $x['fs'];
        }
    }
    sort($m, SORT_STRING);
    return md5(implode("\n", $m) . "\n" . ($settings ?? (int) @filemtime(BACKUP_DATA_DIR . '/settings.ini')));
}

/**
 * His tick (engine 2.87), only while his state shows a missing part: the mounts or settings.ini are others than at the last
 * look, and calm since the tick before → the engine looks again (backup.sh --part-look through atd: what is back goes out of
 * parts-held.json; no run; on a sleeping disk only the names at its top, as every check); the file says another thing than
 * his state → his state anew. Not while a run goes (it says it itself), nor while he isn't hired (a let-go Mr. Backupsy
 * starts no look of the engine's on his own). $h (held, file, stamp, busy, launch, scan, hired) for the tests; what it did, or null.
 */
function backupPartsTick(?int $now = null, ?array $h = null): ?string
{
    static $last = 0;
    $now ??= time();
    $held = $h['held'] ?? ($GLOBALS['backup']['parts_held'] ?? []);
    if (!is_array($held) || !$held) {
        $GLOBALS['backupPartsMemo'] = [];
        return null;
    }
    if ($h === null && $now - $last < BACKUP_PARTS_EVERY && $now >= $last) {
        return null;
    }
    $last = $now;
    if (!($h['hired'] ?? fn (): bool => deskHired('backup'))()) {
        return null;
    }
    if ($h === null && (backupHomeAsleep(BACKUP_DATA_DIR) || !is_file(BACKUP_SCRIPT_DIR . '/backup.sh'))) {
        return null;
    }
    $plain = fn (array $l): array => array_map(fn ($p) => array_diff_key($p, ['good' => 0]), $l);
    if ($plain($h['file'] ?? backupPartsHeld()) !== $plain($held)) {
        ($h['scan'] ?? 'backupScan')();
        return 'scan';
    }
    $stamp = $h['stamp'] ?? backupPartsStamp();
    $memo = &$GLOBALS['backupPartsMemo'];
    $calm = ($memo['seen'] ?? null) === $stamp;
    $memo['seen'] = $stamp;
    if (!$calm || ($memo['looked'] ?? null) === $stamp || ($h['busy'] ?? fn (): bool => backupLockHolder() !== null)()) {
        return null;
    }
    $memo['looked'] = $stamp;
    ($h['launch'] ?? fn () => backupLaunch([BACKUP_SCRIPT_DIR . '/backup.sh', '--part-look']))();
    return 'launched';
}

/**
 * «That's intended…» (one click at the error, engine 2.87): a part of a source is gone for good — the engine looks again,
 * forgets a pool or disk or accepts a dataset (until it is mounted again), and the next backup goes on without it. Behind
 * its lock; only for a part the page showed and that is still missing.
 */
function backupPartAccept(string $key): array
{
    $dir = backupCheckReady();
    $held = preg_match(BACKUP_PART_KEY, $key) ? array_values(array_filter(backupPartsHeld(), fn ($p) => $p['key'] === $key && $p['accept'])) : [];
    // an unencrypted USB disk's step waits for it alone (engine 2.93, files.sh): a folder that is empty or gone on purpose
    // (`empty:<folder>`), a disk or pool nobody waits for (`base:`) - only what its last run held and his page showed
    foreach ($held ? [] : backupTargetsState() as $t) {
        foreach ((array) ($t['files']['held'] ?? []) as $h) {
            if (in_array($key, $h['keys'], true)) {
                $held[] = ['name' => str_starts_with($key, 'base:') ? substr($key, 5) : $h['value'], 'sources' => [$h['unit']]];
            }
        }
    }
    if (!$held) {
        throw new Problem('part_stale');
    }
    if (backupPartSay($dir, '--part-accept', $key) === null) {
        return ['ok' => true, 'back' => true, 'state' => backupScan()];
    }
    logLine("Backup: the user said {$held[0]['name']} is gone on purpose - the backup goes on without it (" . implode(', ', $held[0]['sources']) . ')');
    return ['ok' => true, 'state' => backupScan()];
}

/**
 * The click passed on to the engine (backup.sh --part-accept, --part-undo; behind its lock) → its answer; null: not there any
 * more — back meanwhile, or nothing needs it: the engine's file says so now, the page's state anew too.
 */
function backupPartSay(string $dir, string $option, string $keys): ?array
{
    [, $out] = run(['env', 'UB_DATA=' . BACKUP_DATA_DIR_USER, 'bash', "$dir/backup.sh", "$option=$keys"], 120);
    $j = json_decode(trim((string) $out), true);
    if (is_array($j) && ($j['ok'] ?? null) === true) {
        return $j;
    }
    $why = is_array($j) && is_string($j['why'] ?? null) && preg_match('/^[a-z_]{1,20}$/D', $j['why']) ? $j['why'] : 'no_answer';
    return match ($why) {
        'not_missing' => null,
        'busy'        => throw new Problem('backup_running'),
        'unreadable', 'covered' => throw new Problem('part_stale'),
        default       => throw new Problem('command_failed', ['detail' => "backup.sh $option: $why"]),
    };
}

/** Those of $unheld (backupTruth()) the keys name, not yet (accept) or already (undo) said to be intended; another key, or too many for one call: part_stale */
function backupUnheldPick(array $unheld, array $keys, bool $accept): array
{
    $known = array_column(array_filter($unheld, fn ($u) => $u['key'] !== '' && $u['accepted'] !== $accept), null, 'key');
    if (!$keys || count($keys) > 500 || array_filter($keys, fn ($k) => !isset($known[$k]))) {
        throw new Problem('part_stale');
    }
    return array_map(fn ($k) => $known[$k], $keys);
}

/**
 * «That's intended…» at the warning about folders no snapshot can hold (engine 2.87, state/unheld.json), or taken back: the runs
 * stop warning about exactly these (pool or disk and the subvolume's uuid) until another VM or app uses one, or warn again. What is backed up stays the same,
 * they are in no backup. Only for what the page showed; changed since → part_stale, nothing passed on.
 *
 * @param list<string> $keys
 */
function backupUnheldMeant(array $keys, bool $accept): array
{
    $dir = backupCheckReady();
    $picked = backupUnheldPick(backupTruth()['unheld'], $keys, $accept);
    $did = backupPartSay($dir, $accept ? '--part-accept' : '--part-undo', implode(',', $keys))['keys'] ?? [];
    $done = array_values(array_filter($picked, fn ($u) => is_array($did) && in_array($u['key'], $did, true)));
    if (!$done) {
        return ['ok' => true, 'back' => true, 'state' => backupScan()];
    }
    $names = backupUnheldNames($done);
    logLine('Backup: ' . ($accept ? 'the user said it is intended that this is in no backup - no more warnings about it: ' : 'the user wants to be warned again about what is in no backup: ') . $names);
    // one of them gone or used by another VM or app since the page's look: the page says «changed» and shows what is so now
    return ['ok' => true, 'state' => backupScan()] + (count($done) < count($picked) ? ['back' => true] : []);
}

/**
 * Object Lock and Kopia's maintenance as the engine kept them (state/kopia-lock.json) — the facts in exactly their
 * shape: those of the file, or when Kopia couldn't be asked the last ones it kept (`last`); `looked` the file's time,
 * `ok` whether Kopia answered then. Null: nothing known.
 */
function backupKopiaLockRead(?string $file = null): ?array
{
    $j = readJson($file ?? BACKUP_DATA_DIR . '/state/kopia-lock.json');
    if (!is_array($j) || ($j['v'] ?? null) !== 1 || !is_int($j['time'] ?? null)) {
        return null;
    }
    $facts = ($j['ok'] ?? null) === true ? $j : (is_array($j['last'] ?? null) && ($j['last']['ok'] ?? null) === true ? $j['last'] : null);
    $out = ['looked' => $j['time'], 'ok' => ($j['ok'] ?? null) === true, 'lock' => null, 'maintenance' => null, 'identity' => ''];
    if ($facts === null) {
        return $out;
    }
    $l = $facts['lock'] ?? null;
    if (is_array($l) && in_array($l['mode'] ?? null, ['COMPLIANCE', 'GOVERNANCE'], true) && is_int($l['period_s'] ?? null) && $l['period_s'] > 0) {
        $out['lock'] = ['mode' => $l['mode'], 'period_s' => $l['period_s']];
    }
    $m = $facts['maintenance'] ?? null;
    if (is_array($m) && is_bool($m['extend'] ?? null) && is_bool($m['full_enabled'] ?? null) && is_int($m['full_interval_s'] ?? null)) {
        $times = fn (mixed $l): array => array_values(array_filter(array_map('backupKopiaTime', is_array($l) ? $l : []), 'is_int'));
        $out['maintenance'] = ['owner' => is_string($m['owner'] ?? null) && preg_match('/^[^\x00-\x1f]{0,200}$/uD', $m['owner']) ? $m['owner'] : '',
            'extend' => $m['extend'], 'full_enabled' => $m['full_enabled'], 'full_interval_s' => max(0, $m['full_interval_s']),
            'next_full' => backupKopiaTime($m['next_full'] ?? null),
            'last_full' => ($t = $times($m['full_runs'] ?? null)) ? max($t) : null,
            'last_extend' => ($t = $times($m['extend_runs'] ?? null)) ? max($t) : null];
    }
    $out['identity'] = is_string($facts['identity'] ?? null) && preg_match('/^[^\x00-\x1f]{1,200}$/uD', $facts['identity']) ? $facts['identity'] : '';
    return $out;
}

/** One of Kopia's times (RFC 3339 with up to nanoseconds, «2026-10-17T22:23:35.88171268+02:00») as a Unix time — else null */
function backupKopiaTime(mixed $s): ?int
{
    if (!is_string($s) || !preg_match('/^(\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d)(?:\.\d{1,9})?(Z|[+-]\d\d:\d\d)$/D', $s, $m)) {
        return null;
    }
    $d = DateTimeImmutable::createFromFormat('Y-m-d\TH:i:sP', $m[1] . ($m[2] === 'Z' ? '+00:00' : $m[2]));
    return $d === false ? null : $d->getTimestamp();
}

/**
 * Whether Kopia still extends the Object Lock (only at its full maintenance): nothing without a lock. A must:
 * extension or full maintenance off (`kopia_lock_extend`); the locks run out within the margin (`kopia_lock_lapse`:
 * the last extension + the period — Kopia's maintenance owner another user@host, the Kopia server stopped …).
 * A recommendation: the full maintenance late (`kopia_lock_late`: later than its interval by more than 12 hours, or never
 * `kopia_lock_never`: never extended yet, its first full maintenance long overdue) while the locks still hold. Facts once known stay the measure while Kopia can't be asked.
 *
 * @return list<array> the findings
 */
function backupKopiaLockJudge(?array $j, int $now, ?string $name = null): array
{
    $m = $j['maintenance'] ?? null;
    if (!is_array($j) || $j['lock'] === null || !is_array($m)) {
        return [];
    }
    $period = $j['lock']['period_s'];
    $base = ['name' => $name ?? 'kopia', 'mode' => $j['lock']['mode'],
             'owner' => $m['owner'] !== '' ? $m['owner'] : '–', 'me' => $j['identity'] !== '' ? $j['identity'] : '–'];
    $out = [finding('kopia_lock_extend', 'required', $m['extend'] && $m['full_enabled'], $base, 'docker')];
    if (!$m['extend'] || !$m['full_enabled']) {
        return $out;
    }
    $last = $m['last_extend'];
    $interval = $m['full_interval_s'] > 0 ? $m['full_interval_s'] : 86400;
    if ($last !== null) {
        $until = $last + $period;
        $margin = min(max(BACKUP_LOCK_MARGIN, intdiv($period, 4)), intdiv($period, 2));
        // the dates written out for a notification; *_t the times the Team Lead's page writes in the reader's language
        $p = $base + ['last' => date('Y-m-d H:i', $last), 'until' => date('Y-m-d H:i', $until), 'last_t' => $last, 'until_t' => $until];
        $out[] = finding('kopia_lock_lapse', 'required', $until - $now >= $margin, $p, 'docker');
        if ($until - $now >= $margin) {
            $out[] = finding('kopia_lock_late', 'recommended', $now - $last <= $interval + BACKUP_LOCK_LATE, $p, 'docker');
        }
    } elseif ($m['next_full'] !== null) {
        // never extended yet (a fresh repository): said only once its first full maintenance is long overdue
        $out[] = finding('kopia_lock_never', 'recommended', $now - $m['next_full'] <= BACKUP_LOCK_LATE,
            $base + ['next' => date('Y-m-d H:i', $m['next_full']), 'next_t' => $m['next_full']], 'docker');
    }
    return $out;
}

/** Is a new look at Object Lock and Kopia's maintenance due (backup.sh --kopia-lock)? $j: backupKopiaLockRead() */
function backupLockDue(?array $j, int $now): bool
{
    if ($j === null || $j['looked'] > $now) {
        return true;
    }
    $age = $now - $j['looked'];
    return $age >= (!$j['ok'] ? BACKUP_LOCK_RETRY : ($j['lock'] !== null ? BACKUP_LOCK_EVERY : BACKUP_LOCK_PLAIN));
}

/**
 * His tick: a few times a day the engine asks Kopia about Object Lock and its maintenance (backup.sh --kopia-lock through
 * atd, read only for Kopia) — only while Kopia is on, never while the engine's lock is held (a run asks itself after its
 * Kopia phase), never with the engine's folder on a sleeping disk. Looked at every 10 minutes, launched at most hourly.
 * Not while he isn't hired (a let-go Mr. Backupsy asks Kopia nothing on his own). $hired: the tests'.
 */
function backupLockTick(?int $now = null, ?bool $hired = null): ?string
{
    static $looked = 0, $launched = 0;
    $now ??= time();
    if ($now - $looked < BACKUP_LOCK_LOOK || $now - $launched < BACKUP_LOCK_RETRY) {
        return null;
    }
    $looked = $now;
    if (!($hired ?? deskHired('backup'))) {
        return 'not_hired';
    }
    $dir = BACKUP_SCRIPT_DIR;
    $data = BACKUP_DATA_DIR;
    if (!is_file("$dir/backup.sh") || backupHomeAsleep($data) || !is_file("$data/settings.ini")
        || !backupSettingsSummary(backupReadSettings("$data/settings.ini"))['kopia_enabled']
        || !backupLockDue(backupKopiaLockRead(), $now) || flockHeld("$data/state/lock")
        || version_compare((string) (backupAbout($dir)['version'] ?? '0'), BACKUP_GUARD_ENGINE, '<')) {
        return null;
    }
    $launched = $now;
    backupLaunch(["$dir/backup.sh", '--kopia-lock']);
    return 'launched';
}

// ===================================================================== setup (setup.sh --plan / --apply)

const BACKUP_SETUP_KEYS = ['mode', 'retention', 'kopia_retention', 'method', 'kopia_ignore', 'kopia_known', 'exclude_dataset'];
const BACKUP_ITEM_KEYS  = ['kopia', 'folder', 'kopia_retention', 'kopia_ignore'];     // [app|vm "<name>"], engine 2.19

/** setup.sh's progress (state/setup-status.json), without the messages */
function backupSetupStatus(): array
{
    $data = BACKUP_DATA_DIR;
    $s = readJson("$data/state/setup-status.json");
    $running = $s && ($s['result'] ?? '') === 'running' && posix_kill((int) ($s['pid'] ?? 0), 0)
        && flockHeld("$data/state/lock");
    if ($s && ($s['result'] ?? '') === 'running' && !$running) {
        $s['result'] = 'failed';               // killed hard
    }
    return [
        'running' => $running,
        'mode'    => $s['mode'] ?? null,
        'result'  => $s['result'] ?? null,
        'started' => $s['started'] ?? null,
        'finished' => $s['finished'] ?? null,
        'written' => $s['written'] ?? false,
        'errors'  => $s['errors'] ?? 0,
        'warnings' => $s['warnings'] ?? 0,
        'plan_time' => @filemtime("$data/state/setup-plan.json") ?: null,
        // a plan that failed writes no setup-plan.json: its messages are all the page gets (text as the engine says it)
        'messages' => array_values(array_slice(array_filter(array_map(
            fn ($m) => is_array($m) && is_string($m['text'] ?? null)
                ? ['level' => in_array($m['level'] ?? '', ['ok', 'hint', 'warn', 'error'], true) ? $m['level'] : 'hint',
                   'step' => preg_replace('/[^a-z_]/', '', (string) ($m['step'] ?? '')), 'text' => mb_substr(strip_tags($m['text']), 0, 300)]
                : null,
            is_array($s['messages'] ?? null) ? $s['messages'] : []
        )), 0, 20)),
    ];
}

/** Looks at the server and makes proposals — writes nothing but state/setup-plan.json */
function backupSetupPlan(bool $measure): array
{
    $dir = backupCheckReady();
    backupLaunch(["$dir/setup.sh", '--plan'], ['UB_SIZE_TIMEOUT' => $measure ? 120 : 0]);
    logLine('Backup: setup.sh --plan started via at' . ($measure ? ' (measuring sizes)' : ''));
    return ['ok' => true, 'started' => backupSetupWait(), 'state' => backupScan()];
}

/** The last plan plus progress and messages of the last plan/apply — planned anew once after an engine update */
function backupSetupGet(): array
{
    $data = BACKUP_DATA_DIR;
    $plan = readJson("$data/state/setup-plan.json");
    $state = $GLOBALS['backup'] ?? backupScan();
    $noteFile = "$data/state/" . BACKUP_REPLAN_FILE;
    $note = readJson($noteFile);
    $holder = backupLockHolder();
    $st = backupSetupStatus();
    // never a plan the engine refuses; never over an Apply that ended «errors» (engine 2.67): its messages stay until the user acts
    $free = $holder === null && !$st['running'] && backupTrustState($data) === null
        && !($st['mode'] === 'apply' && $st['result'] === 'errors' && $st['written']);
    $replan = backupSetupReplan($plan, $state, $note, $free, time());
    if ($replan['note'] !== $note && $replan['note'] !== null) {
        try {
            writeAtomic($noteFile, jsonEncode($replan['note']), 0600, 0, 0);
        } catch (Throwable $e) {
            logLine('Backup: could not note the plan made anew after the engine update: ' . $e->getMessage());
            $replan['start'] = false;       // without the note it could start again at every look: not at all then
        }
    }
    if ($replan['start']) {
        try {
            backupLaunch([BACKUP_SCRIPT_DIR . '/setup.sh', '--plan'], ['UB_SIZE_TIMEOUT' => 0]);
            logLine("Backup: the plan was made by engine {$replan['note']['from']}, this is {$replan['note']['to']} — setup.sh --plan started via at (once)");
            backupSetupWait();
        } catch (Throwable $e) {
            logLine('Backup: the plan anew after the engine update could not start: ' . $e->getMessage() . ' (not again for this engine)');
            $replan['plan'] = $plan;        // the old one then, as before
        }
    }
    // 1.63.0: a partnership ended and paired anew at the Team Lead since the plan — the plan names the old pair, the page
    // shows no change while settings.ini still sends to the gone one: made anew too (backupSetupPairsReplan())
    if (!$replan['start'] && function_exists('partnerPairs') && @lstat(partnerDir() . '/pairs.json') !== false) {
        $pairsFile = "$data/state/" . BACKUP_REPLAN_PAIRS_FILE;
        $pairsNote = readJson($pairsFile);
        $sending = array_column(array_filter(partnerPairs(), fn ($p) => $p['my_key'] !== null), 'id');
        $again = backupSetupPairsReplan($replan['plan'], $state, $sending, $pairsNote, $free, time());
        if ($again['start']) {
            try {
                writeAtomic($pairsFile, jsonEncode($again['note']), 0600, 0, 0);
                backupLaunch([BACKUP_SCRIPT_DIR . '/setup.sh', '--plan'], ['UB_SIZE_TIMEOUT' => 0]);
                logLine('Backup: the partnerships changed at the Team Lead since the plan (' . implode(', ', $sending) . ') — setup.sh --plan started via at (once)');
                backupSetupWait();
                $replan['plan'] = null;
            } catch (Throwable $e) {
                logLine('Backup: the plan anew after the partnerships changed could not start: ' . $e->getMessage() . ' (not again for these pairs)');
            }
        }
    }
    $plan = $replan['plan'];
    if (is_array($plan['shares'] ?? null)) {
        $asleep = sleepingDisks();
        $place = backupPlaceFacts($plan['shares'], var: readCfg('/var/local/emhttp/var.ini'), pools: waPoolRedundancy(readCfg('/var/local/emhttp/disks.ini', true), known: waPoolsKnown()));
        $half = officeOpenFills(DATA_DIR . '/restore', true);      // a whole share's restore under way or broken off: half of it isn't «back»
        foreach ($plan['shares'] as &$share) {
            $share += backupShareTop($share, $asleep);
            $share['filling'] = isset($half[(string) ($share['name'] ?? '')]);
            $share['place'] = $place[(string) ($share['name'] ?? '')] ?? [];
            if (!empty($share['partner_ok']) && !in_array(strtolower((string) ($share['name'] ?? '')), ['', 'appdata', 'system', 'domains'], true)) {
                $share += backupPlaceHolds($share, $asleep);       // 2.0.1: what a partner gets with the place
            }
        }
        unset($share);
    }
    $run = readJson("$data/state/setup-status.json");
    if (is_array($plan)) {
        $plan['place_offer'] = backupPlaceOffer();      // the office's share while Unraid has none: the setup's first step offers it
        $plan['notes'] = backupSetupNotes($plan['messages'] ?? null);   // the messages grouped, for the page
        $plan = backupPlanVolumeCaches($plan);
        // the units the pairs sent up to 1.59 (the step partner-simple): proposed at «local + partner» until applied
        $plan['migrated'] = function_exists('partnerMigratedPending') ? (object) partnerMigratedPending() : (object) [];
        backupPlaceLocalSettle();
        try {
            backupDeclineForget($plan);
        } catch (Throwable $e) {
            logLine('Backup: the declined proposals could not be tidied: ' . $e->getMessage());
        }
        $plan['declined'] = (object) backupDeclined();     // 1.60.1: the proposals the user declined, with the value proposed
        $plan = backupPlanPartnerChoice($plan);
    }
    if (is_array($run)) {
        $run['notes'] = backupSetupNotes($run['messages'] ?? null);
    }
    return [
        'ok'     => true,
        'status' => backupSetupStatus(),
        'run'    => $run,
        'plan'   => $plan,
    ];
}

/** The room a partner has left for this office, as it said last: its quota's rest, never more than its pool's; null: not known */
function backupPartnerRoom(mixed $entry): ?array
{
    $st = is_array($entry) && is_array($entry['status'] ?? null) ? $entry['status'] : [];
    $q = $st['quota'] ?? [];
    $rest = array_filter([is_int($q['bytes'] ?? null) && $q['bytes'] > 0 && is_int($q['used_bytes'] ?? null) ? max(0, $q['bytes'] - $q['used_bytes']) : null,
                          $st['pool']['free_bytes'] ?? null], 'is_int');
    return $rest && is_int($entry['status_time'] ?? null) ? ['free' => min($rest), 'time' => $entry['status_time']] : null;
}

/**
 * 2026-10-29 (test4: five pairs called «Tower»): a gone partner's units and the pairs of its name. The engine names a
 * partner by its id (settings.ini [share|vm|app] partner = <id>, [general] partner_place) and hands a gone pair's units
 * to the one of the same address or key, or to the only pair of its name (setup.sh step_partners, partner_anew_match) —
 * with two of the name it may take the first of the same address, or none, and says only «paired anew as Tower». So the
 * office asks: `partner_choose` lists per gone pair whose name several pairs carry (partnerApplyPending()'s `choose`)
 * its id, name, address, units and the candidates (id, name, address, port, paired, last_heard, pick: the engine's
 * guess); the page holds the Apply until the user chose and puts the chosen id into the units' partner lists, which
 * Apply sends as decisions (the engine keeps an id that is paired). The plan's partners get `paired` and `last_heard`
 * too (what tells namesakes apart on the page). Pure but for the Team Lead's files.
 */
function backupPlanPartnerChoice(array $plan, ?array $wait = null, ?array $pairs = null, ?array $seen = null): array
{
    if (!function_exists('partnerApplyPending') || !is_array($plan['partners'] ?? null)) {
        return $plan;
    }
    $pairs ??= @lstat(partnerDir() . '/pairs.json') !== false ? partnerPairs() : [];
    $byId = array_column($pairs, null, 'id');
    $seen ??= $byId && function_exists('partnerStateRead') ? partnerStateRead()['pairs'] : [];
    foreach ($plan['partners'] as &$p) {
        if (is_array($p) && is_string($p['id'] ?? null) && isset($byId[$p['id']])) {
            $p['paired'] = $byId[$p['id']]['paired'];
            $p['last_heard'] = $byId[$p['id']]['last_heard'];
            $p['room'] = backupPartnerRoom($seen[$p['id']] ?? null);
        }
    }
    unset($p);
    $wait ??= partnerApplyPending(null, $pairs ?: null);
    $plan['partner_choose'] = array_values(array_map(fn ($e) => ['id' => $e['id'], 'name' => $e['name'], 'address' => $e['address'] ?? '', 'units' => $e['units'],
        'candidates' => $e['choose']], array_filter($wait['ended'] ?? [], fn ($e) => !empty($e['choose']) && !empty($e['units']))));
    // 2.0.1: gone id => the pair it became, for what is kept per partner (the backup place's «stays here»)
    $plan['partner_now'] = (object) array_filter(array_map(fn ($e) => $e['anew']['id'] ?? null, array_column($wait['ended'] ?? [], null, 'id')));
    return $plan;
}

/**
 * The setup's messages (a plan's or the last apply's) as the page shows them — `notes` beside `messages`. Engine 2.39
 * gives every hint and warning a `code` and `params` (2.34: the «not agreed» hints); the page says a code in its own
 * words (`setup.msg.<code>`, desk.js `setupNoteItems()`). Messages of the same level and code make ONE entry with an
 * item each (three apps with Docker volumes → one entry listing them), in the order they came; a message with the code
 * `more` is the second line of the one before it (kept as that item's `more`, shown only where the page falls back to
 * the English). Docker volumes are judged here (`backupVolumeItems()`): cache or real data. Engine 2.58 codes the OK and
 * error lines too. A message without a code (an older engine's OK and error lines or plan, a code of an unknown shape)
 * stays an entry of its own with its text — never lost. Pure.
 *
 * @return list<array{level: string, step: string, code?: string, items: list<array{text: string, params?: array, more?: list<string>}>}>
 */
function backupSetupNotes(mixed $messages): array
{
    if (!is_array($messages)) {
        return [];
    }
    $str = fn ($v) => is_scalar($v) ? (string) $v : '';
    $out = [];
    $at = [];           // "<level>|<code>" → its entry
    $last = null;       // [entry, item] the next `more` line belongs to
    foreach ($messages as $m) {
        if (!is_array($m)) {
            continue;
        }
        $level = $str($m['level'] ?? '') ?: 'info';
        $step = $str($m['step'] ?? '');
        $text = $str($m['text'] ?? '');
        $code = $str($m['code'] ?? '');
        if ($code === 'more' && $last !== null) {
            $out[$last[0]]['items'][$last[1]]['more'][] = trim($text);
            continue;
        }
        if ($code === '' || $code === 'more' || !preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $code)) {
            $out[] = ['level' => $level, 'step' => $step, 'items' => [['text' => $text]]];
            $last = [array_key_last($out), 0];
            continue;
        }
        $params = is_array($m['params'] ?? null) ? $m['params'] : [];
        $items = $code === 'docker_volumes' ? backupVolumeItems($params, $text)
            : [[$code, ['text' => $text, 'params' => backupNoteParams($params)]]];
        foreach ($items as [$c, $item]) {
            // 2026-10-17: a cache that fills itself again is nothing to fix - a hint, never counted as a warning
            $lv = $c === 'volumes_cache' && $level === 'warn' ? 'hint' : $level;
            $k = "$lv|$c";
            if (!isset($at[$k])) {
                $out[] = ['level' => $lv, 'step' => $step, 'code' => $c, 'items' => []];
                $at[$k] = array_key_last($out);
            }
            $out[$at[$k]]['items'][] = $item;
            $last = [$at[$k], array_key_last($out[$at[$k]]['items'])];
        }
    }
    return $out;
}

/** A coded message's params as the page fills them in: names of a placeholder's shape, values plain text (≤ 500 characters) */
function backupNoteParams(array $params): array
{
    $out = [];
    foreach ($params as $k => $v) {
        if (is_string($k) && preg_match('/^[a-z][a-z0-9_]{0,31}$/D', $k) && (is_scalar($v) || $v === null)) {
            $out[$k] = mb_substr((string) $v, 0, 500);
        }
    }
    return $out;
}

/**
 * The Docker volumes warning (engine 2.39: `docker_volumes` {app, volumes: [{name, target}]}) as items of
 * `volumes_cache` (only caches that fill themselves again — `backupVolumeIsCache()` — harmless) and `volumes_data`
 * (real data, not in the backup: bind-mount it into appdata); an app with both gets one of each. `paths` lists the
 * paths in the container, a named volume's name beside its path; `n` how many. Without a usable list (another shape):
 * the message as it came, under its own code — the page then shows the engine's text.
 *
 * @return list<array{0: string, 1: array}>
 */
function backupVolumeItems(array $params, string $text): array
{
    $app = is_scalar($params['app'] ?? null) ? mb_substr((string) $params['app'], 0, 200) : '';
    $kinds = ['volumes_data' => [], 'volumes_cache' => []];
    foreach (is_array($params['volumes'] ?? null) ? $params['volumes'] : [] as $v) {
        if (!is_array($v)) {
            continue;
        }
        $name = is_scalar($v['name'] ?? null) ? mb_substr((string) $v['name'], 0, 200) : '';
        $target = is_scalar($v['target'] ?? null) ? mb_substr((string) $v['target'], 0, 300) : '';
        if ($name === '' && $target === '') {
            continue;
        }
        $label = $target === '' ? $name : ($name === '' ? $target : "$target ($name)");
        $kinds[backupVolumeIsCache($target, $name) ? 'volumes_cache' : 'volumes_data'][] = $label;
    }
    $items = [];
    foreach ($kinds as $code => $labels) {
        if ($labels) {
            $items[] = [$code, ['text' => $text, 'params' => ['app' => $app, 'paths' => implode(', ', $labels), 'n' => count($labels)]]];
        }
    }
    return $items ?: [['docker_volumes', ['text' => $text, 'params' => backupNoteParams($params)]]];
}

/**
 * Whether a Docker volume looks like a cache that fills itself again (downloaded models, thumbnails, temporary files):
 * a part of its path in the container is cache/caches/.cache/tmp/temp/transcode(s) (`/cache`, `/root/.cache/huggingface`,
 * `/var/tmp`), or its name has cache/tmp/temp as a word of its own (`model-cache`). Everything else counts as real data —
 * when in doubt the page says «data» and how to keep it.
 */
function backupVolumeIsCache(string $target, string $name): bool
{
    foreach (explode('/', strtolower($target)) as $part) {
        if (preg_match('/^\.?(cache|caches|tmp|temp|transcode|transcodes|transcoding)$/D', $part)) {
            return true;
        }
    }
    return $name !== '' && (bool) preg_match('/(^|[-_.])(cache|caches|tmp|temp)([-_.]|$)/D', strtolower($name));
}

/**
 * The plan's containers with their cache volumes (2026-10-17, a user scared his photos were not backed up: the app row's
 * red chip «Docker volumes: /cache» was immich's model cache): `volumes_cache` lists the paths of `volumes` (paths in the
 * container) that are caches by `backupVolumeIsCache()` - the one rule; a volume's name comes from the plan's
 * `docker_volumes` message of the same app (the plan's container lists paths only). The page shows those grey, the rest
 * red. Pure.
 */
function backupPlanVolumeCaches(array $plan): array
{
    if (!is_array($plan['containers'] ?? null)) {
        return $plan;
    }
    $names = [];            // app → path → volume name
    foreach (is_array($plan['messages'] ?? null) ? $plan['messages'] : [] as $m) {
        if (!is_array($m) || ($m['code'] ?? '') !== 'docker_volumes' || !is_array($m['params']['volumes'] ?? null) || !is_scalar($m['params']['app'] ?? null)) {
            continue;
        }
        foreach ($m['params']['volumes'] as $v) {
            if (is_array($v) && is_string($v['target'] ?? null) && is_string($v['name'] ?? null)) {
                $names[(string) $m['params']['app']][$v['target']] = $v['name'];
            }
        }
    }
    foreach ($plan['containers'] as &$ct) {
        if (!is_array($ct)) {
            continue;
        }
        $name = is_string($ct['name'] ?? null) ? $ct['name'] : '';
        $ct['volumes_cache'] = array_values(array_filter(is_array($ct['volumes'] ?? null) ? $ct['volumes'] : [],
            fn ($t) => is_string($t) && $t !== '' && backupVolumeIsCache($t, $names[$name][$t] ?? '')));
    }
    unset($ct);
    return $plan;
}

const BACKUP_REPLAN_FILE = 'setup-replan.json';     // in the engine's state/: the office's note of its plan anew after an update

/**
 * After an engine update the setup's plan is the old engine's (2.33's plan lacks 2.34's place rows, …): it is made anew
 * on the next look (upgrade audit proposal 5) — when the plan's `version` (setup.sh writes the engine's version into
 * every plan) isn't the running engine's, the engine is compatible and nothing holds its lock. Once per engine version,
 * whatever comes of it: the note `state/setup-replan.json` {from, to, at} is written before setup.sh starts, and a note
 * for this engine (`to`) means «done» — a plan that fails or never starts is not tried again at every look (the page's
 * «Look at the server again» stays the user's), only after the next engine update. While it runs the page gets no plan
 * (the old one's shape may not be the new page's): it shows the setup as planning. The plan it made — the first of this
 * engine's after the note — carries a message `replanned` (setup.msg.replanned, «planned anew after the update») in its
 * list; the note then remembers that plan's `time`, so a later plan says nothing of it.
 * Pure: $plan as read, $state the desk's (version, compatible, found, running), $free = nothing holds the lock.
 *
 * @return array{plan: ?array, start: bool, note: ?array}  the plan to answer, start setup.sh --plan, the note to keep
 */
function backupSetupReplan(?array $plan, array $state, ?array $note, bool $free, int $now): array
{
    $engine = is_string($state['version'] ?? null) ? $state['version'] : '';
    $made = is_string($plan['version'] ?? null) ? $plan['version'] : '';      // a plan without one: older than all
    $noted = is_array($note) && is_string($note['to'] ?? null) && $note['to'] === $engine;
    if (!$plan || $engine === '') {
        return ['plan' => $plan, 'start' => false, 'note' => $note];
    }
    if ($made !== $engine) {
        if ($noted || empty($state['found']) || empty($state['compatible']) || !empty($state['running']) || !$free) {
            return ['plan' => $plan, 'start' => false, 'note' => $note];        // done once already, or not now
        }
        return ['plan' => null, 'start' => true, 'note' => ['from' => $made !== '' ? $made : '?', 'to' => $engine, 'at' => $now]];
    }
    // this engine's plan: the first one after the note is the plan made anew — said in its messages
    if (!$noted) {
        return ['plan' => $plan, 'start' => false, 'note' => $note];
    }
    $time = (int) ($plan['time'] ?? 0);
    if (!isset($note['plan']) && $time >= (int) ($note['at'] ?? 0) - 5) {
        $note['plan'] = $time;
    }
    if (($note['plan'] ?? null) === $time) {
        $plan['messages'] = array_merge(is_array($plan['messages'] ?? null) ? $plan['messages'] : [], [[
            'level' => 'info', 'step' => 'plan', 'code' => 'replanned', 'params' => ['from' => (string) $note['from'], 'to' => $engine],
            'text' => "Planned anew after the update (engine {$note['from']} → $engine)",
        ]]);
    }
    return ['plan' => $plan, 'start' => false, 'note' => $note];
}

const BACKUP_REPLAN_PAIRS_FILE = 'setup-replan-pairs.json';   // in the engine's state/: the pairs the office last planned anew for

/**
 * 1.63.0 (a re-pairing on the test servers): the setup's plan names the partners as the Team Lead paired them when it was
 * made (plan.partners). A partnership ended and paired anew since — the plan still has the old id, the draft equals
 * settings.ini, the page shows no change and offers no Apply, while the Team Lead says units wait. When the pairs this
 * office sends to ($sending, ids) aren't the plan's, the plan is made anew on the next look — its setup.sh hands the old
 * pair's units to the new one (hint partner_anew) and the page proposes it. Once per set of pairs, whatever comes of it:
 * the note {pairs, at} is written before setup.sh starts (a failing plan is not tried again at every look). Only for a
 * plan of an engine that names its partners (2.27+), found, compatible, nothing running, the lock free.
 * Pure: $plan as read, $state the desk's, $note the last one.
 *
 * @return array{start: bool, note: ?array}
 */
function backupSetupPairsReplan(?array $plan, array $state, array $sending, ?array $note, bool $free, int $now): array
{
    if (!$plan || !is_array($plan['partners'] ?? null) || empty($state['found']) || empty($state['compatible']) || !empty($state['running']) || !$free) {
        return ['start' => false, 'note' => $note];
    }
    $planned = [];
    foreach ($plan['partners'] as $p) {
        if (is_string($p['id'] ?? null) && preg_match('/^[0-9a-f]{8}$/D', $p['id'])) {
            $planned[] = $p['id'];
        }
    }
    $planned = array_values(array_unique($planned));
    $paired = array_values(array_unique(array_filter($sending, fn ($id) => is_string($id) && preg_match('/^[0-9a-f]{8}$/D', $id))));
    sort($planned);
    sort($paired);
    $fp = implode(',', $paired);
    if ($planned === $paired || (is_array($note) && ($note['pairs'] ?? null) === $fp)) {
        return ['start' => false, 'note' => $note];
    }
    return ['start' => true, 'note' => ['pairs' => $fp, 'at' => $now]];
}

/**
 * What speaks against each share as the backup place — the five points, warnings only: the office never
 * blocks or changes the user's choice (the setup's step 0 shows them for the share chosen):
 *   same_pool      on a pool appdata lies on too: a failing pool takes the apps and their dumps together
 *   no_history     a part without snapshots (no ZFS/btrfs, or the plan found it "live"): the packages keep
 *                  only the last state, no earlier nights
 *   secondary      a secondary storage is set: the mover moves the packages between drives
 *   no_redundancy  (info) a pool without mirror/raidz/raid1…, or the array without parity
 *   no_reserve     (info) built to lose a drive, but can't now: one failed or is being built anew, or its state isn't
 *                  known (2.0.4: a mirror with one half gone counted as a mirror, a disabled parity disk as parity)
 * `where` names the pool or disk ('' = the array). From the shares' cfg on the flash, Unraid's disks.ini
 * and where the plan found each share's folders — never from the disks themselves. $var: var.ini, what the array
 * builds; $pools: waPoolRedundancy()'s answer — a pool it doesn't know goes by its layout. Paths for the tests.
 *
 * @return array<string, list<array{code: string, where: string}>>  share name => its warnings
 */
function backupPlaceFacts(array $shares, string $cfgDir = '/boot/config/shares', string $disksIni = '/var/local/emhttp/disks.ini', array $var = [], array $pools = []): array
{
    $disks = readCfg($disksIni, true);
    $bases = [];
    $cfgs = [];
    foreach ($shares as $sh) {
        $name = (string) ($sh['name'] ?? '');
        if (!preg_match('/^[\w .-]+$/D', $name) || $name[0] === '.') {
            continue;
        }
        $cfgs[$name] = readCfg("$cfgDir/$name.cfg");
        $bases[$name] = backupPlaceBases((string) ($sh['locations'] ?? ''), $cfgs[$name], $disks);
    }
    $appdata = null;
    foreach (array_keys($bases) as $name) {
        if (strtolower((string) $name) === 'appdata') {
            $appdata = $bases[$name];
        }
    }
    $parity = waParity($disks, waBuilding($var, $disks))['left'];      // null: no parity disk
    $fs = fn (string $base) => preg_replace('/^luks:/', '', strtolower((string) ($disks[$base]['fsType'] ?? '')));
    $out = [];
    foreach ($shares as $sh) {
        $name = (string) ($sh['name'] ?? '');
        if (!isset($bases[$name])) {
            continue;
        }
        $b = $bases[$name];
        $w = [];
        $same = $appdata !== null && strtolower($name) !== 'appdata' ? array_values(array_intersect($b['pools'], $appdata['pools'])) : [];
        if ($same) {
            $w[] = ['code' => 'same_pool', 'where' => $same[0]];
        }
        $flat = array_values(array_filter([...$b['pools'], ...$b['disks']], fn ($x) => !in_array($fs($x), ['', 'zfs', 'btrfs'], true)));
        if ($flat || ($sh['method'] ?? '') === 'live') {
            $w[] = ['code' => 'no_history', 'where' => $flat[0] ?? ''];
        }
        $use = strtolower((string) ($cfgs[$name]['shareUseCache'] ?? ''));
        if ($use === 'yes' || $use === 'prefer') {
            $w[] = ['code' => 'secondary', 'where' => (string) ($cfgs[$name]['shareCachePool2'] ?? '')];
        }
        $holds = array_map(fn ($p) => backupPoolHolds($p, $disks, $pools), array_combine($b['pools'], $b['pools']));
        if ($b['array'] && $disks) {
            $holds[''] = $parity === null ? 'no_redundancy' : ($parity > 0 ? '' : 'no_reserve');
        }
        foreach (['no_redundancy', 'no_reserve'] as $code) {             // the first one is enough: a pool before the array
            $at = array_search($code, $holds, true);
            if ($at !== false) {
                $w[] = ['code' => $code, 'where' => (string) $at];
                break;
            }
        }
        $out[$name] = $w;
    }
    return $out;
}

/**
 * Can the pool lose a drive now? '' yes · no_redundancy: it isn't built for it · no_reserve: it is, but one failed, is being
 * built anew, or what it holds isn't known. $pools: waPoolRedundancy()'s answer; a pool it says nothing of (not mounted, ZFS
 * without an answer) goes by Unraid's layout. A pool Unraid has no entry of: '' — nothing is said of it.
 */
function backupPoolHolds(string $pool, array $disks, array $pools): string
{
    $now = array_values(array_filter($pools, fn ($p) => $p['name'] === $pool && empty($p['unread'])))[0] ?? null;
    if ($now !== null && ($now['plan'] ?? null) !== null) {
        return $now['plan'] < 1 ? 'no_redundancy' : (($now['tolerates'] ?? 0) > 0 ? '' : 'no_reserve');
    }
    return !isset($disks[$pool]) || preg_match('/^(mirror|raidz|draid|raid1|raid5|raid6)/i', (string) ($disks[$pool]['fsProfile'] ?? '')) ? '' : 'no_redundancy';
}

/**
 * Where a share lies or may put files: pools and array disks where the plan found its folders, plus what
 * its cfg allows (primary and secondary storage; the array's disks by shareInclude/shareExclude).
 *
 * @return array{pools: list<string>, disks: list<string>, array: bool}
 */
function backupPlaceBases(string $locations, array $cfg, array $disks): array
{
    $pools = [];
    $onDisks = [];
    $array = false;
    foreach (array_map('trim', explode(',', $locations)) as $base) {
        if (!preg_match('/^[A-Za-z0-9_.-]+$/D', $base)) {
            continue;                                    // "-": no folder anywhere yet
        }
        if (preg_match('/^disk\d+$/D', $base)) {
            $onDisks[] = $base;
            $array = true;
        } else {
            $pools[] = $base;
        }
    }
    $use = strtolower((string) ($cfg['shareUseCache'] ?? ''));
    $primary = (string) ($cfg['shareCachePool'] ?? '');
    $secondary = (string) ($cfg['shareCachePool2'] ?? '');
    if ($use === 'no') {
        $array = true;
    } elseif ($use === 'only' && $primary !== '') {
        $pools[] = $primary;
    } elseif ($use === 'yes' || $use === 'prefer') {
        if ($primary !== '') {
            $pools[] = $primary;
        }
        if ($secondary !== '') {
            $pools[] = $secondary;
        } else {
            $array = true;
        }
    }
    if ($array && $cfg) {
        $include = array_filter(array_map('trim', explode(',', (string) ($cfg['shareInclude'] ?? ''))));
        $exclude = array_filter(array_map('trim', explode(',', (string) ($cfg['shareExclude'] ?? ''))));
        foreach ($disks as $id => $d) {
            if (($d['type'] ?? '') === 'Data' && preg_match('/^disk\d+$/D', (string) $id) && ($d['fsType'] ?? '') !== ''
                && (!$include || in_array($id, $include, true)) && !in_array($id, $exclude, true)) {
                $onDisks[] = (string) $id;
            }
        }
    }
    return ['pools' => array_values(array_unique($pools)), 'disks' => array_values(array_unique($onDisks)), 'array' => $array];
}

/**
 * The office's own share as the backup place, while Unraid has none of that name (owner 2026-10-21, a fresh server: the
 * missing place was a hint among everything else — the setup now starts with it). Where it would go, the five points in
 * order: a ZFS pool first (the packages' earlier backups in snapshots; only a dataset travels to a partner), one appdata
 * doesn't lie on when there is another, a mirror before a single drive; no ZFS pool: another pool (btrfs first); no pool:
 * the array. Only on that pool, no secondary storage — exclusive when Unraid permits exclusive shares (`exclusive`,
 * ⟦Global Share Settings⟧). `why` says what is second best: '' none,
 * `same_pool` (appdata lies on every ZFS pool), `no_zfs` (no ZFS pool here), `no_pool` (no pool: the array). `fresh`
 * false: Unraid knew the share (its cfg on the flash, Docker's or the VMs' paths) — nothing offered, what was there may
 * come back (lib/firsthome.php). `asleep`: the pool (or a disk of the array) sleeps — a click is refused, never woken.
 * Cheap: shares.ini, the flash's cfgs, disks.ini — never a disk.
 *
 * @return array{share: string, fresh: bool, pool: ?string, fs: string, why: string, mirror: bool, asleep: bool, exclusive: bool, appdata: ?string}|null
 */
function backupPlaceOffer(?array $h = null): ?array
{
    $live = $h === null;                                 // the tests' server has no pools of its own to ask
    $h ??= homeHost();
    $state = homeShareState(BACKUP_OFFICE_SHARE, $h);
    if ($state === null) {
        return null;
    }
    $disks = readCfg($h['disks_ini'], true);
    $asleep = [];
    foreach ($disks as $id => $d) {
        $asleep[(string) ($d['name'] ?? $id)] = diskAsleep($d);
    }
    // appdata's pools: its primary and secondary storage as its cfg on the flash says (any case, like Unraid's names)
    $appdata = [];
    foreach (glob($h['shares_dir'] . '/*.cfg') ?: [] as $f) {
        if (strcasecmp(basename($f, '.cfg'), 'appdata') === 0) {
            $c = readCfg($f);
            if (strtolower((string) ($c['shareUseCache'] ?? 'no')) !== 'no') {
                $appdata[] = (string) ($c['shareCachePool'] ?? '');
            }
            $appdata[] = (string) ($c['shareCachePool2'] ?? '');
        }
    }
    $appdata = array_values(array_filter($appdata));
    $best = null;
    $reserve = $live ? waPoolRedundancy($disks, known: waPoolsKnown()) : ($h['pools'] ?? []);
    foreach (homePools($h) as $pool) {
        $fs = preg_replace('/^luks:/', '', strtolower((string) ($disks[$pool]['fsType'] ?? '')));
        $mirror = isset($disks[$pool]) && backupPoolHolds($pool, $disks, $reserve) === '';
        $rank = [$fs === 'zfs' ? 2 : ($fs === 'btrfs' ? 1 : 0), in_array($pool, $appdata, true) ? 0 : 1, $mirror ? 1 : 0];
        if ($best === null || $rank > $best['rank']) {
            $best = ['rank' => $rank, 'pool' => $pool, 'fs' => $fs, 'mirror' => $mirror];
        }
    }
    $arrayAsleep = false;
    foreach ($asleep as $id => $sleeping) {
        $arrayAsleep = $arrayAsleep || ($sleeping && preg_match('/^disk\d+$/D', (string) $id));
    }
    $appdataPool = $appdata[0] ?? null;
    if ($best === null) {
        return ['share' => BACKUP_OFFICE_SHARE, 'fresh' => $state['fresh'], 'pool' => null, 'fs' => '', 'why' => 'no_pool', 'mirror' => false,
            'asleep' => $arrayAsleep, 'exclusive' => false, 'appdata' => $appdataPool];
    }
    $why = $best['rank'][0] < 2 ? 'no_zfs' : ($best['rank'][1] === 0 ? 'same_pool' : '');
    return ['share' => BACKUP_OFFICE_SHARE, 'fresh' => $state['fresh'], 'pool' => $best['pool'], 'fs' => $best['fs'], 'why' => $why,
        'mirror' => $best['mirror'], 'asleep' => baseAsleep($best['pool'], $asleep),
        'exclusive' => strtolower((string) (readCfg($h['share_cfg'])['shareUserExclusive'] ?? '')) === 'yes', 'appdata' => $appdataPool];
}

/**
 * «Create UnraidSecretaryOffice…» on the setup's first step: the office's share made by Unraid's own «Add Share» (lib/
 * firsthome.php homeMake(): emcmd, the fields Unraid's form sends; only on the pool, no secondary storage, or the array
 * for '') — the one share the office makes besides Unraid's standard ones, only on this click, never by
 * mkdir. Looked at again first: refused when the share is there (place_exists) or Unraid knew it (place_known), the pool
 * isn't one of Unraid's (place_pool_unknown) or it sleeps (place_pool_asleep, place_array_asleep: never woken). The page
 * then plans anew — the engine proposes the new office's share as the backup place.
 */
function backupPlaceMake(string $pool, ?array $h = null): array
{
    $h ??= homeHost();
    $offer = backupPlaceOffer($h);
    if ($offer === null) {
        throw new Problem('place_exists', ['share' => BACKUP_OFFICE_SHARE]);
    }
    if (!$offer['fresh']) {
        throw new Problem('place_known', ['share' => BACKUP_OFFICE_SHARE]);
    }
    if ($pool !== '' && !in_array($pool, homePools($h), true)) {
        throw new Problem('place_pool_unknown', ['pool' => mb_substr($pool, 0, 40)]);
    }
    $asleep = [];
    foreach (readCfg($h['disks_ini'], true) as $id => $d) {
        $asleep[(string) ($d['name'] ?? $id)] = diskAsleep($d);
    }
    $sleeps = $pool !== '' ? baseAsleep($pool, $asleep)
        : (bool) array_filter($asleep, fn ($s, $id) => $s && preg_match('/^disk\d+$/D', (string) $id), ARRAY_FILTER_USE_BOTH);
    if ($sleeps) {
        throw $pool !== '' ? new Problem('place_pool_asleep', ['pool' => $pool]) : new Problem('place_array_asleep');
    }
    $r = homeMake(BACKUP_OFFICE_SHARE, $pool !== '' ? $pool : null, $h);
    if (!$r['ok']) {
        logLine('Backup: Unraid did not create the share ' . BACKUP_OFFICE_SHARE . ' (' . ($r['error']['key'] ?? '?') . ')');
        throw new Problem($r['error']['key'], $r['error']['params']);
    }
    logLine('Backup: created the share ' . BACKUP_OFFICE_SHARE . " on the user's click (Unraid's «Add Share», "
        . ($pool !== '' ? "only on the pool $pool" : 'on the array') . ') as the backup place');
    return ['ok' => true, 'made' => BACKUP_OFFICE_SHARE, 'pool' => $pool];
}

/**
 * The folders at the top of a share, so Kopia can be told to leave one out with
 * a click. Only disks and pools that are awake are looked at (the others are
 * named in top_asleep); a share with very many (one folder per film) gets none.
 */
function backupShareTop(array $share, array $asleep): array
{
    $name = (string) ($share['name'] ?? '');
    $dirs = [];
    $sleeping = [];
    $many = false;
    if ($name === '' || empty($share['exists']) || str_contains($name, '/')) {
        return ['top' => [], 'top_asleep' => [], 'top_many' => false];
    }
    foreach (array_filter(array_map('trim', explode(',', (string) ($share['locations'] ?? '')))) as $base) {
        if (!preg_match('/^[A-Za-z0-9_.-]+$/', $base)) {
            continue;
        }
        if (baseAsleep($base, $asleep)) {
            $sleeping[] = $base;
            continue;
        }
        $names = @scandir("/mnt/$base/$name") ?: [];
        if (count($names) > 302) {
            $many = true;
            continue;
        }
        foreach ($names as $n) {
            if ($n[0] !== '.' && !storeroomName($n) && is_dir("/mnt/$base/$name/$n")) {        // the storeroom (hidden now, issue #7) is no folder of the share's
                $dirs[$n] = true;
            }
        }
    }
    $dirs = array_keys($dirs);
    if (count($dirs) > 60) {
        $many = true;
    }
    natcasesort($dirs);
    return ['top' => $many ? [] : array_values($dirs), 'top_asleep' => $sleeping, 'top_many' => $many];
}

/**
 * Applies the user's decisions: settings.ini keys as in the plan's P. Only
 * keys the plan knows (or per-share/-database keys of things it listed) get
 * through; setup.sh validates the values again before it writes.
 */
function backupSetupApply(mixed $decisions, mixed $planTime = null, mixed $placeLocal = null, mixed $dropped = null, mixed $answered = null): array
{
    $dir = ($GLOBALS['backupReady'] ?? 'backupCheckReady')();
    $data = BACKUP_DATA_DIR;
    $plan = readJson("$data/state/setup-plan.json");
    if (!$plan || !is_array($decisions) || !$decisions || array_is_list($decisions) || count($decisions) > 5000) {
        throw new Problem('setup_bad_decisions', ['detail' => $plan ? 'decisions' : 'no plan']);
    }
    // decisions made on a plan older than settings.ini would put back what was set since (another tab, a terminal)
    if (backupSetupPlanOld(is_int($planTime) ? $planTime : (int) ($plan['time'] ?? 0), "$data/settings.ini")) {
        throw new Problem('setup_plan_old');
    }
    $shares = array_column($plan['shares'] ?? [], 'name');
    $dbs = array_column(array_filter($plan['databases'] ?? [], fn ($d) => !empty($d['dumpable'])), 'container');
    $ncs = array_merge(...array_map(fn ($n) => $n['members'] ?? [], $plan['nextcloud'] ?? []) ?: [[]]);
    $vms = array_column($plan['vms'] ?? [], 'name');
    $partners = array_values(array_filter(array_column(array_filter($plan['partners'] ?? [], 'is_array'), 'id'), fn ($id) => is_string($id) && preg_match('/^[0-9a-f]{8}$/D', $id)));
    // apps as the office groups them: a compose project, or a single container
    $apps = array_values(array_unique(array_map(fn ($c) => (string) (($c['project'] ?? '') !== '' ? $c['project'] : ($c['name'] ?? '')), $plan['containers'] ?? [])));
    $clean = [];
    foreach ($decisions as $key => $value) {
        $key = (string) $key;
        $ok = $key === '_retire_sources' || array_key_exists($key, $plan['P'] ?? [])
            || (preg_match('/^share\|(.+)\|([a-z_]+)$/D', $key, $m) && in_array($m[1], $shares, true) && in_array($m[2], BACKUP_SETUP_KEYS, true))
            || (preg_match('/^dump\|(.+)\|type$/D', $key, $m) && in_array($m[1], $dbs, true))
            || (preg_match('/^nextcloud\|(.+)\|preexisting_maintenance$/D', $key, $m) && in_array($m[1], $ncs, true))
            || (preg_match('/^vm\|(.+)\|(mode|prepare|retention)$/D', $key, $m) && in_array($m[1], $vms, true))
            || (preg_match('/^vm\|(.+)\|([a-z_]+)$/D', $key, $m) && in_array($m[1], $vms, true) && in_array($m[2], BACKUP_ITEM_KEYS, true))
            || (preg_match('/^app\|(.+)\|([a-z_]+)$/D', $key, $m) && in_array($m[1], $apps, true) && in_array($m[2], BACKUP_ITEM_KEYS, true))
            // engine 2.27: the partners a unit goes to - a list of the plan's partners only
            // 2.45: an app's own folder dataset too
            || ((preg_match('/^(share|vm|app)\|(.+)\|partner$/D', $key, $m) && in_array($m[2], $m[1] === 'share' ? $shares : ($m[1] === 'vm' ? $vms : $apps), true)
                 || $key === 'general|partner_place')
                && is_array($value) && !array_diff($value, $partners));
        // engine 2.28: sleeping pools - woken for the snapshot, or left out that night
        if ($key === 'general|asleep_pools' && !in_array($value, ['wake', 'skip'], true)) {
            $ok = false;
        }
        // engine 2.31: the default for new things - my proposals, local only, local + Kopia; 2.42 local + partner, both
        if ($key === 'general|preset_new' && !in_array($value, ['auto', 'local', 'kopia', 'partner', 'kopia_partner'], true)) {
            $ok = false;
        }
        $plain = fn ($v) => is_string($v) && strlen($v) <= 500 && !preg_match('/[\x00-\x1f]/', $v);
        $valid = $plain($value) || (is_array($value) && array_is_list($value) && count($value) <= 1000 && !in_array(false, array_map($plain, $value), true));
        if (!$ok || !$valid) {
            throw new Problem('setup_bad_decisions', ['detail' => $key]);
        }
        $clean[$key] = $value;
    }
    // engine 2.50: what goes to a partner keeps at least one local snapshot (said here before the engine refuses it)
    if (($unit = backupZeroPartner($clean)) !== null) {
        throw new Problem('setup_zero_partner', ['name' => $unit]);
    }
    // 2.0.4: setup.sh writes the apps, dumps, Nextclouds and the VMs' own Kopia sources from the decisions alone - what is set
    // up, still there and not among them would leave settings.ini without a word (2026-12-23: 31 sources gone at one decision)
    if ($left = backupSetupMissing(backupReadSettings("$data/settings.ini"), (array) ($plan['P'] ?? []), $clean, $dropped)) {
        $names = implode(', ', array_slice($left, 0, 12)) . (count($left) > 12 ? ' … (+' . (count($left) - 12) . ')' : '');
        if ($dropped === null) {
            // sent by a page of 2.0.3 and before (it knows no `dropped`), open since before the update: «the page is out of date,
            // reload it» - in a word that page has, a new key would only be «Error «setup_incomplete»» there
            throw new Problem('stale_page', ['names' => $names]);
        }
        throw new Problem('setup_incomplete', ['names' => $names]);
    }
    $file = "$data/state/setup-decisions.json";
    writeAtomic($file, jsonEncode($clean), 0600, 0, 0);
    @unlink(backupPlaceLocalFile());
    if (is_array($placeLocal)) {
        backupPlaceLocalAsk(array_diff(array_intersect($partners, $placeLocal), (array) ($clean['general|partner_place'] ?? [])), backupAnsweredOk($answered));
    }
    $test = $GLOBALS['backupLaunchTest'] ?? null;          // the tests' word: nothing is started
    ($test ?? 'backupLaunch')(["$dir/setup.sh", "--apply=$file"], ['UB_SIZE_TIMEOUT' => 0]);
    logLine('Backup: setup.sh --apply started via at (' . count($clean) . ' decisions)');
    return ['ok' => true, 'started' => $test !== null || backupSetupWait(), 'state' => backupScan()];
}

/** What setup.sh --apply takes from the decisions alone (decisions_load()): settings.ini's lines of these keys are dropped first */
const BACKUP_SETUP_WHOLE = '/^(?:(?:dump|nextcloud|app)\|.+\|[a-z_]+|vm\|.+\|(?:kopia|folder|kopia_retention|kopia_ignore))$/D';

/**
 * The units settings.ini has lines for that these decisions would take out unsaid: a line of BACKUP_SETUP_WHOLE, its unit
 * still there (the last look, `P`, carries the line on - a gone app's or container's it doesn't), neither among the decisions
 * nor among `dropped`, the lines whoever sends them takes out on purpose (the page: an app set lower, its dialog lists them).
 * Everything else of settings.ini stays as it is when no decision names it.
 *
 * @param array<string, array<string, list<string>>> $settings backupReadSettings()
 * @param array<string, mixed> $p the last look's proposals
 * @param array<string, mixed> $decisions
 * @return list<string> the units' names, each once
 */
function backupSetupMissing(array $settings, array $p, array $decisions, mixed $dropped = null): array
{
    $meant = is_array($dropped) ? array_flip(array_filter($dropped, 'is_string')) : [];
    $left = [];
    foreach ($settings as $section => $lines) {
        foreach ($lines as $key => $values) {
            $k = "$section|$key";
            if (preg_match(BACKUP_SETUP_WHOLE, $k) && array_filter($values, fn ($v) => trim((string) $v) !== '')
                && array_key_exists($k, $p) && !array_key_exists($k, $decisions) && !isset($meant[$k])) {
                $left[explode('|', (string) $section, 2)[1]] = true;
            }
        }
    }
    return array_map('strval', array_keys($left));
}

/**
 * Engine 2.50 (review 2026-10-15, R3-8): «0 0 0» local snapshots only for what goes to no partner office — a partner gets
 * only what changed since the snapshot both sides still have, and with none kept everything would go over in full every
 * time. The same rule as the engine's cfg_validate (unit_retention): a VM's own retention, else its share's (an app's
 * first folder's, the backup place's), else [zfs] retention (default «7 4 6»). The name of the first such unit, else null.
 *
 * @param array<string, mixed> $d settings.ini keys as the setup's decisions carry them
 */
function backupZeroPartner(array $d): ?string
{
    $str = fn (string $k): string => is_string($d[$k] ?? null) ? trim($d[$k]) : '';
    $ret = function (string $share) use ($str): string {
        $own = $share !== '' ? $str("share|$share|retention") : '';
        return $own !== '' ? $own : ($str('zfs|retention') !== '' ? $str('zfs|retention') : '7 4 6');
    };
    foreach ($d as $key => $value) {
        if (!is_array($value) || !preg_grep('/^[0-9a-f]{8}$/D', array_filter($value, 'is_string'))) {
            continue;
        }
        if ($key === 'general|partner_place') {
            [$name, $r] = [$str('general|dumps_share'), $ret($str('general|dumps_share'))];
        } elseif (preg_match('/^share\|(.+)\|partner$/D', (string) $key, $m)) {
            [$name, $r] = [$m[1], $ret($m[1])];
        } elseif (preg_match('/^vm\|(.+)\|partner$/D', (string) $key, $m)) {
            [$name, $r] = [$m[1], $str("vm|{$m[1]}|retention") !== '' ? $str("vm|{$m[1]}|retention") : $ret('')];
        } elseif (preg_match('/^app\|(.+)\|partner$/D', (string) $key, $m)) {
            $folders = $d["app|{$m[1]}|folder"] ?? [];
            $first = is_array($folders) ? (string) (array_values(array_filter($folders, 'is_string'))[0] ?? '') : (is_string($folders) ? $folders : '');
            [$name, $r] = [$m[1], $ret(explode('/', $first)[0])];
        } else {
            continue;
        }
        if (preg_match('/^(\d+) (\d+) (\d+)$/D', $r, $n) && (int) $n[1] + (int) $n[2] + (int) $n[3] === 0) {
            return $name;
        }
    }
    return null;
}

/**
 * Is the plan the page decided on older than settings.ini? (2026-10-08 on a large server: its «skip» for sleeping pools
 * went back to «wake» at an Apply that never listed it.) The page sends every key of its plan's draft, and its dialog
 * compares with that plan's picture of settings.ini (`O`): made before settings.ini was last written - another tab
 * applied meanwhile, the same tab right after its own Apply, a terminal setup, a hand edit - it would put back what was
 * set since, unseen. Then refused (`setup_plan_old`), the page looks again and keeps the user's choices. The page's own
 * plan time counts (`plan_time`; the plan on disk may be newer than the page's), else the plan on disk's.
 * No settings.ini (a first setup, after --forget): never old.
 */
function backupSetupPlanOld(int $planTime, string $settings): bool
{
    clearstatcache(true, $settings);
    $written = is_file($settings) ? (int) @filemtime($settings) : 0;
    return $written > 0 && $planTime < $written;
}

/**
 * Starts the setup anew: setup.sh --forget puts settings.ini, the decisions and
 * the last plan aside (state/reset-<time>/). Nothing backed up is touched.
 */
function backupSetupForget(): array
{
    $dir = backupCheckReady();
    backupLaunch(["$dir/setup.sh", '--forget', '--yes']);
    // the declined proposals are decisions of this assistant too: put aside as well, else they'd go on holding (one kept back)
    if (is_file(backupDeclineFile())) {
        @rename(backupDeclineFile(), dirname(backupDeclineFile()) . '/declined-reset.json');
    }
    logLine('Backup: setup.sh --forget started via at');
    return ['ok' => true, 'started' => backupSetupWait(), 'state' => backupScan()];
}

// ===================================================================== old Kopia sources (setup.sh --orphans, engine 2.51)

const BACKUP_ORPHANS_ENGINE = '2.51';
const BACKUP_ORPHANS_FILE = 'kopia-orphans.json';
const BACKUP_ORPHANS_CHOSEN = 'kopia-orphans-chosen.json';

/**
 * The engine's list of the office's own Kopia sources whose share, app or VM is gone or (engine 2.59) no longer goes
 * offsite (state/kopia-orphans.json) — only entries in exactly its shape; `running` only while its pid lives and the
 * engine's lock is held (else a run killed hard: failed). Null before the first look.
 *
 * @return ?array{mode: string, result: string, code: string, running: bool, started: int, finished: int, identity: string,
 *                sources: list<array{source: string, path: string, kind: string, name: string, snapshots: int, bytes: int, newest: string, why: string}>,
 *                deleted: list<string>, failed: list<string>, refused: list<string>}
 */
function backupOrphans(): ?array
{
    $data = BACKUP_DATA_DIR;
    $j = readJson("$data/state/" . BACKUP_ORPHANS_FILE);
    if (!is_array($j) || ($j['v'] ?? null) !== 1) {
        return null;
    }
    $result = in_array($j['result'] ?? '', ['running', 'ok', 'failed', 'busy'], true) ? $j['result'] : 'failed';
    $running = $result === 'running' && posix_kill((int) ($j['pid'] ?? 0), 0) && flockHeld("$data/state/lock");
    if ($result === 'running' && !$running) {
        $result = 'failed';
    }
    $str = fn ($v) => is_string($v) && $v !== '' && strlen($v) <= 1000 && !preg_match('/[\x00-\x1f]/', $v);
    $strs = fn ($l) => is_array($l) ? array_values(array_filter($l, $str)) : [];
    $sources = [];
    foreach (is_array($j['sources'] ?? null) ? $j['sources'] : [] as $x) {
        // engine 2.59: why gone | not_offsite (the unit is there, only its older snapshots lie in Kopia); an older engine
        // lists only gone ones and writes no why; the flash is only ever not_offsite
        $why = is_array($x) && array_key_exists('why', $x) ? $x['why'] : 'gone';
        if (is_array($x) && $str($x['source'] ?? null) && $str($x['path'] ?? null) && in_array($x['kind'] ?? '', ['share', 'app', 'vm', 'flash'], true)
            && $str($x['name'] ?? null) && is_int($x['snapshots'] ?? null) && is_int($x['bytes'] ?? null) && is_string($x['newest'] ?? null)
            && in_array($why, ['gone', 'not_offsite'], true) && !($x['kind'] === 'flash' && $why !== 'not_offsite')) {
            $sources[] = ['source' => $x['source'], 'path' => $x['path'], 'kind' => $x['kind'], 'name' => $x['name'],
                'snapshots' => $x['snapshots'], 'bytes' => $x['bytes'], 'newest' => $x['newest'], 'why' => $why];
        }
    }
    return [
        'mode' => ($j['mode'] ?? '') === 'delete' ? 'delete' : 'list',
        'result' => $result,
        'code' => is_string($j['code'] ?? null) ? preg_replace('/[^a-z_]/', '', $j['code']) : '',
        'running' => $running,
        'started' => (int) ($j['started'] ?? 0),
        'finished' => (int) ($j['finished'] ?? 0),
        'identity' => is_string($j['identity'] ?? null) ? $j['identity'] : '',
        'sources' => $sources,
        'deleted' => $strs($j['deleted'] ?? null),
        'failed' => $strs($j['failed'] ?? null),
        'refused' => $strs($j['refused'] ?? null),
    ];
}

/** The engine's setup.sh, refused while anything holds its lock (a backup run, a setup, a restore) or too old for --orphans */
function backupOrphansReady(): string
{
    $dir = backupCheckReady();
    if (version_compare((string) (backupAbout($dir)['version'] ?? '0'), BACKUP_ORPHANS_ENGINE, '<')) {
        throw new Problem('backup_too_old', ['version' => backupAbout($dir)['version'] ?? '?']);
    }
    return $dir;
}

/** Asks the engine which old sources of the office's are in the Kopia repository — writes nothing but its list */
function backupOrphansLook(): array
{
    $dir = backupOrphansReady();
    backupLaunch(["$dir/setup.sh", '--orphans']);
    logLine('Backup: setup.sh --orphans started via at (old Kopia sources)');
    return ['ok' => true, 'started' => backupOrphansWait(), 'orphans' => backupOrphans()];
}

/**
 * The ticked sources, when every one is in the list the page showed (`listed`: that list's start) — else orphans_stale.
 * idList() gives a plain list (until 1.65.12 its keys were read: 0, 1 … never offered, so every delete was refused).
 *
 * @param list<string> $ids
 * @return list<string>
 */
function backupOrphansChosen(array $ids, string $listed): array
{
    $o = backupOrphans();
    if ($o === null || $o['mode'] !== 'list' || $o['result'] !== 'ok' || (string) $o['started'] !== $listed) {
        throw new Problem('orphans_stale');
    }
    $chosen = array_values(array_unique(array_map('strval', $ids)));
    if (!$chosen || array_diff($chosen, array_column($o['sources'], 'source'))) {
        throw new Problem('orphans_stale');
    }
    return $chosen;
}

/**
 * Deletes the old sources the user ticked — every one of them must be in the list the page showed (`listed`: that list's
 * start, so a list made anew meanwhile is refused) and the engine lists anew and deletes only what it offers right then.
 * For good: all their snapshots in the Kopia repository.
 *
 * @param list<string> $ids the sources (user@host:path), as idList() gives them
 */
function backupOrphansDelete(array $ids, string $listed): array
{
    $dir = backupOrphansReady();
    $data = BACKUP_DATA_DIR;
    $chosen = backupOrphansChosen($ids, $listed);
    writeAtomic("$data/state/" . BACKUP_ORPHANS_CHOSEN, jsonEncode(array_values($chosen)), 0600, 0, 0);
    backupLaunch(["$dir/setup.sh", "--orphans-delete=$data/state/" . BACKUP_ORPHANS_CHOSEN]);
    logLine('Backup: setup.sh --orphans-delete started via at — deleting in the Kopia repository: ' . implode(', ', $chosen));
    return ['ok' => true, 'started' => backupOrphansWait(), 'orphans' => backupOrphans()];
}

/** Until setup.sh's list or deletion reports that it runs (a moment), or gives up */
function backupOrphansWait(): bool
{
    $data = BACKUP_DATA_DIR;
    $before = time() - 1;
    for ($i = 0; $i < 40; $i++) {
        usleep(250000);
        clearstatcache();
        $j = readJson("$data/state/" . BACKUP_ORPHANS_FILE);
        if ((int) ($j['started'] ?? 0) >= $before) {
            return true;
        }
    }
    return false;
}

/** Until setup.sh reports that it runs (a moment), or gives up */
function backupSetupWait(): bool
{
    $data = BACKUP_DATA_DIR;
    $before = time() - 1;
    for ($i = 0; $i < 40; $i++) {
        usleep(250000);
        clearstatcache();
        $s = readJson("$data/state/setup-status.json");
        if ((int) ($s['started'] ?? 0) >= $before) {
            return true;
        }
    }
    return false;
}
