<?php
declare(strict_types=1);

/*
 * Letting a desk go clears it away (the owner, 2026-12-10; final rules 1.99.7: everything of the desk goes, the one
 * exception Mr. Backupsy's settings.ini and records — Mr. Restori finds the backups by them): its settings, its
 * schedule's lines in the office's cron file, what it queued, its marks in RAM and on the flash, its own state — hired
 * again, it starts fresh. What stays: snapshots
 * (anyone's), Mr. Backupsy's backup copies (the packages in the backup place, Kopia's offsite copies, the partners'), the
 * files Jack Streamer and Ms. Moverelli put onto a pool (Unraid's mover takes them on from there), and what is the user's
 * now (the pictures Ms. Dustdevil hung, what the Consultant installed, what Mr. Restori put back or aside). Ms.
 * Dustdevil's storerooms go with her (the owner's rule 7: agent/lib/leftovers.php, officeLetGoStoreroomsJob()). Besides, a desk that isn't hired starts nothing on its own (deskHired(), agent/lib/house.php) — the clearing
 * comes on top, it never stands in for that guard.
 *
 * Who clears: the Team Lead (caretakerLetGoTick(), agent/desks/caretaker.php) — at his first tick after the agent's start
 * and whenever staff.json changes (any let-go: his own «Let go…», a desk's ⋯ menu, a desk's own let-go dialog, which does
 * its part first while the desk is still hired), a desk that was busy then again every minute; and once at the update
 * that brought this (the migration step `letgo-clear`, agent/lib/migrate.php — before any desk starts, so no start of a
 * let-go desk writes its schedule back). One rule, letGoSweep():
 *
 *   - only on a staff list read cleanly (letGoStaffHired()): missing, unreadable, another shape → nothing at all, said
 *     once — «can't read» is never «nobody hired»;
 *   - never a desk that is always there (the Team Lead), one in training, or one whose desk.json can't be read; a desk
 *     that went into another one counts as that one (staffHired(): STAFF_MERGED);
 *   - a desk at work (its 'letgo' part's `busy`: a run, a tour, a round, a control steering, a release going) is left for
 *     the next minute;
 *   - what goes: the lines of LETGO_CRON_JOBS, then the desk's `clear` (what needs its own code), then its `files` (paths
 *     under the data folder, the RAM folder or the plugin's flash folder only — letGoRemove(): never through a link,
 *     never outside them), then its page state (deskFile());
 *   - idempotent: what is gone stays gone, a second sweep finds nothing and says nothing; one log line per desk that had
 *     something to clear.
 *
 * A desk's part (desk(…, ['letgo' => […]])): busy (): ?string — why not now; clear (): list<string> — what it cleared;
 * files (): list<string> — paths that go (files or folders). All optional.
 */

// the jobs of each desk in the office's cron file (OFFICE_JOBS, agent/lib/house.php)
const LETGO_CRON_JOBS = ['backup' => ['backup'], 'snapshot' => ['snapshots'], 'jack' => ['embycache', 'gather'], 'moverelli' => ['moverelli'],
                         'cleanup' => ['cleanup'], 'logs' => ['logs']];
const LETGO_FLASH = '/boot/config/plugins/' . OFFICE_PLUGIN;

/**
 * The hired desks by a staff list read cleanly — a plain file, JSON with `hired` a list or an object — or null when that
 * can't be told (missing, a link, unreadable, another shape). $file: the tests'.
 *
 * @return list<string>|null
 */
function letGoStaffHired(?string $file = null): ?array
{
    $file ??= $GLOBALS['agentStaffFile'] ?? DATA_DIR . '/office/staff.json';
    clearstatcache(true, $file);
    $st = @lstat($file);
    if ($st === false || ($st['mode'] & 0170000) !== 0100000 || $st['size'] > (1 << 20)) {
        return null;
    }
    $j = json_decode((string) @file_get_contents($file), true);
    if (!is_array($j) || !is_array($j['hired'] ?? null)) {
        return null;
    }
    return staffHired($file);
}

/**
 * The desks a sweep may clear: registered, desk.json readable, not always there, not in training, not hired.
 *
 * @param list<string> $hired
 * @return list<string>
 */
function letGoUnhired(array $hired): array
{
    $out = [];
    foreach (array_keys(desks()) as $id) {
        $d = readJson(OFFICE_WEB . "/desks/$id/desk.json");
        if ($d === null || !empty($d['always']) || !empty($d['training']) || in_array($id, $hired, true)) {
            continue;
        }
        $out[] = $id;
    }
    return $out;
}

/**
 * $path removed — a file, a link (the link itself) or a folder with all in it, never following a link, never across a
 * mount inside it ($dev: the filesystem it must be on; the recursion's) — only strictly below one of $roots (default: the data folder, the RAM folder, the plugin's flash folder) and never a root itself.
 * True when something was there and is gone now.
 *
 * @param list<string>|null $roots
 */
function letGoRemove(string $path, ?array $roots = null, ?int $dev = null): bool
{
    $roots ??= [DATA_DIR, RUN_DIR, LETGO_FLASH];
    if ($path === '' || $path[0] !== '/' || preg_match('#(^|/)\.\.?(/|$)#', $path)
        || !array_filter($roots, fn (string $r): bool => under($path, $r) && rtrim($path, '/') !== rtrim($r, '/'))) {
        return false;
    }
    clearstatcache(true, $path);
    $st = @lstat($path);
    if ($st === false || ($dev !== null && $st['dev'] !== $dev)) {
        return false;          // gone — or a mount inside (another filesystem): never crossed
    }
    if (($st['mode'] & 0170000) !== 0040000) {
        return @unlink($path);
    }
    foreach (scandir($path) ?: [] as $name) {
        if ($name !== '.' && $name !== '..') {
            letGoRemove("$path/$name", [$path], $st['dev']);
        }
    }
    return @rmdir($path);
}

/** A path as the log names it: inside the data folder relative to it */
function letGoShow(string $path): string
{
    return under($path, DATA_DIR) ? 'data' . substr($path, strlen(rtrim(DATA_DIR, '/'))) : $path;
}

/**
 * One desk cleared away (see the head of this file). $o (the tests): cron (the cron file), apply (update_cron), roots.
 *
 * @return array{busy: ?string, cleared: list<string>}
 */
function letGoClear(string $id, array $o = []): array
{
    $part = (array) (desks()[$id]['letgo'] ?? []);
    $busy = isset($part['busy']) ? ($part['busy'])() : null;
    if ($busy !== null) {
        return ['busy' => $busy, 'cleared' => []];
    }
    $cleared = [];
    $cron = $o['cron'] ?? OFFICE_CRON;
    $lines = officeCronLines($cron);
    foreach (LETGO_CRON_JOBS[$id] ?? [] as $job) {
        if (isset($lines[$job])) {
            officeJobSetSchedule($job, null, $cron, $o['apply'] ?? true);
            $cleared[] = "schedule $job";
        }
    }
    foreach (isset($part['clear']) ? ($part['clear'])() : [] as $what) {
        $cleared[] = (string) $what;
    }
    // job.sh's marks of those jobs (the minute it last started, a start the stopped array missed)
    $marks = array_merge(...array_map(fn (string $job): array => [RUN_DIR . "/job-$job.minute", RUN_DIR . "/missed-$job"], LETGO_CRON_JOBS[$id] ?? []));
    foreach (array_merge(isset($part['files']) ? ($part['files'])() : [], $marks) as $path) {
        if (is_string($path) && letGoRemove($path, $o['roots'] ?? null)) {
            $cleared[] = letGoShow($path);
        }
    }
    letGoRemove(deskFile($id), $o['roots'] ?? null);     // its page state: a cache every start and refresh writes again — not said
    return ['busy' => null, 'cleared' => array_values(array_unique($cleared))];
}

/**
 * Every desk that isn't hired cleared away — only on a staff list read cleanly. Null: the list couldn't be read (said in
 * the log, nothing touched); else desk => letGoClear()'s answer for every desk it looked at. $o: staff (the list's file),
 * quiet (a desk at work not said — the minute's retry), and letGoClear()'s; log: the tests'.
 *
 * @return array<string, array{busy: ?string, cleared: list<string>}>|null
 */
function letGoSweep(array $o = []): ?array
{
    $log = $o['log'] ?? 'logLine';
    $hired = letGoStaffHired($o['staff'] ?? null);
    if ($hired === null) {
        $log('Let go: the staff list can\'t be read cleanly — nothing cleared away');
        return null;
    }
    $out = [];
    foreach (letGoUnhired($hired) as $id) {
        try {
            $r = letGoClear($id, $o);
        } catch (Throwable $e) {
            $log("Let go: $id — clearing away failed: " . $e->getMessage() . ' (tried again)');
            $out[$id] = ['busy' => 'failed', 'cleared' => []];
            continue;
        }
        if ($r['cleared']) {
            $log("Let go: $id isn't hired — cleared away: " . implode(', ', $r['cleared']));
        } elseif ($r['busy'] !== null && empty($o['quiet'])) {
            $log("Let go: $id isn't hired — still at work ({$r['busy']}), cleared away once that is done");
        }
        $out[$id] = $r;
    }
    return $out;
}
