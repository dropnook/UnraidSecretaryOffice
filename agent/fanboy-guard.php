<?php
declare(strict_types=1);

/*
 * Fanboy's guard — what gives the fans back when nobody else can. Small on purpose: only the write helper
 * (desks/fanboy-write.php) and lib/util.php, nothing else of the agent (an agent that doesn't start, a desk file that
 * doesn't parse after an update never keeps a fan where Fanboy left it).
 *
 *   php fanboy-guard.php release   scripts/agent.sh stop|release (stop, restart, the plugin's update and removal, the
 *                                  array stopping): every holder asked to end (TERM — the control and a setup step give
 *                                  their outputs back themselves), at most 3 s, then EVERY output still held given back
 *                                  to exactly its state before Fanboy and read back. Prints one line for agent.sh's log.
 *                                  `release array_stopping` (agent.sh at the array's stop, 2026-11-22): the same, and the
 *                                  status the page and the Dashboard tile read says why — «the array is stopped», not
 *                                  «the office stopped».
 *   php fanboy-guard.php release-steps   scripts/agent.sh at the array's stop («always on», 2026-11-22): the control stays —
 *                                  it runs without the data folder and steers through the stop. Everything else of his
 *                                  that holds an output (a setup step, «show me this fan», a safety full's undo: they
 *                                  work in the data folder) is asked to end, at most 3 s, ended for good if it is still
 *                                  there, and what it held given back; a holder gone or hung likewise (the control too).
 *                                  Then the control is looked at from outside (lib/holdsnothing.php): does it — or
 *                                  anything it started — hold something on the array or a pool, or can't that be seen?
 *                                  Then it must not outlive the stop: ended like `release`, every output back, and a
 *                                  mark in RAM (brake.json) keeps everybody from starting it again by itself.
 *   php fanboy-guard.php check-back   after a release (agent.sh starts it in a session of its own, 2026-11-22): did the
 *                                  mainboard take the fans back? The agent's tick asks that FANBOY_BACK_CHECK s after every
 *                                  give-back — after a stop there is no agent, and the cron line below looks only while
 *                                  the journal names a holder. Waits for that moment (at most FANBOY_GUARD_BACK_WAIT s),
 *                                  then fanboyGivenCheck() once: a fan clearly slower than before Fanboy and not rising
 *                                  is set to full speed, noted in the journal — the agent tells it at its next start.
 *                                  RAM and /sys only: never the data folder (the array may be unmounting).
 *   php fanboy-guard.php watch     the cron line (agent-watch.cron, every minute — only when the journal names a holder):
 *                                  the outputs of a holder that is gone (killed hard) or hung (no beat for 30 s; ended
 *                                  for good first) given back. The agent's tick does the same every 5 s while it runs —
 *                                  this one is there for when the agent is gone too.
 *
 * A holder stuck INSIDE the journal's write lock (1.99.10: a hwmon write hung in the kernel, a SIGSTOP at that moment) can
 * keep no give-back out any more: every give-back for all holders (the agent's tick, watch, release, release-steps) first
 * reads the journal and the holders' beats without the lock and ends a hung one for good (fanboyEndHung(): only the
 * control or a setup step of the office, pid and start time as the journal names them) — flock lets go at its death.
 * watch tries again within its minute while a holder that still beats keeps the lock (it counts as hung once its beat is
 * old); release ends a holder that was asked to end and still holds the lock after a whole wait for it (fanboyGuardGive()).
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}
require dirname(__DIR__) . '/src/place.php';
define('RUN_DIR', officeRunDir());
const FILE_UID = 99;
const FILE_GID = 100;
const LOG_MAX = 512 * 1024;         // as agent.php's: logLine() rotates the log there
define('DATA_DIR', rtrim(getenv('OFFICE_DATA_DIR') ?: officePluginDataDir(), '/'));
define('AGENT_LOG', DATA_DIR . '/agent.log');
require __DIR__ . '/lib/ramjob.php';             // a log in RAM for what it says while the array isn't started (fanboyGuardLog())
require __DIR__ . '/lib/util.php';
require __DIR__ . '/desks/fanboy-write.php';
require __DIR__ . '/lib/holdsnothing.php';      // plain PHP: «does it hold anything on the array or a pool?» (release-steps)
date_default_timezone_set(fanboyZone());        // the agent's zone (agent.php: agentZone()) — one zone in agent.log

/**
 * A line of the guard's for the agent's log. Into the data folder only while the array is plainly started: since the
 * control steers through the array's stop (2026-11-22) the cron line runs while the array stops and is stopped too, and
 * nothing of the office looks under /mnt then, not even for «is the folder there?» — the line waits in RAM
 * (ramjob-fanboy-guard.log) and the agent takes it into its log when it is back (ramLogFold()).
 */
function fanboyGuardLog(string $line): void
{
    try {
        if ((readCfg(fanboySysRoot() . '/var/local/emhttp/var.ini')['fsState'] ?? '') === 'Started') {
            logLine($line);
        } else {
            ramLogLine($line, 'fanboy-guard');
        }
    } catch (Throwable) {       // never in the way of what follows
    }
}

/** A line for the agent's log (fanboyGuardLog()) and the guard's own note in RAM for the agent to pick up */
function fanboyGuardSay(string $what, array $back, ?string $why = null, bool $log = true): void
{
    $bad = array_keys(array_filter($back, fn ($x) => !$x['ok'] && $x['why'] !== 'gone'));
    $line = "Fanboy: $what — " . count($back) . ' outputs back with the BIOS' . ($bad ? ', NOT read back as before: ' . implode(', ', $bad) : '');
    echo date('Y-m-d H:i:s') . " $line\n";
    if ($log) {
        fanboyGuardLog($line);
    }
    $note = ['v' => 1, 'what' => $what, 'time' => time(), 'outputs' => array_keys($back), 'failed' => $bad,
             'holders' => array_values(array_unique(array_map(fn ($x) => ($x['owner']['kind'] ?? '?') . ':' . ($x['owner']['pid'] ?? '?'), $back)))];
    @mkdir(fanboyRunDir(), 0700, true);
    writeAtomic(fanboyRunDir() . '/guard.json', jsonEncode($note), 0644, 0, 0);
    // the status the page reads: the BIOS, and why
    $s = readJson(fanboyRunDir() . '/control.json');
    if (is_array($s)) {
        $s['who'] = 'bios';
        // $why: the reason agent.sh named for a release (the array stopping) — else released, or crashed for a holder gone
        $s['why'] = $what === 'released' ? ($why ?? 'released') : 'crashed';
        $s['phase'] = 'ended';
        $s['time'] = time();
        writeAtomic(fanboyRunDir() . '/control.json', jsonEncode($s), 0644, 0, 0);
    }
}

const FANBOY_GUARD_BACK_WAIT = 30;     // check-back: seconds it waits at most for the give-backs' moment (FANBOY_BACK_CHECK after each)

/** The give-backs nobody looked at yet (no holder, no `checked`): [id => given.at] */
function fanboyGuardUnchecked(): array
{
    $out = [];
    foreach (fanboyJournal()['outputs'] as $id => $o) {
        $g = $o['given'] ?? null;
        if (!is_array($o['owner'] ?? null) && is_array($g) && !isset($g['checked']) && is_int($g['at'] ?? null)) {
            $out[$id] = $g['at'];
        }
    }
    return $out;
}

/**
 * check-back: one look once the newest give-back is FANBOY_BACK_CHECK s old (a look every half second meanwhile) — or,
 * the wall clock saying «too early» for FANBOY_GUARD_BACK_WAIT s on the monotonic clock (it was set back): then all the
 * same, that long has really passed. Nothing to look at: ends at once. Never logLine() (the data folder may be
 * unmounting) — only its line for agent.sh's log in RAM. Returns the outputs set to full.
 */
function fanboyGuardCheckBack(): array
{
    $start = fanboyMono();
    // the give-backs of this release, as found now: only those are waited for (a journal made anew meanwhile — a boot id,
    // another release — is not this look's)
    $mine = fanboyGuardUnchecked();
    while (($open = array_intersect_assoc(fanboyGuardUnchecked(), $mine))) {
        if (time() - max($open) >= FANBOY_BACK_CHECK || fanboyMono() - $start >= FANBOY_GUARD_BACK_WAIT) {
            $full = fanboyGivenCheck(max(time(), max($open) + FANBOY_BACK_CHECK));
            foreach ($full as $id => $x) {
                echo date('Y-m-d H:i:s') . " Fanboy: $id not taken back by the mainboard ({$x['rpm']} rpm, {$x['before']} before Fanboy) — set to full speed"
                    . ($x['ok'] ? '' : ' — NOT written') . " (the guard's look after the release)\n";
            }
            return $full;
        }
        usleep(500000);
    }
    return [];
}

/** The control that runs now — [pid, start] from its pid file (pid and the process's start time: never another process later) — or null */
function fanboyGuardControl(): ?array
{
    $raw = trim((string) @file_get_contents(fanboyRunDir() . '/control.pid', false, null, 0, 64));
    if (!preg_match('/^(\d{1,9}) (\d{1,20})$/D', $raw, $m) || (int) $m[1] <= 1 || fanboyProcStart((int) $m[1]) !== $m[2]) {
        return null;
    }
    return ['pid' => (int) $m[1], 'start' => $m[2]];
}

/**
 * The look at the control from outside: null — it (and what it started) holds nothing on the array or a pool — or what was
 * found (lib/holdsnothing.php; a look that can't be made counts as found). In the tests' tree its /proc and /sys.
 */
function fanboyGuardHolds(int $pid): ?array
{
    $root = fanboySysRoot();
    return $root === '' ? officeHoldsNothing($pid) : officeHoldsNothing($pid, "$root/proc", "$root/sys");
}

/** Every holder still at work asked to end (TERM), then at most $wait s until none of them holds an output any more. $spare: a kind left alone */
function fanboyGuardAskToEnd(?string $spare, float $wait = 3.0): array
{
    $asked = [];
    foreach (fanboyJournal()['outputs'] as $o) {
        $w = $o['owner'];
        if (is_array($w) && ($spare === null || ($w['kind'] ?? null) !== $spare) && !isset($asked[$w['pid'] ?? 0]) && fanboyOwnerState($w) !== 'dead') {
            $asked[(int) $w['pid']] = $w;
            @posix_kill((int) $w['pid'], 15);
        }
    }
    $until = fanboyMono() + $wait;
    $left = fn () => array_filter(fanboyJournal()['outputs'], fn ($o) => is_array($o['owner']) && ($spare === null || ($o['owner']['kind'] ?? null) !== $spare)
        && fanboyOwnerState($o['owner']) !== 'dead');
    while ($asked && fanboyMono() < $until && $left()) {
        usleep(100000);
    }
    return $asked;
}

/** What holders gave back themselves since $t0 (on the TERM, read back by them) added to what was given back here: [id => {ok, why, owner}] */
function fanboyGuardSelfGiven(array $back, array $before, int $t0, ?string $spare = null): array
{
    foreach (fanboyJournal()['outputs'] as $id => $o) {
        $was = $before['outputs'][$id]['owner'] ?? null;
        if (!isset($back[$id]) && is_array($o['given']) && ($o['given']['at'] ?? 0) >= $t0 && is_array($was) && ($spare === null || ($was['kind'] ?? null) !== $spare)) {
            $back[$id] = ['ok' => (bool) ($o['given']['ok'] ?? false), 'why' => null, 'owner' => $was];
        }
    }
    return $back;
}

/**
 * release-steps: the array stops, the control stays (see the head of this file). Never logLine() — the data folder is
 * about to go: one line per thing done for agent.sh's log in RAM. Returns what was given back.
 */
function fanboyGuardReleaseSteps(): array
{
    $j = fanboyJournal();
    $t0 = time();
    $say = fn (string $line) => print(date('Y-m-d H:i:s') . " Fanboy: $line\n");
    // 1. everything but the control: asked to end, ended for good when it is still there (it works in the data folder —
    //    it must not outlive the stop), what it held given back
    $asked = fanboyGuardAskToEnd('control');
    foreach ($asked as $w) {
        if (fanboyOwnerState($w) !== 'dead') {
            fanboyKillHung($w);
        }
    }
    $bad = fn (array $r) => ($b = array_keys(array_filter($r, fn ($x) => !$x['ok'] && $x['why'] !== 'gone'))) ? ', NOT read back as before: ' . implode(', ', $b) : '';
    // (1.99.10: a lock kept by a control that still beats — one try, said, and on: what follows must be looked at all the
    // same; the cron line gives its outputs back once it counts as hung)
    $given = fanboyGuardGive(fn () => fanboyGiveBack(null, 'release', null, false, 'control'), -INF, $asked, $say);
    $back = fanboyGuardSelfGiven($given ?? [], $j, $t0, 'control');
    if ($back) {
        $say('the array stops — ' . count($back) . ' outputs of a setup step back with the BIOS' . $bad($back));
    }
    // 2. a holder gone or hung — the control too: its outputs back, as the cron look would within the minute
    $gone = $given === null ? [] : (fanboyGuardGive(fn () => fanboyGiveBack(null, 'holder_gone', null, true), -INF, [], $say) ?? []);
    if ($gone) {
        $say('the array stops — a holder was gone: ' . count($gone) . ' outputs back with the BIOS' . $bad($gone));
    }
    $back += $gone;
    // 3. the control: may it outlive the stop?
    $control = fanboyGuardControl();
    if ($control === null) {
        return $back;
    }
    $found = fanboyGuardHolds($control['pid']);
    if ($found === null) {
        $say("the array stops — the control (PID {$control['pid']}) holds nothing on the array or a pool and steers on");
        return $back;
    }
    // it holds something (or the look failed): never a held stop — the brake's mark first (nobody starts it again by
    // itself: the agent's next start, «Take over» or «Look now» take it away), then the full release
    @mkdir(fanboyRunDir(), 0700, true);
    writeAtomic(fanboyRunDir() . '/brake.json', jsonEncode(['v' => 1, 'at' => time(), 'pid' => $control['pid'], 'by' => 'stop', 'why' => (string) ($found['why'] ?? ''),
        'what' => mb_substr((string) ($found['what'] ?? ''), 0, 300), 'mount' => is_string($found['mount'] ?? null) ? $found['mount'] : null,
        'holder' => is_int($found['pid'] ?? null) ? $found['pid'] : null]), 0600, 0, 0);
    $say("the array stops — the control (PID {$control['pid']}) must not outlive it: " . officeHoldSay($found) . ' — ended, every fan goes back');
    $j = fanboyJournal();
    $t1 = time();
    @posix_kill($control['pid'], 15);
    $until = fanboyMono() + 3;
    while (fanboyMono() < $until && fanboyGuardControl() !== null) {
        usleep(100000);
    }
    $last = fanboyGuardGive(fn () => fanboyGiveBack(null, 'release'), -INF, [$control['pid'] => $control + ['kind' => 'control']], $say);
    if ($last === null) {
        return $back;
    }
    $all = fanboyGuardSelfGiven($last, $j, $t1);
    fanboyGuardSay('released', $all, 'holds', false);
    return $back + $all;
}

const FANBOY_GUARD_WATCH_FOR = 45;     // 1.99.10: watch — seconds it keeps trying a give-back while the write lock stays held (its cron minute)
const FANBOY_GUARD_RELEASE_FOR = 9;    // … release — seconds from its start (agent.sh gives it 15 in all: 3 for the TERM, a try, one more)

/**
 * A give-back of the guard's past a holder stuck inside the journal's write lock (1.99.10). fanboyGiveBack() ends a hung
 * holder (no beat) for good before it takes the lock — one stuck in the lock included, and flock lets go at its death. A
 * holder that still beats keeps the lock: tried again until $until (monotonic) — its beat ages meanwhile, so one stopped
 * in the lock is ended as soon as it counts as hung. $asked (release): the holders asked to end (TERM) — one of them that
 * still holds the lock after a whole wait for it (5 s, after the TERM's 3 s) is ended for good at once: the office is
 * going, nobody else gives back. $until -INF: one try. Null: not given back (the lock never came free) — said ($say:
 * release-steps' own lines, else the agent's log).
 */
function fanboyGuardGive(callable $give, float $until, array $asked = [], ?callable $say = null): ?array
{
    $say ??= fn (string $line) => fanboyGuardLog("Fanboy: $line");
    $ended = [];
    while (true) {
        try {
            return $give();
        } catch (RuntimeException $e) {
            $pid = fanboyWriteLockHolder();
            $w = $pid !== null && !isset($ended[$pid]) ? ($asked[$pid] ?? null) : null;
            if (is_array($w) && fanboyOwnerState($w) !== 'dead' && fanboyKillHung($w)) {
                $ended[$pid] = true;            // once: one that can't die (stuck in the kernel) isn't killed again and again
                $say("the {$w['kind']} (PID $pid) was asked to end and kept the write lock — ended for good");
                $gone = fanboyMono() + 2;
                while (fanboyOwnerState($w) !== 'dead' && fanboyMono() < $gone) {
                    usleep(20000);
                }
                continue;
            }
            if (fanboyMono() >= $until) {
                $say(preg_replace('/^Fanboy: /', '', $e->getMessage()) . ($pid !== null ? " (PID $pid)" : '') . ' — nothing given back now, the next look tries again');
                return null;
            }
            usleep(500000);
        }
    }
}

/** «a holder was gone»: who, as the agent's tick says it (fanboyWatch()) — the control PID 123 hung, a step PID 456 dead */
function fanboyGuardWho(array $back): string
{
    return implode(', ', array_values(array_unique(array_map(fn ($x) => ($x['owner']['kind'] ?? '?') . ' PID ' . ($x['owner']['pid'] ?? '?') . ' ' . ($x['holder'] ?? ''), $back))));
}

const FANBOY_GUARD_LOOKS = 3;          // round 12: looks per cron run while an output stands at 0 (0, 20 and 40 s) …
const FANBOY_GUARD_AGAIN = 20;         // … seconds apart

function fanboyGuardMain(string $cmd, string $reason = ''): int
{
    if ($cmd === 'release-steps') {
        fanboyGuardReleaseSteps();      // (a control that never took an output has no journal — it is looked at all the same)
        return 0;
    }
    if (!is_file(fanboyRunDir() . '/journal.json')) {
        return 0;
    }
    if ($cmd === 'check-back') {
        fanboyGuardCheckBack();
        return 0;
    }
    if ($cmd === 'watch') {
        // round 12: while an output stands at 0 (a CPU cooler may) the guard looks again every FANBOY_GUARD_AGAIN s within
        // its minute — with the agent gone too, a dead or hung holder's standing fan is back within about 20 s, not 60
        $until = fanboyMono() + FANBOY_GUARD_WATCH_FOR;
        for ($look = 0; ; $look++) {
            $back = fanboyHeld() ? fanboyGuardGive(fn () => fanboyGiveBack(null, 'holder_gone', null, true), $until) : [];
            if ($back === null) {
                return 1;
            }
            if ($back) {
                fanboyGuardSay('a holder was gone (the guard\'s look: ' . fanboyGuardWho($back) . ')', $back);
            }
            if ($look === 0) {
                // round 5: an earlier give-back the mainboard didn't take: full speed (the agent tells it when it is there) —
                // after the give-back (1.99.10): this look takes the write lock too, a holder stuck in it is ended by now
                foreach (fanboyGuardGive(fn () => fanboyGivenCheck(), $until) ?? [] as $id => $x) {
                    fanboyGuardLog("Fanboy: $id not taken back by the mainboard ({$x['rpm']} rpm, {$x['before']} before Fanboy) — set to full speed (the guard's look)");
                }
            }
            if (!fanboyHeld()) {
                return 0;
            }
            if ($look >= FANBOY_GUARD_LOOKS - 1 || !fanboyStandingHeld()) {
                return 0;
            }
            sleep(FANBOY_GUARD_AGAIN);
        }
    }
    if ($cmd === 'release') {
        $until = fanboyMono() + FANBOY_GUARD_RELEASE_FOR;
        $j = fanboyJournal();
        $t0 = time();
        $asked = fanboyGuardAskToEnd(null);
        // every output still held given back; what the holders gave back themselves on the TERM counts too (read back by them)
        $given = fanboyGuardGive(fn () => fanboyGiveBack(null, 'release'), $until, $asked);
        if ($given === null) {
            return 1;
        }
        $back = fanboyGuardSelfGiven($given, $j, $t0);
        fanboyGuardSay('released', $back, $reason === 'array_stopping' ? 'array_stopped' : null);
        return 0;
    }
    fwrite(STDERR, "Usage: php fanboy-guard.php release [array_stopping]|release-steps|check-back|watch\n");
    return 2;
}

exit(fanboyGuardMain((string) ($argv[1] ?? ''), (string) ($argv[2] ?? '')));
