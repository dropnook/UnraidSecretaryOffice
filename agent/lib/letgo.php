<?php
declare(strict_types=1);

/*
 * Letting a desk go clears it away (the owner, 2026-12-10; final rules 1.99.7: everything of the desk goes, the one
 * exception Mr. Backupsy's settings.ini and records — Mr. Restori finds the backups by them): its settings, its
 * schedule's lines in the office's cron file, what it queued, its marks in RAM and on the flash, its own state — hired
 * again, it starts fresh. What stays: snapshots
 * (anyone's), Mr. Backupsy's backup copies (the packages in the backup place, Kopia's offsite copies, the partners'), the
 * files Jack Streamer and Ms. Moverelli put onto a pool (Unraid's mover takes them on from there), and what is the user's
 * now (the pictures Ms. Dustdevil hung, what the Consultant installed, what Mr. Restori put back). Ms. Dustdevil's
 * storerooms go with her (the owner's rule 7: agent/lib/leftovers.php, officeLetGoStoreroomsJob()), Mr. Restori's
 * set-aside places with him, then his journals (officeLetGoAsidesJob()). Nothing of a let-go desk stays in the data folder
 * (LETGO_DATA). Besides, a desk that isn't hired starts nothing on its own (deskHired(), agent/lib/house.php) — the
 * clearing comes on top, it never stands in for that guard.
 *
 * Only a desk let go HERE (the owner's rule, after 1.99.12: letting go clears, «isn't hired» never does): office.fire leaves
 * a note beside the staff list (src/staff.php, officeLetGoNote(), officeLetGoNoted(): never a copy of one), and the sweep
 * touches no desk without it — a fresh office's first hires, a staff list lost, replaced or brought back clear nothing.
 * What can't come back (her storerooms) is deleted once per note, within LETGO_DAYS (letGoStoreroomsDue()).
 *
 * Who clears: the Team Lead (caretakerLetGoTick(), agent/desks/caretaker.php) — at his first tick after the agent's start
 * and whenever staff.json changes (any let-go: his own «Let go…», a desk's ⋯ menu, a desk's own let-go dialog, which does
 * its part first while the desk is still hired), a desk that was busy then again every minute; and once at the update
 * that brought this (the migration step `letgo-clear`, agent/lib/migrate.php — before any desk starts, so no start of a
 * let-go desk writes its schedule back; no let-go was noted then, so the settings go, but neither storerooms nor
 * set-aside places nor Mr. Restori's journals). One rule, letGoSweep():
 *
 *   - only on a staff list read cleanly (letGoStaffHired()): missing, unreadable, another shape → nothing at all, said
 *     once — «can't read» is never «nobody hired»;
 *   - never a desk that is always there (the Team Lead), one in training, or one whose desk.json can't be read; a desk
 *     that went into another one counts as that one (staffHired(): STAFF_MERGED);
 *   - a desk at work (its 'letgo' part's `busy`: a run, a tour, a round, a control steering, a release going) is left for
 *     the next minute;
 *   - what goes: the lines of LETGO_CRON_JOBS, then the desk's `clear` (what needs its own code), then its entries in the
 *     data folder (LETGO_DATA — unless its part says `data` false: its own job takes them) and its `files` (paths under
 *     the data folder, the RAM folder or the plugin's flash folder only — letGoRemove(): never through a link, never
 *     outside them), then its page state (deskFile());
 *   - idempotent: what is gone stays gone, a second sweep finds nothing and says nothing; one log line per desk that had
 *     something to clear.
 *
 * A desk's part (desk(…, ['letgo' => […]])): busy (): ?string — why not now; clear (): list<string> — what it cleared;
 * files (): list<string> — paths that go (files or folders); data: false — its LETGO_DATA entries left to its own job;
 * data: list<string> — its entries' names, for a desk LETGO_DATA doesn't name (the same rule).
 * All optional.
 */

// the jobs of each desk in the office's cron file (OFFICE_JOBS, agent/lib/house.php)
const LETGO_CRON_JOBS = ['backup' => ['backup'], 'snapshot' => ['snapshots'], 'jack' => ['embycache', 'gather'], 'moverelli' => ['moverelli'],
                         'cleanup' => ['cleanup'], 'logs' => ['logs'], 'hippocrash' => ['hippocrash']];
const LETGO_FLASH = '/boot/config/plugins/' . OFFICE_PLUGIN;
const LETGO_DAYS  = 7;         // a let-go whose storerooms weren't deleted by then (atd off, the server away): they stay

require_once __DIR__ . '/../../src/staff.php';      // the note of a let-go: one code with the web side, which writes it

/*
 * Each desk's own entries in the data folder (1.99.7, the owner: nothing of a let-go desk stays there — its folders whole,
 * its files at the top, the migration steps' copies <name>.before-<version> and the asides <name>.aside-<time>, locks,
 * empty folders), by the names the office gives them: an entry NAME is NAME itself, NAME.<anything> or NAME-<anything>;
 * one ending in «-» or «.» is a start only (logs- : every logs-<…>); a writeAtomic() temporary file .NAME… too; and every
 * desk's <id>.json.<anything> (its page state's copies). Exact enough that a word of someone else's (a folder «logs»,
 * «emby») is never one of them. Read from the code (testLetGoData: every name the code writes there has exactly one
 * owner, here or in LETGO_DATA_KEPT):
 *   advisor    advisor/ (network.json, installs.json)
 *   cleanup    cleanup/, cleanup-where*.json, cleanup-map/, cleanup-space*.json(l); whereabouts*.json (her files up to 1.30)
 *   hippocrash hippocrash-memory.json, hippocrash-map.json, hippocrash-file.json (its copy on the flash by his part's `files`), hippocrash-tests.json, hippocrash-ops.json, hippocrash-heads/
 *   jack       mediacache/, gather/; his folder and page state before 1.65 / 1.63 (embycache/ and its copies, emby.json*,
 *              emby-update.json)
 *   logs       logs-*.json (her rules, filters, tour, schedule; logs-wakes.json up to 1.95)
 *   moverelli  moverelli/
 *   restore    restore/ (his journals), restore-drill/, restore-*.json — by his own job after his set-aside places
 *              (officeLetGoAsidesJob(): the journals name them)
 *   snapshot   snapshot/ (deletes.jsonl), snapshot-plans*.json
 *   watchman   watchman/
 * A desk the core never names (a desk of its own, apart) gives its names in its part instead (`data`: a list of them, the
 * same rule). A desk's page state (<id>.json) is deskFile()'s: removed by letGoClear() without saying it. Mr. Backupsy has none here:
 * his engine's folder, his let-go journals and the let-go's record stay (LETGO_DATA_KEPT) — what of his goes is his part's.
 */
const LETGO_DATA = [
    'advisor'   => ['advisor'],
    'cleanup'   => ['cleanup', 'whereabouts.json', 'whereabouts-sizes.json'],
    'hippocrash' => ['hippocrash'],
    'jack'      => ['mediacache', 'gather', 'embycache', 'emby.json', 'emby-update.json'],
    'logs'      => ['logs-'],
    'moverelli' => ['moverelli'],
    'restore'   => ['restore'],
    'snapshot'  => ['snapshot'],
    'watchman'  => ['watchman'],
];
// what is no desk's to clear away: the office's own (the agent, the Team Lead, the messenger, the partners, the version
// marker) and Mr. Backupsy's exception (the engine's folder, his let-go journals and record, his page state)
const LETGO_DATA_KEPT = ['agent', 'office', 'caretaker', 'mailbox', 'partner', 'unraid-backup', 'backup'];

/** The pattern of top-level names $starts give (LETGO_DATA's rule above) */
function letGoDataRe(array $starts): string
{
    $alt = array_map(fn (string $s): string => preg_quote($s, '/') . (preg_match('/[.-]$/D', $s) ? '.+' : '(?:[.-].*)?'), $starts);
    return '/^\.?(?:' . implode('|', $alt) . ')$/sD';
}

/**
 * Desk $id's entries in the data folder ($dir; the tests') by LETGO_DATA — or $starts, its part's own names — and its
 * page state's copies (none for a desk named by neither) — its page state (<id>.json) itself left out (deskFile(): letGoClear() removes it without a word). Only what is there.
 *
 * @param list<string>|null $starts
 * @return list<string>
 */
function letGoDataPaths(string $id, ?string $dir = null, ?array $starts = null): array
{
    $dir = rtrim($dir ?? DATA_DIR, '/');
    $starts ??= LETGO_DATA[$id] ?? null;
    if ($starts === null || in_array($id, LETGO_DATA_KEPT, true)) {
        return [];                      // Mr. Backupsy's exception, the Team Lead
    }
    $re = letGoDataRe([...$starts, "$id.json."]);
    $out = [];
    foreach (@scandir($dir) ?: [] as $name) {
        if ($name !== '.' && $name !== '..' && $name !== "$id.json" && preg_match($re, $name)) {
            $out[] = "$dir/$name";
        }
    }
    return $out;
}

function letGoStaffFile(): string
{
    return $GLOBALS['agentStaffFile'] ?? DATA_DIR . '/office/staff.json';
}

/**
 * The let-go by which Ms. Dustdevil's storerooms are to be deleted: she isn't hired (by a list read cleanly), was let go
 * here at most LETGO_DAYS ago, and it wasn't done yet for this let-go (letGoSpend()) — what comes into a storeroom after
 * that (a drill's scratch folder, Mr. Backupsy's packages, put there while she isn't hired) stays. Null: nothing to delete.
 *
 * @return array{t: int, id: string}|null
 */
function letGoStoreroomsDue(?string $staff = null, ?int $now = null): ?array
{
    $staff ??= letGoStaffFile();
    $hired = letGoStaffHired($staff);
    $note = $hired === null || in_array('cleanup', $hired, true) ? null : officeLetGoNoted($staff, 'cleanup');
    if ($note === null || ($now ?? time()) - $note['t'] > LETGO_DAYS * 86400) {
        return null;
    }
    $done = @file_get_contents(officeLetGoFile($staff, 'cleanup') . '.done');
    return $done === false || ($done !== $note['id'] && preg_match('/^[0-9a-f]{12}$/D', $done)) ? $note : null;
}

/** Desk $desk's let-go $id carried out: what it deletes for good is never deleted by it again */
function letGoSpend(string $desk, string $id, ?string $staff = null): void
{
    $staff ??= letGoStaffFile();
    try {
        writeAtomic(officeLetGoFile($staff, $desk) . '.done', $id, 0600, 0, 0);
    } catch (Throwable) {
        officeLetGoForget($staff, $desk);       // can't be noted as done: then the let-go itself is forgotten
    }
}

/**
 * The hired desks by a staff list read cleanly — a plain file, JSON with `hired` a list or an object — or null when that
 * can't be told (missing, a link, unreadable, another shape). $file: the tests'.
 *
 * @return list<string>|null
 */
function letGoStaffHired(?string $file = null): ?array
{
    $file ??= letGoStaffFile();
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
 * One desk cleared away (see the head of this file). $o (the tests): cron (the cron file), apply (update_cron), roots, data (the data folder).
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
    // its entries in the data folder first (LETGO_DATA: folders whole — what of its files lies inside goes with them),
    // unless its own job takes them (`data` false: Mr. Restori's journals name his set-aside places — read first)
    $own = $part['data'] ?? true;
    $data = $own !== false ? letGoDataPaths($id, $o['data'] ?? null, is_array($own) ? array_values(array_filter($own, 'is_string')) : null) : [];
    foreach (array_merge($data, isset($part['files']) ? ($part['files'])() : [], $marks) as $path) {
        if (is_string($path) && letGoRemove($path, $o['roots'] ?? null)) {
            $cleared[] = letGoShow($path);
        }
    }
    letGoRemove(deskFile($id), $o['roots'] ?? null);     // its page state: a cache every start and refresh writes again — not said
    return ['busy' => null, 'cleared' => array_values(array_unique($cleared))];
}

/**
 * Every desk that was let go here (its note: officeLetGoNoted()) and isn't hired cleared away — only on a staff list read
 * cleanly; a desk that just isn't hired is left alone. A hired desk's note goes (the hire takes it; a list changed
 * elsewhere), unless it is of this minute: a let-go being written. Null: the list couldn't be read (said in
 * the log, nothing touched); else desk => letGoClear()'s answer for every desk it looked at. $o: staff (the list's file),
 * quiet (a desk at work not said — the minute's retry), unnoted (true: without a note too — the migration step), and letGoClear()'s; log: the tests'.
 *
 * @return array<string, array{busy: ?string, cleared: list<string>}>|null
 */
function letGoSweep(array $o = []): ?array
{
    $log = $o['log'] ?? 'logLine';
    $staff = $o['staff'] ?? letGoStaffFile();
    $hired = letGoStaffHired($staff);
    if ($hired === null) {
        $log('Let go: the staff list can\'t be read cleanly — nothing cleared away');
        return null;
    }
    foreach ($hired as $id) {
        $at = @filemtime(officeLetGoFile($staff, $id));
        if ($at !== false && abs(time() - $at) > 60) {
            officeLetGoForget($staff, $id);
        }
    }
    $out = [];
    foreach (letGoUnhired($hired) as $id) {
        if (empty($o['unnoted']) && officeLetGoNoted($staff, $id) === null) {
            continue;
        }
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
