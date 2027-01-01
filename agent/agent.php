#!/usr/bin/php
<?php
declare(strict_types=1);

/*
 * Unraid Secretary Office — agent
 *
 * The web UI only shows things; this agent does the work on the host (zfs,
 * btrfs, docker, Unraid's configuration). It runs on the PHP that ships with
 * Unraid, as a service of the plugin (see src/place.php): scripts/agent.sh
 * starts it (at install, boot and array start, through a small supervisor
 * that restarts it if it dies) and stops it when the array stops.
 *
 * Every secretary ("desk") is one file in agent/desks/. It registers the
 * actions it handles (see desk() in lib/util.php); the agent loads them all.
 *
 * Connection: a mailbox folder in the data directory. The web UI drops
 * <id>.request there, the agent picks it up within ~150 ms and writes
 * <id>.response next to it. Deliberately no unix socket: a bound socket keeps
 * the pool busy and Unraid could not stop the array any more.
 *
 *   php agent.php run       run in the foreground (what agent.sh does)
 *   php agent.php nightshift   the night watchman's night shift while the array is stopped (agent.sh nightshift):
 *                           RAM and flash only, never the data folder (watchmanNightRound() in desks/watchman.php)
 *   php agent.php status    is an agent running?
 *   php agent.php job snapshot-plans   run the snapshot schedules that are due (the plugin's cron file, via scripts/job.sh)
 *   php agent.php job <name> [args]    a job a desk registers ('jobs' in desk()), e.g. embycache, gather
 *   php agent.php ramjob <name> [args] a job a desk registers to run WITHOUT the data folder, whatever the array does
 *                           ('ram_jobs' in desk(), lib/ramjob.php): RAM and flash only, nothing under /mnt
 *
 * When one of its files changes, the running agent lints the new code and
 * restarts itself in place.
 *
 * Environment (tests only):
 *   OFFICE_DATA_DIR            another data folder than the plugin's DATA_DIR
 *   OFFICE_RUN_DIR             another folder in RAM than the office's (RUN_DIR, see officeRunDir())
 */

require dirname(__DIR__) . '/src/place.php';
require_once dirname(__DIR__) . '/src/words.php';     // Unraid's own words in the texts (shared with the web side)

const AGENT_VERSION = '2.1.3';
define('RUN_DIR', officeRunDir());          // RAM, root only (0700); the web side's officeRunDir()
const PID_FILE      = RUN_DIR . '/agent.pid';
const AGENT_HEARTBEAT = RUN_DIR . '/agent.json';     // who is at work; its mtime is the pulse (writeInfo(), agentPulse())
const DOORBELL      = RUN_DIR . '/doorbell';   // a FIFO the web side rings after dropping a request (doorbellOpen(), agentNap())
const TICK_US       = 150000;
const AGENT_NAP_MAX = 20;       // seconds a nap lasts at most (the heartbeat's beat): no deadline ever sleeps the agent longer
const LOG_MAX       = 512 * 1024;
const FILE_UID      = 99;    // nobody:users, like everything else in appdata
const FILE_GID      = 100;
const WEB_UID       = 0;     // the web server's user: Unraid's php-fpm runs as root
// The array runs: Started — and Unraid's «Started, formatting/clearing» (fsState Formatting, Clearing: a new disk is
// formatted or cleared for hours while the array runs). One definition with scripts/agent.sh (ARRAY_RUNNING,
// array_started — which starts the agent or the night shift) and the backup engine (lib/common.sh array_stopping():
// only Stopping and Stopped end a run); tests/run.php compares them.
const ARRAY_RUNNING = ['Started', 'Formatting', 'Clearing'];

define('OFFICE_DIR', dirname(__DIR__));
// the web files (desks/<id>/desk.json, lang/ …) lie at the top of the plugin's folder; the tests set the repository's public/
defined('OFFICE_WEB') || define('OFFICE_WEB', OFFICE_DIR);
// the night shift keeps nothing under /mnt: its log lies in RAM next to its book
define('NIGHT_MODE', PHP_SAPI === 'cli' && !defined('AGENT_LIBRARY_ONLY') && ($argv[1] ?? '') === 'nightshift');
// A job without the data folder (`ramjob <name>`, lib/ramjob.php): its name, '' in every other process. It may run while
// the array runs, stops or is stopped and must never open anything there — its data folder is OFFICE_NO_DATA, a place
// that can never be (nothing is read, made or written under /dev/null), its log lies in RAM. The tests name the mode
// themselves (AGENT_RAM_JOB) before they load this file.
require __DIR__ . '/lib/ramjob.php';
define('RAM_JOB', defined('AGENT_RAM_JOB') ? (string) AGENT_RAM_JOB
    : (PHP_SAPI === 'cli' && !defined('AGENT_LIBRARY_ONLY') && ($argv[1] ?? '') === 'ramjob' && preg_match(RAMJOB_NAME_RE, (string) ($argv[2] ?? '')) ? (string) $argv[2] : ''));
// The data folder as the user set it (DATA_DIR in the plugin's .cfg, usually /mnt/user/appdata/…): what the user
// sees and what other programs get (the backup engine's UB_DATA, Ms. Dustdevil's «Where is what»). The agent itself
// reads and writes DATA_DIR: the same folder, on its pool directly when it lies in an exclusive share
// (officeUnraidPath() — past shfs; decided at every start = every array start, looked at again every minute,
// dataWayLook()). The night shift never looks under /mnt.
define('DATA_DIR_USER', rtrim(getenv('OFFICE_DATA_DIR') ?: officePluginDataDir(), '/'));
define('DATA_DIR', RAM_JOB !== '' ? OFFICE_NO_DATA : (NIGHT_MODE ? DATA_DIR_USER : officeUnraidPath(DATA_DIR_USER)));
define('MAILBOX', DATA_DIR . '/mailbox');
define('OFFICE_PRIVATE', DATA_DIR . '/office');
define('AGENT_INFO', DATA_DIR . '/agent.json');
define('AGENT_LOG', NIGHT_MODE ? RUN_DIR . '/nightshift/nightshift.log' : (RAM_JOB !== '' ? ramLogFile(RAM_JOB) : DATA_DIR . '/agent.log'));

require __DIR__ . '/lib/util.php';
require __DIR__ . '/lib/mounts.php';
require __DIR__ . '/lib/skipplaces.php';    // «leave these places out»: the user's list and its one rule (officeSkipWhy())
require __DIR__ . '/lib/backupscript.php';
require __DIR__ . '/lib/house.php';
require __DIR__ . '/lib/dockerdisk.php';    // what Docker says its data takes: the one place that asks its system/df
require __DIR__ . '/lib/notifycenter.php';     // the Team Lead's notification centre: the gate in front of officeNotify()
require __DIR__ . '/lib/snapshotplans.php';
require __DIR__ . '/lib/officeupdate.php';
require __DIR__ . '/lib/metrics.php';
require __DIR__ . '/lib/migrate.php';
require __DIR__ . '/lib/report.php';
require __DIR__ . '/lib/targetdisk.php';   // a backup target's USB disk: its mount, its marker, the guards (engine 2.88)
require __DIR__ . '/lib/targetkopia.php';  // a backup target's Kopia repository: its config file, its own cache, the shared lock of readers
require __DIR__ . '/lib/kopiakeys.php';     // Kopia's own keys on their way off this server unencrypted (Mr. Backupsy, the Night Watchman)
require __DIR__ . '/lib/supporter.php';     // the key a tip made, asked of the support page (office.supporter_claim)
require __DIR__ . '/lib/jobs.php';          // what the office is doing right now, for the Dashboard tile (office.jobs)
require __DIR__ . '/lib/firsthome.php';       // a fresh server without appdata: the welcome's look and its «create»
require __DIR__ . '/lib/import.php';        // taking over an earlier install: the folder and file checks (Jack Emby, Ms. Moverelli)
require __DIR__ . '/lib/letgo.php';        // a desk let go: what it left cleared away (the Team Lead's tick, the migration step)
require __DIR__ . '/lib/missedruns.php';    // scheduled runs that did not start because the array wasn't started (job.sh's marks)
require __DIR__ . '/lib/holdsnothing.php';   // «holds nothing»: the self-check of what outlives the array's stop
require __DIR__ . '/lib/rundir.php';        // the RAM folder: a real folder, nothing left behind, within its budget (/run is shared)
require __DIR__ . '/lib/leftovers.php';     // what an interrupted move can leave in a share: swept by the .plg's remove and a mover's let-go
// require_once: a desk's parts (watchman-rules.php …) are require_once'd by its main file too, and glob's order follows
// the locale's collation — Unraid's ignores '-' and '.', so watchman.php may come before watchman-rules.php; a plain
// require then declared its functions twice (1.96 on test4). OFFICE_TEST_DESK_ORDER=reverse: the tests' check of exactly that.
$deskFiles = glob(__DIR__ . '/desks/*.php') ?: [];
foreach (getenv('OFFICE_TEST_DESK_ORDER') === 'reverse' ? array_reverse($deskFiles) : $deskFiles as $deskFile) {
    require_once $deskFile;
}
unset($deskFiles);

$GLOBALS['started'] = time();

// ===================================================================== commands

function main(array $argv): int
{
    switch ($argv[1] ?? 'run') {
        case 'run':
            return serve();
        case 'job':
            // jobs the host runs on its own (the plugin's cron file, atd), e.g. Ms. Snapshotini's schedules
            if (($argv[2] ?? '') === 'snapshot-plans' && is_dir(DATA_DIR)) {
                return snapPlansRunDue();
            }
            // the .plg's remove: what an interrupted move of the office's left in a share (lib/leftovers.php); 3: no data folder
            if (($argv[2] ?? '') === 'remove-leftovers') {
                return is_dir(DATA_DIR) ? officeRemoveLeftoversJob() : 3;
            }
            // Jack Streamer's or Ms. Moverelli's let-go: the same sweep of their shares (officeLeftoversLetGo())
            if (($argv[2] ?? '') === 'letgo-leftovers') {
                return is_dir(DATA_DIR) ? officeLetGoLeftoversJob((string) ($argv[3] ?? ''), (string) ($argv[4] ?? '')) : 3;
            }
            if (($argv[2] ?? '') === 'report-diag-scrub') {
                return reportDiagScrubJob((string) ($argv[3] ?? ''));     // a report's diagnostics, right after Unraid's tool
            }
            foreach (desks() as $desk) {
                if (isset($desk['jobs'][$argv[2] ?? ''])) {
                    return is_dir(DATA_DIR) ? (int) $desk['jobs'][$argv[2]](array_slice($argv, 3)) : 0;
                }
            }
            fwrite(STDERR, "Usage: php agent.php job snapshot-plans|<a desk's job>\n");
            return 2;
        case 'ramjob':
            // a desk's job without the data folder (lib/ramjob.php): cwd /, RAM and flash only
            foreach (RAM_JOB !== '' ? desks() : [] as $desk) {
                if (isset($desk['ram_jobs'][RAM_JOB])) {
                    chdir('/');
                    umask(0077);
                    return (int) $desk['ram_jobs'][RAM_JOB](array_slice($argv, 3));
                }
            }
            fwrite(STDERR, "Usage: php agent.php ramjob <a desk's job that runs without the data folder>\n");
            return 2;
        case 'nightshift':
            return nightShift();
        case 'status':
            $pid = runningAgent();
            echo $pid ? "Agent is running (PID $pid).\n" : "Agent is not running.\n";
            return $pid ? 0 : 3;
    }
    fwrite(STDERR, "Usage: php agent.php run|nightshift|status|job <name>|ramjob <name>\n");
    return 2;
}

/**
 * The agent's PHP warnings, notices and deprecations (set_error_handler() in serve()): one line «PHP: <text> (<file>:<line>)»
 * in its log — what `@` silenced stays out (error_reporting() is lowered for that call). The same one at the same place
 * once an hour (a tick runs every 150 ms: a warning there would fill the log), then with how often it came meanwhile.
 * $log: the tests' own (else logLine()); $now likewise.
 */
function agentPhpError(int $no, string $text, string $file, int $line, ?callable $log = null, ?int $now = null): bool
{
    static $seen = [];
    if (!(error_reporting() & $no)) {
        return true;
    }
    $now ??= time();
    $key = "$no|$file|$line|$text";
    $was = $seen[$key] ?? null;
    if ($was !== null && $now - $was[0] < 3600) {
        $seen[$key][1]++;
        return true;
    }
    if (count($seen) > 200) {
        $seen = array_slice($seen, -100, null, true);     // bounded: the oldest go
    }
    $seen[$key] = [$now, 0];
    ($log ?? 'logLine')('PHP: ' . mb_substr($text, 0, 300) . ' (' . basename($file) . ":$line)" . ($was !== null && $was[1] > 0 ? " — {$was[1]} more within the hour before" : ''));
    return true;
}

function runningAgent(): ?int
{
    $pid = (int) @file_get_contents(PID_FILE);
    if ($pid <= 1 || !posix_kill($pid, 0)) {
        return null;
    }
    return str_contains((string) @file_get_contents("/proc/$pid/cmdline"), 'agent.php') ? $pid : null;
}

// ===================================================================== the night shift

/**
 * The night watchman's night shift (scripts/agent.sh nightshift): while the array isn't started — after an
 * array stop, and from boot until the first start — a round of his RAM and flash parts every WATCH_EVERY
 * (watchmanNightRound()). cwd /, nothing open under /mnt, its book and log in WATCH_NIGHT_DIR (RAM, 0700).
 * Ends when the array is started or the agent runs (never two of them: WATCH_NIGHT_LOCK), at SIGTERM
 * (agent.sh stops it before the agent starts), and at once without a mirror (he isn't hired, or had no
 * round yet): exit 0 — the supervisor in agent.sh doesn't start it again then.
 *
 * Other desks may have work of their own while the array isn't started (desk(…, ['night' => fn (): bool]), 2026-11-22:
 * the fan desk's control is looked after) — called every pass, RAM and flash only like everything here. A desk that
 * answers true keeps the night shift on: then it stays without the night watchman's mirror too (no rounds of his), and
 * ends once no desk asks any more.
 *
 * It looks at itself before its first round and every minute (lib/holdsnothing.php) and ends when it finds itself holding
 * something on the array or a pool — exit 0: the supervisor doesn't start it again.
 */
function nightShift(): int
{
    chdir('/');
    umask(0077);
    runDirEnsure();                 // never through a link elsewhere (lib/rundir.php); the agent says what it found
    @mkdir(WATCH_NIGHT_DIR, 0700, true);
    @chmod(WATCH_NIGHT_DIR, 0700);
    $lock = @fopen(WATCH_NIGHT_LOCK, 'c+');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
        fwrite(STDERR, "The night shift is on already.\n");
        return 0;
    }
    ftruncate($lock, 0);
    fwrite($lock, (string) getmypid());
    fflush($lock);
    $stop = false;
    pcntl_async_signals(true);
    foreach ([SIGTERM, SIGINT, SIGHUP] as $signal) {
        pcntl_signal($signal, function () use (&$stop) { $stop = true; });
    }
    @proc_nice(10);
    $why = null;
    $next = -INF;               // on agentClock(): a clock stepped back never skips his rounds for as long as it went back
    $rounds = 0;
    $GLOBALS['officeNotifySender'] = true;     // the night shift sends the Team Lead's summaries meanwhile (RAM only)
    $nextNotify = -INF;
    $zoneSeen = null;
    $watch = true;              // the night watchman's rounds: until he has no mirror
    $nextSelf = -INF;           // its look at itself: before its first round and every minute
    $noLook = false;
    while (!$stop) {
        clearstatcache();
        $agent = runningAgent();
        if ($agent !== null && $agent !== getmypid()) {
            $why = 'the agent is at work';
            break;
        }
        if (arrayRunning()) {
            $why = 'the array is started — the agent takes over';
            break;
        }
        // 2026-11-22: it is at work while the array stops and starts, and stays on longer since a desk can ask — it must
        // never be what keeps the array from stopping. Found holding something on the array or a pool (a working
        // directory, an open file, a mapped file, a mount namespace of its own — lib/holdsnothing.php): it says so and ends;
        // what it looked after has nets of its own. A look that can't be made ends nothing (it opens nothing there by
        // itself, and its end would help nobody): said once.
        if (agentClock() >= $nextSelf) {
            $nextSelf = agentClock() + 60;
            $held = officeHoldsNothing();
            if ($held !== null && ($held['why'] ?? '') !== 'no_look') {
                $why = 'it must never keep the array from stopping, and ' . officeHoldSay($held);
                break;
            }
            if ($held !== null && !$noLook) {
                $noLook = true;
                nightLog('The look at itself could not be made (' . officeHoldSay($held) . ') — it goes on');
            }
        }
        if (agentClock() >= $nextNotify) {
            $nextNotify = agentClock() + 60;
            if (($zone = agentZoneChanged($zoneSeen)) !== null) {      // the zone set anew meanwhile: his times in it
                nightLog("zone changed: $zone");
                date_default_timezone_set($zoneSeen);
            }
            try {
                officeNotifyNightTick();        // what waits for a summary goes when due (lib/notifycenter.php)
            } catch (Throwable $e) {
                nightLog('Notifications: ' . $e->getMessage());
            }
        }
        // the desks' own work while the array isn't started; one that answers true keeps the night shift on
        $wanted = [];
        foreach (desks() as $id => $desk) {
            if (isset($desk['night'])) {
                try {
                    if ($desk['night']() === true) {
                        $wanted[] = $id;
                    }
                } catch (Throwable $e) {
                    nightLog("$id: " . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
                }
            }
        }
        if (!$watch && !$wanted) {
            $why = 'nothing left to look after';
            break;
        }
        if ($watch && agentClock() >= $next) {
            $next = agentClock() + WATCH_EVERY;
            try {
                $r = watchmanNightRound(watchmanNightPaths());
                if ($r === null) {
                    if (!$wanted) {
                        $why = 'no mirror of his baseline (the night watchman isn\'t hired, or had no round yet) — no night shift';
                        break;
                    }
                    $watch = false;
                    nightLog('No mirror of the night watchman\'s baseline (he isn\'t hired, or had no round yet): no rounds of his — the night shift stays for ' . implode(', ', $wanted));
                    continue;
                }
                $rounds++;
                if ($r['begun'] ?? null) {
                    nightLog("Night shift begins (the night watchman's baseline from the mirror in " . ($r['begun']['from'] === 'ram' ? 'RAM' : 'the flash') . ')');
                }
                if ($r['added']) {
                    $kinds = array_count_values($r['added']);
                    nightLog(count($r['added']) . ' new in the night\'s book (' . implode(', ', array_map(fn ($k, $n) => "{$k}×{$n}", array_keys($kinds), $kinds)) . ')');
                }
                foreach ($r['told'] as $t) {
                    nightLog("Unraid's notifications " . ($t['sent'] ? 'told' : 'could not be told') . " about {$t['n']} × {$t['kind']}");
                }
            } catch (Throwable $e) {
                nightLog('Round failed: ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
            }
        }
        sleep(1);
    }
    nightLog('Night shift ends' . ($why !== null ? " ($why)" : '') . " after $rounds round" . ($rounds === 1 ? '' : 's'));
    flock($lock, LOCK_UN);
    fclose($lock);
    return 0;
}

/** Does the array run (ARRAY_RUNNING)? var.ini's fsState — another file for the tests */
function arrayRunning(string $varIni = '/var/local/emhttp/var.ini'): bool
{
    return in_array((string) (readCfg($varIni)['fsState'] ?? ''), ARRAY_RUNNING, true);
}

/** A line in the night shift's own log (RAM: WATCH_NIGHT_DIR/nightshift.log, the newest 256 KB) */
function nightLog(string $text): void
{
    $log = WATCH_NIGHT_DIR . '/nightshift.log';
    clearstatcache(true, $log);
    if (is_link($log)) {
        @unlink($log);
    }
    if (@filesize($log) > 256 * 1024) {
        @rename($log, "$log.1");
    }
    @file_put_contents($log, date('Y-m-d H:i:s') . '  ' . str_replace(["\r", "\n"], ['', ' | '], trim($text)) . "\n", FILE_APPEND);
}

// ===================================================================== service

function serve(): int
{
    chdir('/');     // keep nothing in the pool busy
    umask(0022);

    $GLOBALS['runDirSaid'] = runDirEnsure();      // a link a user made, or something else there (lib/rundir.php) — logged in setUp()
    @mkdir(RUN_DIR, 0700, true);
    $lock = fopen(PID_FILE, 'c+e');         // close-on-exec, and given up by work done apart: what the agent leaves behind never holds its lock
    $GLOBALS['runApartClose'] = [$lock];
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
        fwrite(STDERR, "Another agent is already running.\n");
        sleep(30);      // don't let a restart policy spin
        return 1;
    }
    ftruncate($lock, 0);
    fwrite($lock, (string) getmypid());
    fflush($lock);

    $stop = false;
    pcntl_async_signals(true);
    foreach ([SIGTERM, SIGINT, SIGHUP] as $signal) {
        pcntl_signal($signal, function () use (&$stop) { $stop = true; });
    }
    // Unraid's php.ini has error_reporting = 22517 (no warnings, notices or deprecations): the agent's «PHP:» lines
    // could never fire (QA 2026-10-08, finding 6). Everything is reported now — `@` still silences (PHP 8 lowers the
    // level for the call), and the same warning at the same place goes into the log once an hour (agentPhpError())
    error_reporting(E_ALL);
    set_error_handler('agentPhpError');

    $code = codeStamp();
    $ready = false;
    $GLOBALS['officeNotifySender'] = true;     // the agent sends the Team Lead's summaries: notifications may wait for them
    // the rounds and naps run on agentClock() (monotonic): a clock stepped back (by hand, NTP, a scenario's aged files)
    // never freezes the agent for as long as it went back — the heartbeat itself still carries wall time
    $lastPulse = $lastLook = $lastCleanup = -INF;
    $bell = doorbellOpen();
    $nextTick = -INF;
    $zoneSeen = null;

    while (!$stop) {
        clearstatcache();
        if (!is_dir(DATA_DIR) && !makeDataDir()) {     // array stopped: wait until it is back
            $ready = false;
            // a fresh server without the share: the page's welcome (lib/firsthome.php), the user's click at once by
            // the doorbell
            // the user's click (lib/firsthome.php), then — for an exclusive share — at once on the pool, past shfs
            if (arrayRunning() && !empty(homeTick(DATA_DIR_USER)['answer']['made']) && officeUnraidPath(DATA_DIR_USER) !== DATA_DIR) {
                restartInPlace($lock, 'The share of the data folder is there now, reached ' . officeUnraidPath(DATA_DIR_USER));
            }
            agentNap($bell, agentClock() + HOME_LOOK_EVERY);
            if (arrayRunning() && ($way = dataWayLook()) !== null) {
                restartInPlace($lock, "The data folder is reached another way now ($way)");
            }
            continue;
        }
        if (!$ready) {
            setUp();
            $ready = true;
        }

        processMailbox();
        // the rest of the round as ever — 150 ms after the last one ended —, however often the doorbell wakes the
        // agent in between
        if (agentClock() < $nextTick) {
            agentNap($bell, $nextTick);
            continue;
        }
        foreach (desks() as $id => $desk) {
            if ($desk['tick']) {
                try {
                    ($desk['tick'])();
                } catch (Throwable $e) {
                    logLine("$id: " . $e->getMessage());
                }
            }
        }
        metricsTick();          // the office's numbers for Prometheus, once a minute (lib/metrics.php)

        $now = agentClock();
        if ($now - $lastPulse >= 20) {
            agentPulse();
            $lastPulse = $now;
        }
        if ($now - $lastCleanup >= 60) {
            cleanUpMailbox();
            runDirLook();               // the RAM folder's size and room, what gone processes left (lib/rundir.php)
            officeNotifyLangKeep();     // the office's language into RAM, for the night shift's notifications (lib/house.php)
            try {
                officeNotifyTick();     // the Team Lead's notification centre: settings to the senders, queue, summaries (lib/notifycenter.php)
            } catch (Throwable $e) {
                logLine('Notifications: ' . $e->getMessage());
            }
            $lastCleanup = $now;
            if (($way = dataWayLook()) !== null) {
                restartInPlace($lock, "The data folder is reached another way now ($way)");
            }
        }
        if ($now - $lastLook >= 3) {
            $lastLook = $now;
            // a zone set anew while the server runs: started anew in it — every time, «next run» and log line in one zone
            if (($zone = agentZoneChanged($zoneSeen)) !== null) {
                restartInPlace($lock, "zone changed: $zone");
            }
            try {
                hostAtRequeue();        // the office's jobs queued «now» while the clock was ahead (lib/house.php)
            } catch (Throwable $e) {
                logLine('Office: atd\'s queue: ' . $e->getMessage());
            }
            try {
                ramLogFold();           // what the jobs without the data folder said, into this log (lib/ramjob.php)
            } catch (Throwable $e) {
                logLine('Office: a RAM job\'s log could not be taken over: ' . $e->getMessage());
            }
            $new = codeStamp();
            if ($new !== $code) {
                $code = $new;
                if (codeIsValid()) {
                    restartInPlace($lock, 'Agent code changed');
                }
            }
        }
        $nextTick = agentClock() + TICK_US / 1e6;
        agentNap($bell, $nextTick);     // until the next round — or the doorbell, whichever comes first
    }

    logLine('Agent stopped');
    writeInfo(false);
    doorbellClose($bell);
    flock($lock, LOCK_UN);
    fclose($lock);
    @unlink(PID_FILE);
    return 0;
}

/**
 * The doorbell: a FIFO in RUN_DIR (RAM, root only), so a request in the mailbox is picked up at once instead of at
 * the agent's next round (on average 100 ms later: the agent napped 150 ms between rounds, the page looked for the
 * answer every 50 ms). The web side writes a byte after dropping a request (src/mailbox.php agentRing()); the agent
 * waits on it between its rounds with the round's time as the limit (agentNap()) — no ring, no doorbell: as before.
 * Made anew at every start: whatever lies there goes (an old doorbell — a FIFO keeps no bytes once nobody has it
 * open —, a file, a link), then mkfifo 0600 with umask 077. Opened for reading and writing (never waits for a writer,
 * never sees an end), non-blocking, unbuffered — and only when the open handle is exactly the FIFO just made (lstat,
 * then fstat: the same inode, the agent's own). Nothing in the pool: the array stop never waits for it.
 *
 * @return resource|null  null: no doorbell (logged) — the agent looks every 150 ms, the page waits that much longer
 */
function doorbellOpen()
{
    @mkdir(RUN_DIR, 0700, true);
    clearstatcache(true, DOORBELL);
    if (@lstat(DOORBELL) !== false && !@unlink(DOORBELL)) {
        logLine('The doorbell ' . DOORBELL . ' could not be made anew — requests wait for the next round (≤ 150 ms)');
        return null;
    }
    $old = umask(0077);
    $made = function_exists('posix_mkfifo') && @posix_mkfifo(DOORBELL, 0600);
    umask($old);
    clearstatcache(true, DOORBELL);
    $st = $made ? @lstat(DOORBELL) : false;
    $bell = $st && ($st['mode'] & 0170000) === 0010000 && $st['uid'] === posix_geteuid() ? @fopen(DOORBELL, 'r+') : false;
    $fs = $bell ? @fstat($bell) : false;
    if (!$fs || $fs['dev'] !== $st['dev'] || $fs['ino'] !== $st['ino'] || !stream_set_blocking($bell, false)) {
        if ($bell) {
            fclose($bell);
        }
        logLine('No doorbell at ' . DOORBELL . ' — requests wait for the next round (≤ 150 ms)');
        return null;
    }
    stream_set_read_buffer($bell, 0);
    return $bell;
}

/** At the stop: the doorbell goes (a page that rings now rings nobody — and nothing waits for an answer then) */
function doorbellClose($bell): void
{
    if (!is_resource($bell)) {
        return;
    }
    $fs = @fstat($bell);
    clearstatcache(true, DOORBELL);
    $st = @lstat(DOORBELL);
    fclose($bell);
    if ($fs && $st && $st['dev'] === $fs['dev'] && $st['ino'] === $fs['ino']) {
        @unlink(DOORBELL);              // only its own: never another agent's
    }
}

/**
 * The agent's clock for its rounds and naps: seconds on the monotonic clock (hrtime: since boot, never stepped). The wall
 * clock can jump — set back by hand or by NTP, or by the scenarios' aged files (40 days back for ~20 s, batch D F12):
 * a deadline on it then lay Δ ahead, and the agent napped Δ (no round, no heartbeat) until a request rang its doorbell.
 */
function agentClock(): float
{
    return hrtime(true) / 1e9;
}

/**
 * Waits until $until (agentClock()) or until the doorbell rings, whichever comes first; what rang is read away (the
 * bytes mean nothing but «look now»). A signal ends the wait too (the loop then looks at its stop flag). Without a
 * doorbell: a plain nap. Never longer than AGENT_NAP_MAX, whatever $until says. True when it rang.
 */
function agentNap($bell, float $until): bool
{
    $us = (int) max(0, min(AGENT_NAP_MAX, $until - agentClock()) * 1e6);
    if (!is_resource($bell)) {
        if ($us > 0) {
            usleep($us);
        }
        return false;
    }
    $read = [$bell];
    $w = $e = null;
    if (@stream_select($read, $w, $e, intdiv($us, 1000000), $us % 1000000) < 1) {
        return false;
    }
    for ($i = 0; $i < 16 && ($bytes = @fread($bell, 4096)) !== false && $bytes !== ''; $i++) {
    }
    return true;
}

/** Starts this agent anew in its own process (its pid stays): new code, or another way to its data folder */
function restartInPlace($lock, string $why): never
{
    logLine("$why — restarting");
    flock($lock, LOCK_UN);
    fclose($lock);
    pcntl_exec('/bin/sh', ['-c', 'exec "$@"' . closeInheritedFds(), 'sh', PHP_BINARY, __FILE__, 'run']);
    exit(1);
}

/**
 * Is the data folder reached another way than at the start? Exclusivity changes only with the array stopped, and
 * the agent starts anew at every array start — so normally never; but should an agent outlive an array stop (or the
 * share's link change under it), the way it decided at its start (DATA_DIR: on the pool past shfs, or through
 * /mnt/user) is looked at again every minute (one lstat and a readlink, officeUnraidPath()). Said only when seen
 * twice in a row (a minute apart), so a passing hiccup of shfs never restarts it: "<then> → <now>", else null.
 */
function dataWayLook(): ?string
{
    $now = officeUnraidPath(DATA_DIR_USER);
    if ($now === DATA_DIR) {
        $GLOBALS['dataWayOff'] = 0;
        return null;
    }
    $GLOBALS['dataWayOff'] = ($GLOBALS['dataWayOff'] ?? 0) + 1;
    return $GLOBALS['dataWayOff'] >= 2 ? DATA_DIR . ' → ' . $now : null;
}

/**
 * A fresh plugin: create the data folder once the array runs — but only in an
 * appdata that is there, never a new share on some disk.
 */
function makeDataDir(): bool
{
    if (!arrayRunning()) {
        return false;
    }
    $appdata = dirname(DATA_DIR, 2);         // <appdata>/UnraidSecretaryOffice/data
    // root's, both it and the folder above it (review 2026-10-15: a folder above of nobody's let anyone writing as nobody
    // put a data folder of their own in its place; setUp() keeps the office's own one root:root 0755); the files in it
    // stay nobody:users
    if (!is_dir($appdata) || !@mkdir(DATA_DIR, 0755, true)) {
        return false;
    }
    // the shares made on the user's click (lib/firsthome.php): said in the log, which only now has a place
    $made = readJson(officeHomeLookFile())['answer'] ?? null;
    foreach (is_array($made) && is_array($made['log'] ?? null) ? $made['log'] : [] as $line) {
        if (is_string($line)) {
            logLine($line);
        }
    }
    logLine('Created the data folder ' . DATA_DIR);
    @unlink(officeHomeLookFile());
    return true;
}

function setUp(): void
{
    // the office's own folder above the data folder: root's (owner 2026-10-15, lib/house.php)
    if (officeHomeIsOwn(DATA_DIR_USER) && ($said = officeHomeOwn(dirname(DATA_DIR))) !== null) {
        logLine('The office\'s folder: ' . $said);
    }
    dataDirTighten();
    mailboxEnsure();
    foreach (glob(MAILBOX . '/*') ?: [] as $old) {
        @unlink($old);
    }
    // the office's own files (who works here): only the web server may read them
    privateDirEnsure(OFFICE_PRIVATE, 0700, false);
    // the data folder's version (office.json) and what an update has to change in it — before anything reads state and
    // before writeInfo() puts this version into agent.json (which tells the version before) — lib/migrate.php
    officeMigrateStart();
    // schedules an older remove put aside: deleted, never back (lib/leftovers.php)
    officeCronBack();
    writeInfo(true);
    // up to 1.27 a PIN could guard changes (office/auth.json, left as it is): said once in the log
    $pinGone = 'The office has no PIN any more: Unraid\'s login guards it (office/auth.json is no longer read)';
    if (!empty(readJson(OFFICE_PRIVATE . '/auth.json')['pin_hash']) && !str_contains((string) @file_get_contents(AGENT_LOG), $pinGone)) {
        logLine($pinGone);
    }
    logLine('Agent started (v' . AGENT_VERSION . ', PID ' . getmypid() . ', desks: ' . implode(', ', array_keys(desks())) . ')');
    if (!empty($GLOBALS['runDirSaid'])) {
        logLine('Office: ' . $GLOBALS['runDirSaid']);
        $GLOBALS['runDirSaid'] = null;
    }
    officeMissedSay();      // scheduled runs that did not start while the array wasn't started (lib/missedruns.php)
    // what an agent before this one left in RAM (a crash, a restart in place keeps the pid: no job of this one runs yet)
    if ($gone = runDirSweep([])) {
        logLine('Office: removed from the RAM folder what the agent before left: ' . implode(', ', array_slice($gone, 0, 10)) . (count($gone) > 10 ? ' …' : ''));
    }
    runDirLook(true);
    // the private folder under /tmp: whatever an agent before left there is gone — not what a running drill still plays
    officeTmpEnsure(true, null, officeTmpInUse());
    metricsStart();         // its folder in /mnt/addons and a first write, before the caretaker's start tour looks
    foreach (desks() as $id => $desk) {
        if ($desk['start']) {
            try {
                ($desk['start'])();
            } catch (Throwable $e) {
                logLine("$id: start failed: " . $e->getMessage());
            }
        }
    }
}

/**
 * The data folder: nobody but its owner may create, rename or replace things
 * in it — the mailbox and the state files lie there, and the agent (root)
 * writes into it. Unraid's "New Permissions" or a copy can leave it open to
 * everyone; then group and others lose write access (the owner keeps his).
 */
function dataDirTighten(): void
{
    clearstatcache(true, DATA_DIR);
    $st = @lstat(DATA_DIR);
    if ($st && ($st['mode'] & 0170000) === 0040000 && ($st['mode'] & 0022) && @chmod(DATA_DIR, $st['mode'] & 07755)) {
        logLine(sprintf('The data folder was writable by group or others (%o): now %o', $st['mode'] & 07777, $st['mode'] & 07755));
    }
}

/**
 * Is $dir a real folder (no link) of the web server's user that others can't
 * get into? The mailbox and data/office must be.
 */
function privateDirOk(string $dir): bool
{
    clearstatcache(true, $dir);
    $st = @lstat($dir);
    return $st !== false && ($st['mode'] & 0170000) === 0040000 && $st['uid'] === WEB_UID && ($st['mode'] & 0007) === 0;
}

/**
 * Makes $dir a folder of the web server's user with $mode. Never through a
 * link: chown/chmod would change whatever it points to. A link where the
 * mailbox belongs is replaced by a folder ($replaceLink); at data/office it is
 * left alone and reported (staff.json may lie behind it).
 */
function privateDirEnsure(string $dir, int $mode, bool $replaceLink): bool
{
    clearstatcache(true, $dir);
    if (is_link($dir) || (file_exists($dir) && !is_dir($dir))) {
        if (!$replaceLink || !@unlink($dir)) {
            logLine("$dir is no folder of its own (a link?) — left alone, fix it by hand");
            return false;
        }
        logLine("$dir was no folder of its own (a link?) — replaced by a folder");
    }
    if (!is_dir($dir) && !@mkdir($dir, $mode)) {
        return false;
    }
    if (!is_link($dir)) {
        @lchown($dir, WEB_UID);
        @lchgrp($dir, WEB_UID);
        @chmod($dir, $mode);
    }
    return privateDirOk($dir);
}

function mailboxEnsure(): bool
{
    $ok = privateDirEnsure(MAILBOX, 0770, true);
    if (!$ok) {
        logLine('The mailbox ' . MAILBOX . ' is not the web server\'s own folder — requests are ignored until it is');
    }
    return $GLOBALS['mailboxOk'] = $ok;
}

/**
 * Who is at work — running, version, pid, start time, host, desks: in RAM (AGENT_HEARTBEAT; its mtime is the pulse,
 * agentPulse() — the page's green dot, the web side's agentInfo() and askAgent(), agent.sh's watch) and in the data
 * folder (AGENT_INFO, for whoever looks there), that one written only when its content changes: at the start and the
 * stop, never by the pulse — nothing of the agent lands on the pool every 20 s, an appdata pool of HDDs may sleep.
 */
function writeInfo(bool $running): void
{
    $info = jsonEncode([
        'running' => $running,
        'version' => AGENT_VERSION,
        'pid'     => getmypid(),
        'started' => $GLOBALS['started'],
        'host'    => hostname(),
        'desks'   => array_keys(desks()),
    ]);
    try {
        @mkdir(RUN_DIR, 0700, true);
        writeAtomic(AGENT_HEARTBEAT, $info, 0644, 0, 0);
    } catch (Throwable $e) {
        logLine('The heartbeat in RAM could not be written: ' . $e->getMessage());
    }
    clearstatcache(true, AGENT_INFO);
    if (is_dir(DATA_DIR) && @file_get_contents(AGENT_INFO, false, null, 0, 65536) !== $info) {
        try {
            writeAtomic(AGENT_INFO, $info);
        } catch (Throwable $e) {
            logLine('agent.json could not be written: ' . $e->getMessage());
        }
    }
}

/** The pulse, every 20 s: the heartbeat's mtime in RAM (a plain file only — never touched through a link; else written anew) */
function agentPulse(): void
{
    clearstatcache(true, AGENT_HEARTBEAT);
    $st = @lstat(AGENT_HEARTBEAT);
    if (!$st || ($st['mode'] & 0170000) !== 0100000 || !@touch(AGENT_HEARTBEAT)) {
        writeInfo(true);
    }
}

/**
 * All agent files (and src/place.php, src/words.php, shared with the web side; src/staff.php, whose merge the migration
 * step `staff-merged` uses), so any change triggers a restart
 */
function codeFiles(): array
{
    $files = array_merge(glob(__DIR__ . '/*.php') ?: [], glob(__DIR__ . '/lib/*.php') ?: [], glob(__DIR__ . '/desks/*.php') ?: [],
        [dirname(__DIR__) . '/src/place.php', dirname(__DIR__) . '/src/words.php', dirname(__DIR__) . '/src/staff.php',
        dirname(__DIR__) . '/src/supporter.php', dirname(__DIR__) . '/src/reportimage.php']);
    sort($files);
    return $files;
}

function codeStamp(): string
{
    $stamp = '';
    foreach (codeFiles() as $file) {
        clearstatcache(true, $file);
        $stamp .= $file . ':' . @filemtime($file) . ':' . @filesize($file) . ';';
    }
    return $stamp;
}

function codeIsValid(): bool
{
    foreach (codeFiles() as $file) {
        [$exit, , $err] = run([PHP_BINARY, '-l', $file], 30);
        if ($exit !== 0) {
            logLine('New agent code has errors, keeping the old one: ' . trim($err));
            return false;
        }
    }
    return true;
}

/**
 * PHP opens its script without close-on-exec, so a new image would inherit it.
 * Close everything from fd 3 on when restarting.
 */
function closeInheritedFds(): string
{
    $s = '';
    for ($fd = 3; $fd < 64; $fd++) {
        $s .= " $fd>&-";
    }
    return $s;
}

// ===================================================================== mailbox

function processMailbox(): void
{
    // only the web server's own folder (checked anew every time: a cheap lstat)
    if (!privateDirOk(MAILBOX)) {
        if ($GLOBALS['mailboxOk'] ?? true) {
            mailboxEnsure();
        }
        return;
    }
    $GLOBALS['mailboxOk'] = true;
    $names = @scandir(MAILBOX);
    if (!$names) {
        return;
    }
    $requests = [];
    foreach ($names as $name) {
        if (preg_match('/^([a-f0-9]{32})\.request$/', $name, $m)) {
            $requests[$m[1]] = (int) @filemtime(MAILBOX . "/$name");
        }
    }
    asort($requests);
    foreach (array_keys($requests) as $id) {
        $path = MAILBOX . "/$id.request";
        // a plain file the web server (or root) wrote — no link, nobody else's
        $st = @lstat($path);
        if (!$st || ($st['mode'] & 0170000) !== 0100000 || !in_array($st['uid'], [0, WEB_UID], true)) {
            @unlink($path);
            logLine("Mailbox: ignored $id.request (not a plain file of the web server)");
            continue;
        }
        $raw = @file_get_contents($path, false, null, 0, 1 << 20);
        @unlink($path);
        if ($raw === false) {
            continue;
        }
        $response = handle($raw);
        try {
            writeAtomic(MAILBOX . "/$id.response", jsonEncode($response), 0640, WEB_UID, WEB_UID);
        } catch (Throwable $e) {
            logLine('Could not deliver a response: ' . $e->getMessage());
        }
    }
}

function handle(string $raw): array
{
    try {
        $request = json_decode($raw, true, 16);
        if (!is_array($request) || !is_string($request['action'] ?? null)) {
            throw new Problem('bad_request');
        }
        [$deskId, $action] = explode('.', $request['action'], 2) + [1 => ''];
        if ($deskId === 'office' && $action === 'ping') {
            return ['ok' => true, 'version' => AGENT_VERSION, 'host' => hostname()];
        }
        // the office's own actions the agent answers (lib/report.php: «Report a problem or a wish…»)
        $handler = $deskId === 'office' ? (officeAgentActions()[$action] ?? null) : (desks()[$deskId]['actions'][$action] ?? null);
        if (!$handler) {
            throw new Problem('unknown_action', ['action' => $request['action']]);
        }
        if ($deskId !== 'office' && !agentDeskMayAct($deskId, $action)) {
            throw new Problem('not_hired', ['desk' => $deskId]);
        }
        return houseDockerForPage(fn () => $handler($request));     // a page's request: a silent Docker may be looked at again (lib/house.php)
    } catch (Problem $p) {
        return ['ok' => false, 'error' => $p->toArray()];
    } catch (Throwable $e) {
        logLine('Error: ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
        return ['ok' => false, 'error' => ['key' => 'internal', 'params' => ['detail' => $e->getMessage()]]];
    }
}

/*
 * A desk that doesn't work here — not hired (data/office/staff.json), or still in training (desk.json `training`: nobody
 * can hire it) — answers its look and nothing else: `refresh`, which the reception and the Team Lead's «who could
 * come» ask of every desk. Everything else — a switch (the watchman's SIEM and whole-LAN), a schedule, a desk's
 * settings, a plan, a start, a deletion — is refused (not_hired), as the web side (src/api.php) refuses it before it
 * ever reaches the mailbox (QA 2026-10-08, note 1: the agent switched an unhired watchman's SIEM on). A desk's `fit`
 * is no action — the Team Lead asks it in the agent. The desks always there (the Team Lead) always act.
 */
const AGENT_UNHIRED_ACTIONS = ['refresh'];

function agentDeskMayAct(string $deskId, string $action, ?string $staffFile = null): bool
{
    if (in_array($action, AGENT_UNHIRED_ACTIONS, true)) {
        return true;
    }
    if (!empty(readJson(OFFICE_WEB . "/desks/$deskId/desk.json")['training'])) {
        return false;
    }
    return in_array($deskId, staffHired($staffFile ?? ($GLOBALS['agentStaffFile'] ?? null)), true);
}

function cleanUpMailbox(): void
{
    dataDirTighten();
    if (!privateDirOk(MAILBOX)) {
        mailboxEnsure();
        return;
    }
    $limit = time() - 600;
    foreach (glob(MAILBOX . '/{*,.*.tmp}', GLOB_BRACE) ?: [] as $file) {
        if (is_file($file) && @filemtime($file) < $limit) {
            @unlink($file);
        }
    }
}

/**
 * The zone the server's clock runs in — the one crond starts the office's jobs by (the «next run» on every desk is
 * cronNext() in it): glibc's, from /etc/localtime (Unraid never sets TZ for crond or the agent). A link to a zone file
 * that isn't there (Unraid 7.4 rc: ident.cfg and the link say Europe/Zurich, the file is missing) and no link at all are
 * UTC for glibc, so here too — PHP's own zone database would have the name and run 2 h ahead of crond (batch E B43/M24).
 */
function agentZone(string $link = '/etc/localtime'): string
{
    $zone = preg_replace('#^.*/zoneinfo/#', '', (string) @readlink($link));
    return in_array($zone, timezone_identifiers_list(), true) && is_file($link) ? $zone : 'UTC';
}

/**
 * The zone changed while the agent runs (Unraid's Settings → Date and Time, scenario full run 2026-10-21/22, B43 on Tower): the
 * agent took it once at its start and kept it — its times, the desks' «next run» and its log mixed two zones. Looked at
 * every few seconds (one readlink and a stat): a zone other than the process's, seen at two looks in a row (Unraid relinks
 * /etc/localtime: a look in between may find no link) — "<old> → <new>", else null. $seen: the zone the last look found.
 */
function agentZoneChanged(?string &$seen, string $link = '/etc/localtime'): ?string
{
    $zone = agentZone($link);
    $last = $seen;
    $seen = $zone;
    $now = date_default_timezone_get();
    return $zone !== $now && $zone === $last ? "$now → $zone" : null;
}

// =====================================================================

if (PHP_SAPI === 'cli' && !defined('AGENT_LIBRARY_ONLY')) {
    date_default_timezone_set(agentZone());
    exit(main($argv));
}
