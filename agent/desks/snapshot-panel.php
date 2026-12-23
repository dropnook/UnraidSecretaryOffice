<?php
declare(strict_types=1);

/*
 * What the panel of one snapshot needs beyond the scan (round 3 of her page's concept, 2026-12-13) — all of it worked out
 * while she looks and put into her state, so that opening a panel asks nothing of the server:
 *
 *   goes     when one of a plan's snapshots goes: {"t": <time of the run that removes it>, "by": "keep"|"days"}. Only a time
 *            she can stand behind — see snapshotGoesMark(): in doubt there is none, never a wrong one.
 *   without  what lies inside its dataset or disk and isn't in it: {"n": <how many>, "names": [up to three]} — only what was
 *            there when the snapshot was made (a dataset's `creation`, a btrfs subvolume's generation), see snapshotWithoutMark().
 *   note     the user's own words on it, from notes.json (below).
 *   files    (a ZFS volume's) can single files come back out of its snapshots: true, or a root dataset's plain folders, one of
 *            which is asked for; missing: no. A btrfs snapshot's own `files`: Mr. Restori's page has it — see snapshotFilesMark().
 *
 * The notes: data/snapshot/notes.json, root's only like her record of what she made —
 *   {"v": 1, "zfs": {"<guid>": {"pools": ["<pool>", …], "text": "…", "at": <when>}},
 *            "btrfs": {"<snapshot folder>": {"t": <its creation time, 0: not read yet>, "text": "…", "at": <when>}}}
 * ZFS by guid (a rename keeps it), btrfs by path and creation time (her rename moves the entry in the same breath). Keys
 * she doesn't know stay in the file (one of a later `v` she leaves alone). An entry goes with its snapshot: only once a look
 * begun after it was written has read its disk, or every pool it was ever seen in (a copy sent elsewhere keeps the guid), and
 * the snapshot wasn't there — a sleeping, missing or unreadable place keeps its notes.
 */

const SNAPSHOT_NOTE_LEN  = 200;       // characters of one note
const SNAPSHOT_NOTES_MAX = 5000;      // notes in the file
const SNAPSHOT_GOES_FAR  = 5 * 366 * 86400;    // a run further off than this is no date worth saying
const SNAPSHOT_FILES_SHARE = '/^[\w .-]{1,64}$/uD';     // the share names Mr. Restori's page takes (his RS_SHARE_NAME)
const SNAPSHOT_FILES_LAST  = 60;      // the snapshots of a btrfs disk his page lists (his RS_SNAPS_MAX)

// ===================================================================== when it goes

/**
 * The next time the expression fires after $after — like cronNext(), but by days and hours instead of every minute, so
 * hundreds of runs ahead cost nothing. Null: never within SNAPSHOT_GOES_FAR. $f: cronFields().
 */
function snapshotCronAfter(array $f, int $after): ?int
{
    [$min, $hour, $dom, $mon, $dow, [$domSet, $dowSet]] = $f;
    $end = $after + SNAPSHOT_GOES_FAR;
    for ($t = intdiv($after, 60) * 60 + 60; $t <= $end;) {
        [$y, $m, $d, $h, $i, $w] = array_map('intval', explode(' ', date('Y n j G i w', $t)));
        $inDom = isset($dom[$d]);
        $inDow = isset($dow[$w]);
        if (!isset($mon[$m])) {
            $t = max($t + 60, (int) mktime(0, 0, 0, $m + 1, 1, $y));
        } elseif (!($domSet && $dowSet ? $inDom || $inDow : $inDom && $inDow)) {
            $t = max($t + 60, (int) mktime(0, 0, 0, $m, $d + 1, $y));
        } elseif (!isset($hour[$h])) {
            $t += (60 - $i) * 60;
        } elseif (!isset($min[$i])) {
            $t += 60;
        } else {
            return $t;
        }
    }
    return null;
}

/** The round that does what was due at $t: her line in the cron file looks every SNAPPLAN_EVERY seconds */
function snapshotRound(int $t): int
{
    return (int) ceil($t / SNAPPLAN_EVERY) * SNAPPLAN_EVERY;
}

/**
 * The next run of a plan, or null. $last: its last run; $newest: when the series' newest snapshot was made (its run may be at
 * work, not in the plan's state yet). A time that came since then and whose round has begun already: that run may be at work
 * this minute or may have been missed (the server was off) — until the next round nobody knows, and none is said.
 */
function snapshotNextRun(array $cron, int $last, int $newest, int $now): ?int
{
    // cronPrevious() looks 40 days back: what came before that isn't due any more
    $due = snapshotCronAfter($cron, max($last, $newest, $now - 40 * 86400));
    $round = $due === null ? null : snapshotRound($due);
    return $round !== null && $round > $now ? $round : null;
}

/**
 * The runs ahead of a plan as snapPlansRunDue() will start them, from $first (snapshotNextRun()) on: `at`(n) the n-th from now
 * (1: the next), `from`(t) the first at or after t. Each is worked out once: the datasets of a plan share one.
 */
final class SnapshotRuns
{
    /** @var list<int>  the runs that take a snapshot, as far as they were asked for */
    private array $runs = [];
    /** @var array<int, ?int>  from(), as far as it was asked for */
    private array $from = [];

    /** @param string $stamp  the «Ymd-Hi» in the newest snapshot's name */
    public function __construct(private array $cron, private ?int $first, private string $stamp)
    {
    }

    public function at(int $n): ?int
    {
        while (count($this->runs) < $n) {
            $prev = $this->runs ? $this->runs[count($this->runs) - 1] : null;
            $t = $prev === null ? $this->first : $this->after($prev);
            // the hour that comes twice in autumn gives a name that is already there: that run takes none
            while ($t !== null && date('Ymd-Hi', $t) <= ($prev === null ? $this->stamp : date('Ymd-Hi', $prev))) {
                $t = $this->after($t);
            }
            if ($t === null || ($this->first !== null && $t > $this->first + SNAPSHOT_GOES_FAR)) {
                return null;
            }
            $this->runs[] = $t;
        }
        return $this->runs[$n - 1];
    }

    public function from(int $t): ?int
    {
        if ($this->first === null || $t <= $this->first) {
            return $this->first;
        }
        $t = snapshotRound($t) - SNAPPLAN_EVERY;
        return $this->from[$t] ??= $this->after($t);
    }

    private function after(int $run): ?int
    {
        $c = snapshotCronAfter($this->cron, $run);
        return $c === null ? null : snapshotRound($c);
    }
}

/** The time in a plan's snapshot name — what snapPlanDoomed() goes by */
function snapshotNameTime(string $name): ?int
{
    $d = DateTime::createFromFormat('!Ymd-Hi', substr($name, -13));
    return $d === false ? null : $d->getTimestamp();
}

/**
 * Puts `goes` on the snapshots of her plans — the run of snapPlanRun() whose retention (snapPlanDoomed()) removes it:
 * with `keep` N the one at place i (the newest is 0) goes with the (N − i)-th run from now, with `max_days` at the first
 * run that finds it older; the earlier counts. Nothing is said where the next run may well leave it:
 *   - the plan is paused, its line in the cron file is missing or another, the place is no target of the plan any more;
 *   - the plan passes a sleeping place by and this one has a disk that can sleep;
 *   - the plan's last run had problems, or the disk was never read or couldn't be;
 *   - a run is due this very minute (SnapshotRuns);
 *   - the snapshot is held, mounted for good, or clones hang on it.
 * $rotational: disk name => has a motor (disks.ini; tests).
 */
function snapshotGoesMark(array $state, int $now, ?array $rotational = null): array
{
    $runner = (array) ($state['plans']['runner'] ?? []);
    if (empty($runner['script']) || empty($runner['enabled']) || ($runner['custom'] ?? null) !== SNAPPLAN_CRON) {
        return $state;
    }
    $rotational ??= array_map(fn (mixed $d): bool => !is_array($d) || ($d['rotational'] ?? '1') !== '0', snapshotDisksByName());
    $unread = [];
    foreach ((array) ($state['btrfs']['devices'] ?? []) as $d) {
        if (empty($d['scanned']) || !empty($d['error'])) {
            $unread[(string) $d['mount']] = true;
        }
    }
    $plans = [];
    foreach ((array) ($state['plans']['plans'] ?? []) as $p) {
        $cron = cronFields((string) ($p['cron'] ?? ''));
        if (!empty($p['enabled']) && $cron && !in_array($p['result'] ?? null, ['failed', 'partly'], true)) {
            $plans[$p['id']] = ['plan' => $p, 'cron' => $cron, 'targets' => array_flip($p['targets'])];
        }
    }
    // the series of each plan on each place, the newest first — counted as snapPlanDoomed() counts them
    $series = [];
    foreach (['zfs', 'btrfs'] as $fs) {
        foreach ((array) ($state[$fs]['snapshots'] ?? []) as $i => $s) {
            $id = ($s['src']['by'] ?? '') === 'plan' ? $s['src']['plan'] : null;
            if ($id === null || !isset($plans[$id]) || !empty($s['docker']) || !empty($s['partner'])) {
                continue;
            }
            $ds = (string) $s['ds'];
            if (!empty($s['detected'])) {
                $unread[$ds] = true;
            }
            $series[$id]["$fs:$ds"][] = [$fs, $i, (string) $s['name'], snapshotNameTime((string) $s['name']), (int) $s['t']];
        }
    }
    $walks = [];
    foreach ($series as $id => $places) {
        ['plan' => $p, 'cron' => $cron, 'targets' => $targets] = $plans[$id];
        foreach ($places as $place => $list) {
            [$fs, $ds] = explode(':', $place, 2);
            if (isset($unread[$ds]) || !snapshotPlanTakes($p, $targets, $fs, $ds)
                || (!empty($p['skip_asleep']) && baseAsleep($fs === 'zfs' ? explode('/', $ds)[0] : basename($ds), $rotational))) {
                continue;
            }
            usort($list, fn (array $a, array $b): int => strcmp(substr($b[2], -13), substr($a[2], -13)));
            // by its creation, not by its name: in the autumn hour that comes twice a name means two times
            $newest = $list[0][4];
            if ($newest > $now) {
                continue;                       // the clock was set back: nothing is known about what comes next
            }
            $ran = snapPlanRan((string) $p['cron'], (int) ($p['last_run'] ?? 0), $now);
            $first = snapshotNextRun($cron, $ran, $newest, $now);
            $stamp = substr($list[0][2], -13);
            $runs = $walks["$id $first $stamp"] ??= new SnapshotRuns($cron, $first, $stamp);
            // the newest is there, the schedule's own word of that run not yet: it is at work, and what is over goes right now
            $working = (int) $list[0][3] > $ran;
            // the age without the gaps the schedule didn't make, as snapPlanDoomed() counts it at that run
            $gaps = !empty($p['max_days']) ? snapPlanGaps(array_map(fn (array $l): int => (int) $l[3], $list), max($now, (int) $first), (string) $p['cron'], (int) $p['max_days']) : [];
            foreach ($list as $at => [, $i, , $made]) {
                $s = $state[$fs]['snapshots'][$i];
                if (!empty($s['holds']) || !empty($s['clones']) || snapshotFixedMounts($s)
                    || ($working && ($at >= (int) $p['keep'] || (!empty($p['max_days']) && $made + $gaps[$at] < $now - (int) $p['max_days'] * 86400)))) {
                    continue;
                }
                $keep = $runs->at(max(1, (int) $p['keep'] - $at));
                $days = !empty($p['max_days']) && $made !== null ? $runs->from($made + $gaps[$at] + (int) $p['max_days'] * 86400) : null;
                if ($keep !== null || $days !== null) {
                    $state[$fs]['snapshots'][$i]['goes'] = $days !== null && ($keep === null || $days < $keep)
                        ? ['t' => $days, 'by' => 'days'] : ['t' => $keep, 'by' => 'keep'];
                }
            }
        }
    }
    return $state;
}

/** Does the plan take this place today: a target of its own, or a dataset below one it takes with everything in it */
function snapshotPlanTakes(array $plan, array $targets, string $fs, string $ds): bool
{
    if (isset($targets["$fs:$ds"])) {
        return true;
    }
    for ($up = $ds; $fs === 'zfs' && !empty($plan['recursive']) && ($cut = strrpos($up, '/')) !== false;) {
        $up = substr($up, 0, $cut);
        if (isset($targets["zfs:$up"])) {
            return true;
        }
    }
    return false;
}

/** disks.ini by disk name */
function snapshotDisksByName(): array
{
    $out = [];
    foreach (readCfg(disksIniFile(), true) as $section => $d) {
        $out[(string) (is_array($d) ? $d['name'] ?? $section : $section)] = $d;
    }
    return $out;
}

// ===================================================================== what isn't in it

/**
 * Puts `without` on the snapshots that leave out something which was already there when they were made:
 *   ZFS     a dataset below whose `creation` is not later, without a snapshot of the same name;
 *   btrfs   hers only (they are of the disk's top folder — where anybody else's was made from isn't known): a subvolume of
 *           an earlier generation. A snapshot holds only an empty folder in its place.
 * What isn't known (a dataset's `born`, a generation) is not claimed. Nothing about Mr. Backupsy's and a partner's.
 */
function snapshotWithoutMark(array $state): array
{
    $below = [];
    foreach ((array) ($state['zfs']['volumes'] ?? []) as $v) {
        if (!is_int($v['born'] ?? null)) {
            continue;
        }
        for ($up = (string) $v['name']; ($cut = strrpos($up, '/')) !== false;) {
            $up = substr($up, 0, $cut);
            $below[$up][] = [(string) $v['name'], $v['born']];
        }
    }
    $there = [];
    foreach ((array) ($state['zfs']['snapshots'] ?? []) as $s) {
        $there[$s['ds']][$s['name']] = true;
    }
    foreach ((array) ($state['zfs']['snapshots'] ?? []) as $i => $s) {
        if (!empty($s['docker']) || !isset($below[$s['ds']]) || in_array($s['src']['lane'] ?? '', ['backup', 'partner'], true)) {
            continue;
        }
        $names = [];
        foreach ($below[$s['ds']] as [$name, $born]) {
            if ($born <= $s['t'] && !isset($there[$name][$s['name']])) {
                $names[] = substr($name, strlen($s['ds']) + 1);
            }
        }
        if ($names) {
            $state['zfs']['snapshots'][$i]['without'] = ['n' => count($names), 'names' => array_slice($names, 0, 3)];
        }
    }
    $inside = [];
    foreach ((array) ($state['btrfs']['devices'] ?? []) as $d) {
        $inside[$d['mount']] = (array) ($d['subs_at'] ?? []);
    }
    foreach ((array) ($state['btrfs']['snapshots'] ?? []) as $i => $s) {
        if (!is_int($s['cgen'] ?? null) || ($s['src']['lane'] ?? '') !== 'hers') {
            continue;
        }
        $names = array_map('strval', array_keys(array_filter($inside[$s['ds']] ?? [], fn (mixed $gen): bool => is_int($gen) && $gen < $s['cgen'])));
        if ($names) {
            $state['btrfs']['snapshots'][$i]['without'] = ['n' => count($names), 'names' => array_slice($names, 0, 3)];
        }
    }
    return $state;
}

// ===================================================================== single files out of it

/**
 * Puts `files` on the ZFS datasets whose snapshots single files can be taken from (Mr. Restori's file browser — the page
 * links there and never reads one itself): a dataset mounted in a share of a pool or array disk — true; one mounted as the
 * place itself holds shares as plain folders — their names. Not the office's share and the backup place, a dataset that
 * isn't mounted, a zvol, a partner's copy. And on a btrfs snapshot his page lists: in the snapshot folder of the settings,
 * among the newest of its disk (he goes by the name). From the mount table and her state: no disk is asked.
 * $mounts: snapshotCoverMounts(), $skip: snapshotCoverSkip(), $dir: the engine's btrfs_snap_dir.
 *
 * @param array<string, string> $mounts
 * @param list<string> $skip
 */
function snapshotFilesMark(array $state, array $mounts, array $skip, string $dir): array
{
    $places = (array) ($state['cover']['places'] ?? []);
    $known = fn (string $share): bool => in_array($share, (array) ($state['cover']['names'] ?? []), true) && !in_array($share, $skip, true)
        && $share[0] !== '.' && preg_match(SNAPSHOT_FILES_SHARE, $share) === 1;
    $files = [];
    foreach ($mounts as $at => $ds) {
        if (preg_match('#^/mnt/([^/]+)/([^/]+)#', (string) $at, $m) && isset($places[$m[1]]) && $known($m[2])) {
            $files[$ds] = true;
        }
    }
    foreach ((array) ($state['cover']['shares'] ?? []) as $s) {
        foreach ((array) ($s['places'] ?? []) as $p) {
            $ds = (string) ($p['ds'] ?? '');
            if (($p['kind'] ?? '') === 'folder' && ($mounts["/mnt/$p[place]"] ?? null) === $ds && $known((string) $s['name']) && ($files[$ds] ?? null) !== true) {
                $files[$ds][] = (string) $s['name'];
            }
        }
    }
    foreach ((array) ($state['zfs']['volumes'] ?? []) as $i => $v) {
        unset($state['zfs']['volumes'][$i]['files']);          // a sleeping pool keeps its last list: what is mounted is known all the same
        if (empty($v['partner']) && isset($files[$v['name']])) {
            $state['zfs']['volumes'][$i]['files'] = $files[$v['name']];
        }
    }
    $of = [];
    foreach ((array) ($state['btrfs']['snapshots'] ?? []) as $i => $s) {
        unset($state['btrfs']['snapshots'][$i]['files']);
        if (is_string($s['path'] ?? null) && dirname($s['path']) === rtrim((string) $s['ds'], '/') . "/$dir") {
            $of[$s['ds']][$i] = basename($s['path']);
        }
    }
    foreach ($of as $names) {
        arsort($names, SORT_STRING);
        foreach (array_slice($names, 0, SNAPSHOT_FILES_LAST, true) as $i => $_) {
            $state['btrfs']['snapshots'][$i]['files'] = true;
        }
    }
    return $state;
}

// ===================================================================== the notes

function snapshotNotesFile(): string
{
    return dirname(snapshotRecordFile()) . '/notes.json';
}

/**
 * The file as it is, its two lists there; null: one she can't read. Opened to others (Unraid's «New Permissions»): hers alone
 * again and read on — a note decides nothing and is only ever shown as text (snapshotNoteOf()); never through a link.
 */
function snapshotNotesRead(): ?array
{
    $file = snapshotNotesFile();
    clearstatcache(true, $file);
    $st = @lstat($file);
    if (!$st) {
        return ['v' => 1, 'zfs' => [], 'btrfs' => []];
    }
    $mine = fn (array|false $st): bool => $st && ($st['mode'] & 0170000) === 0100000 && $st['uid'] === 0 && !($st['mode'] & 0077);
    if (!$mine($st) && snapshotRecordReady() && ($st = @lstat($file)) && ($st['mode'] & 0170000) === 0100000 && $st['nlink'] === 1) {
        @chown($file, 0);                   // her folder is root's alone again: nobody swaps the file for a link now
        @chgrp($file, 0);
        @chmod($file, 0600);
        clearstatcache(true, $file);
        $st = @lstat($file);
    }
    $j = $mine($st) ? readJson($file) : null;
    if ($j === null || ($j['v'] ?? null) !== 1 || !is_array($j['zfs'] ?? []) || !is_array($j['btrfs'] ?? [])) {
        return null;
    }
    return array_merge(['v' => 1, 'zfs' => [], 'btrfs' => []], $j);
}

/**
 * Reads the notes, lets $change work on them and writes them back if it changed something — one at a time (the agent and
 * her jobs are processes of their own). $change: fn (array &$notes): mixed. A file that can't be read is never written over.
 *
 * @return mixed  what $change answers
 */
function snapshotNotesChange(callable $change): mixed
{
    if (!snapshotRecordReady() || ($notes = snapshotNotesRead()) === null) {
        throw new Problem('note_failed', ['detail' => snapshotNotesFile()]);
    }
    @mkdir(RUN_DIR, 0700, true);
    $lock = @fopen(RUN_DIR . '/snapshot-notes.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX)) {
        throw new Problem('note_failed', ['detail' => RUN_DIR . '/snapshot-notes.lock']);
    }
    try {
        $before = $notes = snapshotNotesRead() ?? $notes;
        $answer = $change($notes);
        if ($notes !== $before) {
            writeAtomic(snapshotNotesFile(), jsonEncode(['zfs' => (object) $notes['zfs'], 'btrfs' => (object) $notes['btrfs']] + $notes), 0600, 0, 0);
        }
        return $answer;
    } catch (RuntimeException $e) {
        throw $e instanceof Problem ? $e : new Problem('note_failed', ['detail' => $e->getMessage()]);
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/** What she keeps of a text: one line, no control and no direction-turning characters, at most SNAPSHOT_NOTE_LEN characters */
function snapshotNoteText(string $text): string
{
    if (!mb_check_encoding($text, 'UTF-8')) {
        throw new Problem('bad_request');
    }
    $text = (string) preg_replace('/[\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $text);
    $text = trim((string) preg_replace('/[\s\p{Cc}\x{2028}\x{2029}]+/u', ' ', $text));
    return trim(mb_substr($text, 0, SNAPSHOT_NOTE_LEN, 'UTF-8'));
}

/** Where a snapshot's note lies: [list, key] — null: it has no name that lasts */
function snapshotNoteKey(array $s): ?array
{
    if ($s['fs'] === 'zfs') {
        return preg_match('/^\d{1,20}$/D', (string) ($s['guid'] ?? '')) ? ['zfs', (string) $s['guid']] : null;
    }
    return $s['fs'] === 'btrfs' && is_string($s['path'] ?? null) ? ['btrfs', $s['path']] : null;
}

/**
 * The pools of a note: where its guid is seen now ($seen, by name), and those it was seen in that this look says nothing of
 *
 * @return list<string>
 */
function snapshotNotePools(array $seen, mixed $was): array
{
    $pools = array_keys($seen + array_fill_keys(array_filter((array) $was, 'is_string'), true));
    sort($pools);
    return $pools;
}

/** The note an entry of the file gives this snapshot, or null: a btrfs folder of the same path made later is another one */
function snapshotNoteOf(array $notes, array $s): ?string
{
    $key = snapshotNoteKey($s);
    $e = $key === null ? null : $notes[$key[0]][$key[1]] ?? null;
    if (!is_array($e) || !is_string($e['text'] ?? null) || $e['text'] === '') {
        return null;
    }
    $same = $s['fs'] === 'zfs' || ($e['t'] ?? 0) === 0 || !empty($s['detected']) || $e['t'] === ($s['t'] ?? null);
    $text = $same ? snapshotNoteText($e['text']) : '';
    return $text === '' ? null : $text;
}

/** Puts the notes on the snapshots of her state */
function snapshotNotesMark(array $state): array
{
    $notes = snapshotNotesRead();
    if ($notes === null) {
        return $state;
    }
    foreach (['zfs', 'btrfs'] as $fs) {
        foreach ((array) ($state[$fs]['snapshots'] ?? []) as $i => $s) {
            if (($text = snapshotNoteOf($notes, $s)) !== null) {
                $state[$fs]['snapshots'][$i]['note'] = $text;
            }
        }
    }
    return $state;
}

/**
 * Forgets the notes of snapshots that are gone, by a look begun at $since: btrfs when its disk was read in this very look;
 * ZFS takes on every pool its guid is seen in, strikes out one listed without it, and goes with the last of them. Only what
 * was written before the look began. A btrfs note made before the disk was read (the snapshot known from a mount only)
 * takes on the creation time read now.
 */
function snapshotNotesSweep(array $state, int $since): void
{
    $notes = snapshotNotesRead();
    if ($notes === null || (!$notes['zfs'] && !$notes['btrfs'])) {
        return;
    }
    $listed = $read = $guids = $made = [];
    foreach ((array) ($state['zfs']['pools'] ?? []) as $p) {
        if (empty($p['asleep'])) {
            $listed[(string) $p['name']] = true;
        }
    }
    foreach ((array) ($state['zfs']['snapshots'] ?? []) as $s) {
        $guids[(string) ($s['guid'] ?? '')][(string) ($s['pool'] ?? '')] = true;
    }
    foreach ((array) ($state['btrfs']['devices'] ?? []) as $d) {
        if (empty($d['error']) && (int) ($d['scanned'] ?? 0) >= $since) {
            $read[] = rtrim((string) $d['mount'], '/') . '/';
        }
    }
    foreach ((array) ($state['btrfs']['snapshots'] ?? []) as $s) {
        $made[(string) $s['path']] = empty($s['detected']) ? (int) $s['t'] : 0;
    }
    $sweep = function (array &$notes) use ($since, $listed, $guids, $read, $made): void {
        $old = fn (mixed $e): bool => is_array($e) && is_int($e['at'] ?? null) && $e['at'] < $since;
        foreach ($notes['zfs'] as $guid => $e) {
            if (!is_array($e) || !is_array($e['pools'] ?? null)) {
                continue;
            }
            $there = $guids[(string) $guid] ?? [];
            $pools = snapshotNotePools($there, $old($e) ? array_filter($e['pools'], fn (mixed $p): bool => is_string($p) && !isset($listed[$p])) : $e['pools']);
            if (!$pools) {
                unset($notes['zfs'][$guid]);
            } elseif ($pools !== $e['pools']) {
                $notes['zfs'][$guid]['pools'] = $pools;
            }
        }
        foreach ($notes['btrfs'] as $path => $e) {
            $t = $made[$path] ?? null;
            if ($t > 0 && is_array($e) && ($e['t'] ?? null) === 0) {
                $notes['btrfs'][$path]['t'] = $t;
            } elseif ($old($e) && array_filter($read, fn (string $m): bool => str_starts_with((string) $path, $m)) && ($t === null || ($t > 0 && ($e['t'] ?? null) !== $t))) {
                unset($notes['btrfs'][$path]);
            }
        }
    };
    $after = $notes;
    $sweep($after);
    if ($after !== $notes) {
        try {
            snapshotNotesChange($sweep);
        } catch (Problem $e) {
            logLine('Ms. Snapshotini: could not tidy her notes (' . (string) ($e->params['detail'] ?? '') . ')');
        }
    }
}

/**
 * snapshot.note: the user's words on one snapshot (an empty text takes them away). From her state alone — no look, no
 * command, no disk: the note of a snapshot on a sleeping pool wakes nothing.
 */
function snapshotNote(string $id, string $text, array $seen = []): array
{
    $text = snapshotNoteText($text);
    $state = snapshotKept();
    $s = snapshotIndex($state ?? [])[$id] ?? null;
    if (!$s) {
        throw new Problem('snapshot_gone', ['name' => snapshotShortId($id)]);
    }
    snapshotRefuseOther($s, $seen);
    snapshotRefusePartner($s);
    if (($s['src']['lane'] ?? '') === 'backup') {
        throw new Problem('engine_owns', ['name' => snapshotShortId($id)]);
    }
    $key = empty($s['docker']) ? snapshotNoteKey($s) : null;
    if ($key === null) {
        throw new Problem('bad_request');
    }
    $pools = [];                                        // a copy sent elsewhere keeps the guid: the same note
    foreach ((array) ($state['zfs']['snapshots'] ?? []) as $x) {
        if (snapshotNoteKey($x) === $key) {
            $pools[(string) $x['pool']] = true;
        }
    }
    snapshotNotesChange(function (array &$notes) use ($key, $s, $text, $pools): void {
        [$list, $k] = $key;
        if ($text === '') {
            unset($notes[$list][$k]);
            return;
        }
        if (!isset($notes[$list][$k]) && count($notes['zfs']) + count($notes['btrfs']) >= SNAPSHOT_NOTES_MAX) {
            throw new Problem('note_failed', ['detail' => SNAPSHOT_NOTES_MAX . ' notes are kept at most']);
        }
        $was = (array) ($notes[$list][$k] ?? []);
        $notes[$list][$k] = ['text' => $text, 'at' => time()]
            + ($list === 'zfs' ? ['pools' => snapshotNotePools($pools, $was['pools'] ?? [])] : ['t' => empty($s['detected']) ? (int) $s['t'] : 0]) + $was;
    });
    foreach (['zfs', 'btrfs'] as $fs) {                 // a copy sent elsewhere keeps the guid: the same note
        foreach ((array) ($state[$fs]['snapshots'] ?? []) as $i => $x) {
            if (snapshotNoteKey($x) === $key) {
                unset($state[$fs]['snapshots'][$i]['note']);
                $text === '' || $state[$fs]['snapshots'][$i]['note'] = $text;
            }
        }
    }
    $GLOBALS['snapshot'] = $state;
    writeAtomic(deskFile('snapshot'), jsonEncode($state));
    return ['ok' => true, 'state' => $state];
}

/** A btrfs snapshot's folder renamed, its note with it — under the notes' lock, so no look finds the one without the other */
function snapshotNoteRename(string $from, string $to): bool
{
    $done = null;
    $move = function (array &$notes) use ($from, $to, &$done): void {
        $done = @rename($from, $to);
        if ($done && isset($notes['btrfs'][$from])) {
            $notes['btrfs'][$to] = ['at' => time()] + (array) $notes['btrfs'][$from];
            unset($notes['btrfs'][$from]);
        } elseif ($done) {
            unset($notes['btrfs'][$to]);
        }
    };
    try {
        snapshotNotesChange($move);
    } catch (Problem $e) {
        logLine('Ms. Snapshotini: the note of a renamed snapshot could not be carried along (' . (string) ($e->params['detail'] ?? '') . ')');
    }
    return $done ?? @rename($from, $to);
}
