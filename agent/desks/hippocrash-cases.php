<?php
declare(strict_types=1);

/*
 * Dr. Hippocrash's judgement: pure rules, no server asked (hippocrash-look.php reads it, hippocrash-loss.php says what would be gone).
 *
 * He knows only what the office knows and has seen on a real server: the situations of agent/lib/diskstate.php, judged by the one look
 * all share (agent/lib/disklook.php). Everything else Unraid or ZFS reports is `unknown`: «That I don't know», change nothing, ask. He
 * never says «healthy» — only that nothing stood out —, never which half of a pool is the old one, and never sends anybody to a repair.
 *
 * A patient: an array disk, a parity disk or a pool (its disks under it). Its verdict, the worst of its cases:
 *   bad     needs the user: a disk or device failed, can't be mounted, or Unraid reports something he doesn't know
 *   look    a suspicion: counters that GROW (never how high they stand), sectors that can't be read right now, a device that lacks something, ZFS
 *           counting errors
 *   wait    being built or filled: nothing to do but wait
 *   unseen  not examined: the array isn't running normally, or ZFS gave no answer · asleep: the disk sleeps, he never wakes one
 *   ok      nothing stood out
 * A case: {sit, level, p: what its words need, board: {calm, parts: [[key, letters], …]}|null, kept: since when it is only remembered}. The keys of
 * a board are the office's (disk.stop.*, diskstateBoardParts()); one that begins with «@» is his own (HIPPO_PARTS, lang board.*).
 */

require_once __DIR__ . '/../lib/disklook.php';

const HIPPO_DAYS    = 30;                                  // counters: what they grew in so many days
const HIPPO_LOG_MAX = 40;                                  // steps kept of one counter
const HIPPO_LEVELS  = ['bad', 'look', 'wait', 'unseen', 'asleep', 'ok'];
const HIPPO_FRESH   = 7 * 86400;                           // an array disk's errors, seen coming: so long they are taken as going on
const HIPPO_CRC     = 199;                                 // SMART: on the way to the disk (docs.unraid.net …/diagnostics/udma-crc-errors/)
/** SMART: how many places can't be read RIGHT NOW (they go back to 0 once written anew): any at all is a suspicion, grown or not. All others never go back: only growth says something */
const HIPPO_PENDING = [197];
/** His own sentences, by what they say (as DISKSTATE_PARTS). later: instead of cable and power while Unraid is building something in the array */
const HIPPO_PARTS   = ['crc' => 'wnss', 'wear' => 'wss', 'wear_parity' => 'ws', 'reads' => 'wss', 'reads_parity' => 'ws', 'later' => 'nss', 'later_parity' => 'ns', 'split_old' => 'wnss',
                       'table_changed' => 'sw', 'table_less' => 'sw', 'mark_changed' => 's', 'mark_held' => 'ns', 'table_parity' => 'ws', 'selftest' => 'ss', 'selftest_parity' => 's',
                       // what a bad day needs, put together by hippoFileBoard()
                       'stay' => 'n', 'format' => 'n', 'sheet' => 's', 'head' => 's', 'head_only' => 's', 'head_calm' => 's', 'diag_too' => 's', 'copy' => 's', 'back' => 's', 'ask' => 's', 'exam_first' => 's', 'exam_more' => 's', 'exam_ask' => 's', 'hope' => 'ww', 'stay_op' => 'n', 'safe_op' => 's', 'back_op' => 's', 'lag' => 's', 'lag_later' => 's', 'lag_stuck' => 's',
                       // … and what «Investigate» found (hippoWhyBoard())
                       'why_first' => 's', 'why_marks' => 'n', 'why_type' => 'ss', 'why_type_luks' => 'ss', 'why_type_back' => 's', 'why_log' => 'n', 'why_log_copy' => 'ss', 'why_hold' => 'n', 'why_copy' => 's', 'why_direct' => 's', 'why_ask' => 's', 'why_restart' => 's', 'why_table' => 'n', 'why_free' => 'ss', 'why_members' => 'n', 'why_cable' => 'ss', 'why_cables' => 's',
                       'why_others' => 's', 'why_empty' => 's', 'copy_first' => 's'];
/** The boards' sentences that say: leave the array running, or copy first — what can be read there now may be out of reach once it is stopped … */
const HIPPO_HOLDS   = ['@stay', '@copy', '@table_changed', '@table_less', '@mark_changed', '@mark_held', '@why_hold', '@why_copy', 'bare', 'last', 'btrfs', 'array', 'exposed'];
/** … and those whose way goes through stopping it, restarting the server or switching it off. So the first ones come before these, on every page (hippoTurn()) */
const HIPPO_STOPS   = ['@back_op', '@why_type', '@why_type_luks', '@why_restart', '@why_free', '@why_direct', '@why_cable', '@why_cables', '@lag', 'gone', 'check', 'retyped', 'locked', 'split', 'shrunk', 'shrunk_zfs', 'overrun', 'hands', 'hands_all', 'hands_unknown'];
/** What a device that failed in this way asks for: a suspicion, not a hand */
const HIPPO_LOOK    = ['returned', 'errors', 'checksums', 'log', 'aside'];

/** What Unraid's own files (RAM) say, whether a disk sleeps or not: judged anew at every look, never only remembered */
const HIPPO_BY_RAM = ['crc', 'wear', 'reads', 'away', 'disabled', 'unbuilt', 'exposed', 'beside', 'overrun', 'parity_off', 'parity_gone'];

/** What his disk file says (hippocrash-file.php): read in an examination alone. _lost: gone, and there is no good copy · table_lag: it is there, and only the server doesn't know · table_asked: another one, and an older version didn't ask where it leads · table_less: another one that leads to the same files, and has lost a partition of the record · head_other: a whole header, but not this disk's · head_half: one of its two copies is broken, the disk still opens */
const HIPPO_FILE_CASES = ['table_gone', 'table_lost', 'table_changed', 'table_lag', 'table_asked', 'table_less', 'mark_gone', 'mark_changed', 'head_gone', 'head_lost', 'head_other', 'head_half'];
/** It is there and well as far as anybody knows, and only can't be mounted or opened: an examination may find out why — reading it takes nothing from it (hippoExamBar()) */
const HIPPO_CLOSED = ['lost', 'lost_place', 'unsure', 'locked'];
/** What everybody sees of such a disk: it can't be mounted or opened (HIPPO_SHUT), it is missing in its pool (HIPPO_OUT). With the cause known that is a sentence, no advice of its own (hippoOneAdvice()) */
const HIPPO_SHUT = [...HIPPO_CLOSED, 'gone'];
const HIPPO_OUT  = ['bare', 'last', 'reserve', 'btrfs', 'returned', 'shrunk'];

/** SMART: the disk itself — the same values as the Night Watchman's (docs.unraid.net …/monitor-performance/smart-reports-and-disk-health/) */
function hippoWear(): array
{
    return array_keys(array_filter(WA_SMART_GROWS));
}

// ===================================================================== counters

/**
 * A counter's steps [[time, value], …] with today's value: the first one is what it grew from. A value that fell is another counter (a new
 * firmware, a reset): it starts anew. Steps older than HIPPO_DAYS go, the last of them stays as the start.
 *
 * @return list<array{0: int, 1: int}>
 */
function hippoCount(array $log, int $value, int $now): array
{
    $log = hippoSteps($log, $now);
    $last = $log[count($log) - 1] ?? null;
    if ($last === null || $value < $last[1]) {
        return [[$now, $value]];
    }
    if ($value > $last[1]) {
        $log[] = [$now, $value];
    }
    return count($log) > HIPPO_LOG_MAX ? [$log[0], ...array_slice($log, 1 - HIPPO_LOG_MAX)] : $log;
}

/**
 * Unraid's count of a disk's errors begins at 0 with every array start: what all runs added since his first look, as steps. $raw: its count now, $was: at
 * the last look (null: never looked — nobody knows when those came: hippoFacts() `found`)
 *
 * @return list<array{0: int, 1: int}>
 */
function hippoErrors(array $log, int $raw, ?int $was, int $now): array
{
    $log = hippoSteps($log, $now) ?: [[$now, 0]];
    return hippoCount($log, $log[count($log) - 1][1] + ($was === null ? 0 : ($raw < $was ? $raw : $raw - $was)), $now);
}

/** @return list<array{0: int, 1: int}> in exactly their shape, a time ahead put to now, those before the last HIPPO_DAYS but one gone */
function hippoSteps(array $log, int $now): array
{
    $log = array_map(fn (array $s): array => [min($s[0], $now), $s[1]], array_values(array_filter($log, fn ($s) => is_array($s) && is_int($s[0] ?? null) && is_int($s[1] ?? null))));
    while (count($log) > 1 && $log[1][0] <= $now - HIPPO_DAYS * 86400) {
        array_shift($log);
    }
    return $log;
}

/** What it grew in the last HIPPO_DAYS: n, since the first step · from: watched since · v: its value now — null without a reading */
function hippoGrew(?array $log, int $now): ?array
{
    $log = hippoSteps($log ?? [], $now);
    return $log ? ['n' => $log[count($log) - 1][1] - $log[0][1], 'since' => $log[1][0] ?? null, 'from' => $log[0][0], 'v' => $log[count($log) - 1][1]] : null;
}

/** What he follows of one SMART reading (waSmart()): v — the raw values of WA_SMART_GROWS, NVMe's media errors —, failing: what the disk itself says it fails now */
function hippoSmart(?array $s): ?array
{
    if ($s === null) {
        return null;
    }
    $v = [];
    foreach ((array) ($s['attributes'] ?? []) as $a) {
        if (isset(WA_SMART_GROWS[$a['id'] ?? 0]) && preg_match('/^\s*(\d{1,15})/', (string) ($a['raw'] ?? ''), $m)) {
            $v[(string) $a['id']] = (int) $m[1];
        }
    }
    if (is_int($s['nvme']['media_errors'] ?? null)) {
        $v['media'] = $s['nvme']['media_errors'];
    }
    $fails = array_filter((array) ($s['problems'] ?? []), fn ($x) => in_array($x['key'] ?? '', ['failing', 'nvme_warning', 'nvme_spare'], true));
    return ['read' => is_int($s['read'] ?? null) ? $s['read'] : null, 'v' => $v,
            'failing' => array_values(array_map(fn (array $x): string => (string) ($x['name'] ?? ['nvme_warning' => 'Critical Warning', 'nvme_spare' => 'Available Spare'][$x['key']] ?? $x['key']), $fails))];
}

// ===================================================================== patients

/**
 * Every patient, those that need the user first. $f, what hippoFacts() read (or a test made up):
 *   now, ready: is anything to be judged (diskstateReady()) · disks: disks.ini by section · building: waBuilding() · parity: waParity()
 *   look: diskLook()|null · first: since when something can't be mounted · pools: name => waPoolRedundancy()'s row
 *   gone: parity places that had a disk within HIPPO_DAYS and have none => {id, t} · ids: place => the serial last seen there (a disk Unraid started without has none any more)
 *   away: places whose device Unraid still names and the server no longer has · fresh: places whose error count grew since the array was started, within HIPPO_FRESH
 *   found: place => {t, n, over}: errors Unraid had counted before his first look · known: member key => {t, ok}: a pool that shrank or may show an old state, since when, and
 *   whether the user answered · smart: place => hippoSmart() · counts: key => steps · before: his patients of the last look, by name
 *   why: hippoWhyKept(), why_runs: is one at work now · file: hippoFileNow() · tests: hippoTests() · boot: this start of the server · kernel: place => hippoKernel()
 *
 * @return list<array<string, mixed>>
 */
function hippoPatients(array $f): array
{
    $out = [];
    $f['faults'] = hippoFaults($f);
    foreach ($f['disks'] as $section => $d) {
        $name = (string) ($d['name'] ?? $section);
        $type = (string) ($d['type'] ?? '');
        if (!preg_match('/^[\w.~-]{1,64}$/D', $name)) {
            continue;
        }
        if (in_array($type, ['Parity', 'Data'], true)) {
            if (diskstateAssigned($d)) {             // else an empty place
                $out[] = hippoPatient($f, $name, $type === 'Parity' ? 'parity' : 'data', $d, [$name => $d]);
            } elseif ($type === 'Parity' && $f['ready'] && isset($f['gone'][$name])) {
                $out[] = hippoParityGone($name, $f['gone'][$name]);
            }
        } elseif ($type === 'Cache' && isset($d['fsStatus']) && !str_contains($name, '~')) {
            // «cache2» is cache's second disk — unless it is a pool of its own, which has a status of its own
            $places = array_filter(diskstatePlacesOf($name, $f['disks']), fn (array $x, string $n): bool => $n === $name || str_contains($n, '~') || !isset($x['fsStatus']), ARRAY_FILTER_USE_BOTH);
            $out[] = hippoPatient($f, $name, 'pool', $d, $places);
        }
    }
    // those that stand out first: a dead disk Unraid shows green, then those whose boards say so themselves (hippoTurn()); the rest as Unraid lists them (usort is stable)
    $held = array_filter($out, fn (array $p): bool => $p['kind'] !== 'parity' && array_filter($p['cases'], fn (array $c): bool => hippoBoardSays($c, HIPPO_HOLDS)) !== []);
    $at = fn (array $p): int => match (true) {
        $p['verdict'] !== 'bad' => 6 + (int) array_search($p['verdict'], ['look', 'wait', $p['verdict']], true),
        in_array('exposed', array_column($p['cases'], 'sit'), true) => 0,
        default => hippoTurn(array_filter($p['cases'], fn (array $c): bool => $c['level'] === 'bad'), $held !== []),
    };
    usort($out, fn (array $a, array $b): int => $at($a) <=> $at($b));
    return array_map(fn (array $p): array => hippoCopyFirst($p, array_values(array_diff(array_column($held, 'name'), [$p['name']]))), $out);
}

/** Does the board of this case, as it stands in the end, have one of these sentences */
function hippoBoardSays(array $c, array $keys): bool
{
    return array_intersect($keys, array_column($c['board']['parts'] ?? [], 0)) !== [];
}

/**
 * Whose turn it is among those that need the user now, by what their boards say: where a wrong hand costs data (no calm board) the one nothing runs on any more comes first — but never one whose way is to stop the array while another one
 * says to leave it running or to copy first ($held: there is such a one)
 */
function hippoTurn(array $cases, bool $held): int
{
    $holds = array_filter($cases, fn (array $c): bool => hippoBoardSays($c, HIPPO_HOLDS));
    $grave = array_filter($cases, fn (array $c): bool => empty($c['board']['calm']));
    return match (true) {
        $holds !== [] => array_filter(array_intersect_key($grave, $holds), 'hippoStands') ? 1 : 2,
        $held && array_filter($cases, fn (array $c): bool => hippoBoardSays($c, HIPPO_STOPS)) !== [] => 3,
        $grave !== [] => array_filter($grave, 'hippoStands') ? 1 : 4,
        default => 5,
    };
}

/** Before a patient's board sends the user to stop the array: whose files have to be copied first ($first: those patients) */
function hippoCopyFirst(array $p, array $first): array
{
    foreach ($p['cases'] as $i => $c) {
        $parts = array_values(array_filter($c['board']['parts'] ?? [], fn (array $x): bool => $x[0] !== '@copy_first'));             // (a case that was kept has it from then)
        $at = array_keys(array_intersect(array_column($parts, 0), HIPPO_STOPS))[0] ?? null;
        if ($at !== null) {
            array_splice($parts, $at, 0, $first === [] ? [] : [['@copy_first', HIPPO_PARTS['copy_first']]]);
            $p['cases'][$i]['board']['parts'] = $parts;
            $p['cases'][$i]['p'] = ($first === [] ? [] : ['first' => $first]) + array_diff_key($c['p'], ['first' => 1]);
        }
    }
    return $p;
}

/** Is it for this case that nothing runs on that disk any more. Of what his disk file says he knows better: as long as the server works with the disk, or it is open, all its files are there */
function hippoStands(array $c): bool
{
    return !in_array($c['sit'], HIPPO_FILE_CASES, true) || !empty($c['p']['after']) || !empty($c['p']['shut']);
}

/** One of them: $places are its disks (itself, or the pool's) */
function hippoPatient(array $f, string $name, string $kind, array $d, array $places): array
{
    $now = $f['now'];
    $was = $f['before'][$name] ?? null;
    $asleep = (bool) array_filter($places, 'diskAsleep');
    $build = $f['building'][$name] ?? null;
    $row = $f['pools'][$name] ?? null;
    $size = fn (array $x): ?int => (num((string) ($x['size'] ?? '')) ?: num((string) ($x['sizeSb'] ?? ''))) * 1024 ?: null;
    $p = ['name' => $name, 'kind' => $kind, 'size' => $kind === 'pool' ? (num((string) ($d['fsSize'] ?? '')) * 1024 ?: null) : $size($d), 'fs' => $kind === 'parity' ? '' : (string) ($d['fsType'] ?? ''),
          'id' => diskstateId($d) ?: ($f['ids'][$name] ?? ''), 'asleep' => $asleep, 'verdict' => 'ok', 'build' => $build, 'cases' => []];
    if ($kind === 'pool') {
        $p += ['layout' => $row !== null && empty($row['unread']) ? (string) $row['layout'] : (string) ($was['layout'] ?? ''), 'members' => []];
        foreach ($places as $n => $x) {
            $p['members'][] = ['name' => (string) $n, 'id' => diskstateId($x), 'size' => $size($x), 'gone' => ($x['device'] ?? '') === '', 'asleep' => diskAsleep($x), 'part' => explode('~', rtrim((string) $n, '0..9'))[1] ?? ''];
        }
    }
    $p['smart'] = array_filter(array_map(fn (string $n) => hippoSmartRow($f, $n, $places[$n]), array_combine(array_map('strval', array_keys($places)), array_map('strval', array_keys($places)))));

    // a file system nobody could ask now (it sleeps, or ZFS didn't answer): what was wrong with it stands, as of then
    $seen = $f['ready'] && ($kind === 'parity' || in_array($name, $f['look']['pools'] ?? [], true) || !in_array(diskstatePlain($p['fs']), ['zfs', 'btrfs'], true) || ($d['fsStatus'] ?? '') !== 'Mounted');
    $p['cases'] = match (true) {
        $f['ready'] => [...hippoLookCases($f, $name, $kind), ...hippoUnknown($f, $name, $kind, $d, $places)],
        ($f['phase'] ?? '') === 'toomany' && $kind !== 'pool' => hippoUnknown($f, $name, $kind, $d, $places),       // the array doesn't start: that much its disks do say
        default => [],
    };
    foreach ($kind === 'pool' && $f['ready'] ? array_intersect(array_map('strval', array_keys($places)), $f['away'] ?? []) : [] as $n) {
        // unless ZFS or btrfs says so already — errors counted on it say less: they never take its place
        if (!in_array($n, array_map(fn (array $c): string => (string) ($c['p']['name'] ?? ''), array_filter($p['cases'], fn (array $c): bool => $c['level'] === 'bad')), true)) {
            $p['cases'][] = hippoAway($n, diskstateId($places[$n]), $name);
        }
    }
    if (!$seen) {
        foreach ((array) ($was['cases'] ?? []) as $c) {
            if (isset($c['sit'], $c['level']) && !in_array($c['sit'], [...HIPPO_BY_RAM, ...HIPPO_FILE_CASES, 'selftest'], true) && !in_array($c['sit'], array_column($p['cases'], 'sit'), true)) {
                $p['cases'][] = ['kept' => $c['kept'] ?? $was['looked'] ?? $now] + $c;
            }
        }
    }
    $p['looked'] = $seen && !$asleep ? $now : ($was['looked'] ?? null);
    foreach ($places as $n => $x) {
        array_push($p['cases'], ...hippoCounters($f, (string) $n, $x, $name, $kind, $p['cases'], hippoNoReserve($f, $p, $d)), ...hippoFiled($f, (string) $n, $x, $name, $kind));
    }
    if ($kind === 'pool' && ($t = hippoFewer($f, $name)) !== null) {
        $p['fewer'] = $t;
    }
    $at = array_flip(HIPPO_LEVELS);
    $p['cases'] = hippoWhyCases($f, $name, hippoExamFirst($f, hippoOneAdvice($p['cases']), $places), array_values(array_map('strval', array_column($f['look']['unmount'] ?? [], 'n'))));
    $held = array_filter($p['cases'], fn (array $c): bool => hippoBoardSays($c, HIPPO_HOLDS)) !== [];
    $turn = fn (array $c): array => [$at[$c['level']], hippoTurn([['board' => ['calm' => false] + (array) $c['board']] + $c], $held)];          // (calm or not: within one patient the level says it)
    usort($p['cases'], fn (array $a, array $b): int => $turn($a) <=> $turn($b));
    // nothing can be told: before «nothing stood out», after everything that is known
    $quiet = match (true) {
        $build !== null => 'wait',
        !$f['ready'] => 'unseen',
        $asleep => 'asleep',
        $row !== null && !empty($row['filling']) => 'wait',
        !$seen, $kind !== 'parity' && ($d['fsStatus'] ?? '') !== 'Mounted' => 'unseen',
        default => 'ok',
    };
    $worst = $p['cases'][0]['level'] ?? 'ok';
    $p['verdict'] = $at[$worst] < $at[$quiet] ? $worst : $quiet;
    return $p;
}

/** What the one look all share found on this patient (agent/lib/disklook.php), as cases */
function hippoLookCases(array $f, string $name, string $kind): array
{
    $look = $f['look'] ?? ['unmount' => [], 'members' => []];
    $rows = [];
    if (($x = $look['unmount']["disk:$name"] ?? null) !== null) {
        $age = $f['now'] - min($f['now'], (int) ($f['first']["disk:$name|{$x['id']}"] ?? $f['now']));
        $rows[] = [$x, $age];
    }
    $mine = array_filter($look['members'], fn (array $x): bool => ($x['pool'] ?? null) === $name);
    // a pool that may run on an old state: that alone says what to do (diskstateBoard())
    $split = in_array('split', array_column($mine, 'sit'), true);
    $out = [];
    foreach ($mine as $key => $x) {
        $known = $f['known'][$key] ?? [];
        if ($x['sit'] === 'shrunk' && !empty($known['ok'])) {
            continue;                       // the user wanted it so (or nobody said otherwise for HIPPO_SPLIT days): a quiet line, hippoFewer()
        }
        if ($x['sit'] === 'split' && $f['now'] - (int) ($known['t'] ?? $f['now']) >= HIPPO_SPLIT * 86400) {
            // it never goes by itself: newer files may still lie on the other disk. «Stop the array» would be no advice any more
            $out[] = ['sit' => 'split', 'level' => 'look', 'p' => ['name' => $x['n'], 'id' => $x['id'], 'pool' => $name, 'fs' => $x['fs'], 'stale' => true, 'since' => (int) $known['t']],
                      'board' => ['calm' => true, 'parts' => hippoBoard('split_old', [])]];
            continue;
        }
        $rows[] = [($split && !in_array($x['sit'], ['split', 'gone', 'bare'], true) ? ['split' => true] : []) + $x, 0];
    }
    foreach ($rows as [$x, $age]) {
        $p = ['name' => $x['n']] + array_filter(array_diff_key($x, ['n' => 1, 'busy' => 1]), fn ($v) => $v !== false && $v !== []);
        $board = diskstateBoard($p);
        $level = match (true) {
            !empty($x['busy']) || (!empty($x['filling']) && !in_array($x['sit'], ['bare', 'gone', 'split', 'aside'], true)) => 'wait',      // the user is at it, or it is being filled
            in_array($x['sit'], HIPPO_LOOK, true) => 'look',
            default => diskstateRank($x['sit'], $age) > 0 ? 'bad' : 'look',
        };
        $out[] = ['sit' => $x['sit'], 'level' => $level, 'p' => $p, 'board' => $board === null ? null : ['calm' => $board['calm'], 'parts' => diskstateBoardParts($board)]];
    }
    return $out;
}

/** What Unraid or ZFS reports and none of the known situations is: said as it is, with no advice but to change nothing and ask */
function hippoUnknown(array $f, string $name, string $kind, array $d, array $places): array
{
    $id = diskstateId($d) ?: ($f['ids'][$name] ?? '');
    $case = fn (string $level, array $p): array => ['sit' => 'unknown', 'level' => $level, 'p' => ['name' => $name, 'id' => $id] + $p, 'board' => hippoUntried()];
    if ($kind !== 'pool') {
        $status = (string) ($d['status'] ?? '');
        if (isset($f['look']['unmount']["disk:$name"])) {
            return [];
        }
        // known as soon as it was recorded on a real server (DISKSTATE_ARRAY_TRIED). A green disk may be dead: `exposed`, `away`
        $away = in_array($name, $f['away'] ?? [], true);
        $fresh = [...($f['fresh'] ?? []), ...($f['away'] ?? [])];
        $is = diskstateArrayDisk($name, $f['disks'], $f['building'], $fresh, $f['faults'] ?? []);
        if ($is === null && $away && $f['ready']) {
            return [hippoAway($name, $id, $name, true)];
        }
        if ($is === null && ($status === 'DISK_OK' || !$f['ready'] || isset($f['building'][$name]))) {
            return [];
        }
        $p = ['what' => 'status', 'status' => $status] + (in_array($name, $f['parity']['emulated'] ?? [], true) ? ['emulated' => true] : []);
        if ($id === '') {                   // nobody knows its serial: which ones it is not
            $there = array_filter($f['disks'], fn (array $x): bool => in_array($x['type'] ?? '', ['Parity', 'Data'], true) && ($x['device'] ?? '') !== '');
            $p['others'] = array_slice(array_values(array_map(fn (array $x): string => trim(($x['name'] ?? '') . ' ' . diskstateId($x)), $there)), 0, 40);
        }
        if ($is === 'beside') {             // no board of its own: what the other one's says comes first
            return [['sit' => 'beside', 'level' => 'bad', 'p' => ['name' => $name, 'id' => $id, 'array' => true, 'with' => diskstateExposed($f['disks'], $fresh, $f['parity'])] + $p, 'board' => null]];
        }
        $sit = diskstateArrayTried($is, $f['tried'] ?? DISKSTATE_ARRAY_TRIED);
        if ($sit === 'unknown') {
            $with = array_values(array_unique(array_filter([...$fresh, ...($f['building'] ? [] : $f['faults'] ?? [])], fn (string $n): bool => in_array($f['disks'][$n]['type'] ?? '', ['Data', 'Parity'], true))));
            return [$case('bad', ($f['building'] && $with ? ['what' => 'building'] : []) + $p + ($with ? ['with' => $with] : []))];
        }
        $known = diskstateBoard(['sit' => $sit, 'id' => $id, 'array' => true]);
        return [['sit' => $sit, 'level' => 'bad', 'p' => ['name' => $name, 'id' => $id, 'array' => true] + ($away ? ['gone' => true] : []) + $p, 'board' => $known === null ? null : ['calm' => $known['calm'], 'parts' => diskstateBoardParts($known)]]];
    }
    if (!array_filter($places, fn (array $x): bool => ($x['device'] ?? '') !== '')) {
        return [$case('bad', ['what' => 'nodisk'])];
    }
    // ZFS counts errors on devices it still works with, or knows of damaged files
    $z = $f['look']['zfs_errors'][$name] ?? null;
    return $z === null ? [] : [$case('look', $z['files'] > 0 ? ['what' => 'zfs_files', 'n' => $z['files']] : ['what' => 'zfs_devs', 'devs' => implode(', ', array_slice($z['devs'], 0, 8)), 'needed' => $z['needed']])];
}

/** «That I don't know»: its board */
function hippoUntried(): array
{
    return ['calm' => false, 'parts' => diskstateBoardParts(diskstateBoard(['sit' => 'unknown']) ?? ['calm' => false, 'say' => [], 'more' => []])];
}

/** Sentences of his own (HIPPO_PARTS) with the office's around them: the diagnostics first, whom to ask last */
function hippoBoard(string $own, array $more): array
{
    return [['diag', DISKSTATE_PARTS['diag']], ["@$own", HIPPO_PARTS[$own]], ...array_map(fn (string $k): array => [$k, DISKSTATE_PARTS[$k]], [...$more, 'always'])];
}

/** Unraid still shows the disk, and the server no longer has its device: that much is sure; what to do then was recorded only where nothing protects it (`exposed`) */
function hippoAway(string $place, string $id, string $name, bool $array = false): array
{
    return ['sit' => 'away', 'level' => 'bad', 'p' => ['name' => $place, 'id' => $id, 'pool' => $name] + ($array ? ['array' => true] : []), 'board' => hippoUntried()];
}

/**
 * What one disk's counters say: grew — its SMART values, how much in HIPPO_DAYS · since · pending — sectors it can't read right now (HIPPO_PENDING) · failing — what it says
 * itself · crc, reads — {n, since}, reads also {n, start | before}: counted before his first look
 */
function hippoSigns(array $f, string $place, array $d): array
{
    $id = diskstateId($d);
    $grew = fn (string $k): ?array => $id === '' ? null : (($g = hippoGrew($f['counts']["smart:$id:$k"] ?? null, $f['now'])) !== null && $g['n'] > 0 ? $g : null);
    $keys = [...array_map('strval', hippoWear()), 'media'];
    $wear = array_filter(array_combine($keys, array_map($grew, $keys)));
    $found = $f['found'][$place] ?? null;
    return ['grew' => array_map(fn (array $g): int => $g['n'], $wear), 'since' => $wear ? min(array_column($wear, 'since')) : null,
            'pending' => array_filter(array_intersect_key($f['smart'][$place]['v'] ?? [], array_flip(array_map('strval', HIPPO_PENDING)))),
            'failing' => $f['smart'][$place]['failing'] ?? [], 'crc' => $grew((string) HIPPO_CRC),
            'reads' => $grew('errors') ?? ($found !== null && $found['t'] > $f['now'] - HIPPO_DAYS * 86400 ? ['n' => $found['n']] + (empty($found['over']) ? ['start' => true] : ['before' => true]) : null)];
}

/**
 * The array's disks that work and show a fault: errors lately, sectors they can't read, their own warning, or gone from the server. Whoever rebuilds another
 * disk must read every one of them whole
 *
 * @return list<string>
 */
function hippoFaults(array $f): array
{
    return array_values(array_filter(array_map('strval', array_keys($f['disks'])), function (string $n) use ($f): bool {
        $d = $f['disks'][$n];
        if (!in_array($d['type'] ?? '', ['Data', 'Parity'], true) || !diskstateAssigned($d) || ($d['status'] ?? '') !== 'DISK_OK') {
            return false;
        }
        $s = hippoSigns($f, $n, $d);
        return in_array($n, $f['away'] ?? [], true) || in_array($n, $f['fresh'] ?? [], true) || $s['grew'] || $s['pending'] || $s['failing'] || $s['reads'] !== null;
    }));
}

/** Nothing would make up for this patient if it failed now — as far as is known */
function hippoNoReserve(array $f, array $p, array $d): bool
{
    $row = $f['pools'][$p['name']] ?? null;
    return match ($p['kind']) {
        'parity' => false,                  // no file lies on it
        'data'   => !$f['parity']['left'],
        default  => $row !== null && empty($row['unread']) ? $row['tolerates'] === 0 : !in_array(diskstatePlain((string) ($d['fsType'] ?? '')), ['zfs', 'btrfs'], true),
    };
}

/** Since when a pool runs with a disk less, once the user has answered it or a month has gone by (hippoLookCases()): a quiet line */
function hippoFewer(array $f, string $name): ?int
{
    foreach ($f['look']['members'] ?? [] as $key => $x) {
        if (($x['pool'] ?? null) === $name && $x['sit'] === 'shrunk' && !empty($f['known'][$key]['ok'])) {
            return (int) ($f['known'][$key]['t'] ?? $f['now']);
        }
    }
    return null;
}

/** The counters of one disk that say something, as cases. $has: the patient's cases so far, $bare: nothing would make up for it (hippoNoReserve()) */
function hippoCounters(array $f, string $place, array $d, string $name, string $kind, array $has, bool $bare): array
{
    $id = diskstateId($d);
    $out = [];
    $sits = array_column($has, 'sit');
    $building = $kind !== 'pool' && $f['building'];
    $case = function (string $sit, array $p, string $level = 'look') use (&$out, $place, $id, $name, $kind, $building): void {
        $own = $sit . ($kind === 'parity' && isset(HIPPO_PARTS[$sit . '_parity']) ? '_parity' : '');
        // whoever is sent to a cable: which disk it is, and a pool isn't started without one of its disks (diskstateBoard()) — and nobody while Unraid is building
        $parts = $building ? hippoBoard($kind === 'parity' ? 'later_parity' : 'later', []) : hippoBoard($own, [$id !== '' ? 'hands' : 'hands_unknown', ...($kind === 'pool' ? ['start'] : [])]);
        $out[] = ['sit' => $sit, 'level' => $level, 'p' => ['name' => $place, 'id' => $id, 'pool' => $name] + ($kind === 'pool' ? [] : ['array' => true]) + $p, 'board' => ['calm' => true, 'parts' => $parts]];
    };
    $s = hippoSigns($f, $place, $d);
    if ($s['crc'] !== null) {
        $case('crc', ['n' => $s['crc']['n'], 'since' => $s['crc']['since']]);
    }
    if ($s['grew'] || $s['pending'] || $s['failing']) {
        $case('wear', ['grew' => $s['grew'], 'pending' => $s['pending'], 'failing' => array_slice($s['failing'], 0, 5)] + ($s['since'] !== null ? ['since' => $s['since']] : []),
            $s['failing'] && $bare && !in_array('exposed', $sits, true) ? 'bad' : 'look');
    }
    // Unraid's own count. Of a disk that has a board of the array's own (out of service, unprotected with errors …) it says nothing new
    if ($s['reads'] !== null && $f['ready'] && !in_array($place, $f['parity']['emulated'] ?? [], true) && !array_intersect($sits, ['exposed', 'overrun', 'beside', 'parity_off', 'away'])
        && !($building && in_array('unknown', $sits, true))) {
        $case('reads', array_diff_key($s['reads'], ['v' => 1, 'from' => 1]));
    }
    return $out;
}

/**
 * What the last examination found on one disk (hippoFileNow(), $f['file']) and its last self-test ($f['tests']): said as long as it is so, whether the disk sleeps or not. `after`: the server
 * doesn't work with the disk any more — before that not restarting saves everything. One case a disk: with the table gone, what is wrong with its header is a sentence there (p.head). A table written back is no case: the disk is well, and
 * what comes next stands with the operation (hippoOpPublic()). Nor is one on a disk Unraid builds anew (`wait`), or another one that leads to the same files (`alike`)
 */
function hippoFiled(array $f, string $place, array $d, string $name, string $kind): array
{
    $x = $f['file'][$place] ?? null;
    $e = $x['e'] ?? null;
    $out = [];
    $p = ['name' => $place, 'id' => diskstateId($d), 'pool' => $name] + ($kind === 'pool' ? [] : ['array' => true]);
    $head = $x['head'] ?? null;
    $kept = in_array($head, ['gone', 'other'], true) || $head === 'half' && !empty($e['head']);
    $todo = $x['todo'] ?? null;
    $sit = match (true) { $todo === 'wait', ($x['state'] ?? '') === 'lag' && $kind === 'parity' => '', default => $x['state'] ?? '' };
    $sit = match ($sit) {
        'gone'    => ($e['table'] ?? null) === null ? 'table_lost' : 'table_gone',
        'changed' => 'table_changed',
        'lag'     => 'table_lag',
        'asked'   => 'table_asked',
        'alike'   => hippoLacks($e) !== [] ? 'table_less' : ($head === null ? null : "head_$head"),
        'mark'    => !empty($x['part']) ? 'mark_gone' : 'mark_changed',
        default   => $head === null ? null : "head_$head",
    };
    if ($sit !== null) {
        $of = explode('_', $sit)[0];
        $after = $of === 'head' ? empty($x['open']) : (($x['state'] === 'gone') ? !empty($x['after']) : empty($x['d']['up']) && !in_array($sit, ['table_lag', 'table_asked', 'table_less'], true));
        $t = match ($of) { 'head' => $e['torn']['t'], 'mark' => $e['mark']['t'], default => $x['state'] === 'gone' ? $e['gone']['t'] ?? null : $e['new']['t'] ?? null };
        $p += ($after && $sit !== 'head_half' ? ['after' => true] : []) + (is_int($t) ? ['since' => $t] : [])
            + ['seen' => (int) ($of === 'head' ? $e['head']['t'] ?? 0 : $e['table']['last'] ?? $e['table']['t'] ?? 0)]
            + ($of !== 'head' && $head !== null && $head !== 'half' ? ['head' => $head] : []) + ($sit === 'mark_changed' && !empty($x['held']) ? ['held' => true] : [])
            + ($sit === 'table_lost' && is_int($e['gone']['at'] ?? null) && ($e['psize'] ?? 0) > 0 ? ['at' => $e['gone']['at'], 'bytes' => $e['psize']] : [])
            + ($sit === 'table_less' ? ['less' => hippoLacks($e)] + (!empty($e['boots']) ? ['boots' => true] : []) : [])
            + ($sit === 'table_gone' && ($x['table'] ?? null) === 'other' ? ['other' => true] : [])
            + ($x['state'] === 'gone' && in_array($todo, ['sheet', 'forum', 'examine'], true) && is_string($x['cant'] ?? null) ? ['cant' => $x['cant']] : []);
        // a restart would take the files of every disk with it that only the server still knows: those first — and one nobody has examined is examined
        $first = $sit === 'table_lag' ? hippoRestartRuns($f['file']) : [];
        $way = hippoRestartWay($f['file'], $first);
        $x['more'] = $first ? in_array('exam', $way, true) : $x['more'] ?? false;
        $p += $first ? ['first' => $first] : [];
        // … a partition that is missing on a disk Unraid starts from may be the one it starts from
        $calm = in_array($sit, ['table_lag', 'table_asked', 'head_half'], true) || $sit === 'table_less' && empty($e['boots']) || in_array($sit, ['table_changed', 'mark_changed', 'head_other'], true) && ($kind === 'parity' || ($sit === 'head_other' ? $after : !$after));
        $out[] = ['sit' => $sit, 'level' => $calm ? 'look' : 'bad', 'p' => $p, 'board' => ['calm' => $calm, 'parts' => hippoFileBoard($sit, $kind, $after, !empty($x['way'][$of === 'mark' ? 'marks' : $of]), $kept, !empty($x['held']), $todo, !empty($x['more']), $first !== [], $calm, in_array('stuck', $way, true), $after && hippoHope($x['state'], $sit === 'mark_gone' ? 'forum' : $todo, $x['cant'] ?? null, $head, max((int) ($d['mates'] ?? 1), (int) ($e['mates'] ?? 1))))]];
    }
    if (is_array($t = $f['tests'][$p['id']]['bad'] ?? null)) {              // until a thorough one passes: neither a short nor a cancelled one takes it back
        $out[] = ['sit' => 'selftest', 'level' => 'look', 'p' => ['name' => $place, 'id' => $p['id'], 'pool' => $name] + ($kind === 'pool' ? [] : ['array' => true]) + (is_int($t['at'] ?? null) ? ['since' => $t['at']] : []) + (($t['what'] ?? '') === 'read' ? ['read' => true] : []),
                  'board' => ['calm' => true, 'parts' => hippoBoard($kind === 'parity' ? 'selftest_parity' : 'selftest', [])]];
    }
    return $out;
}

/**
 * The board for what the disk file found, in one order for all of them and for the sheet: leave the server as it is, format nothing — at once the sheet (and the header) to another computer, a copy
 * takes hours and the server may go down in them — then copy what matters away — only then write back. $way: the sheet has blocks for it; without, only the forum helps. $kept: a header is kept.
 * $held: it is open with the header the record knows (hippoHeld()): nobody formatted it, so nobody is asked whether they did · $todo: hippoWay(), for a table that is gone. He operates only with the array stopped: last of all, after
 * the copy, and then at once; the sheet is then only for the day the server doesn't come up any more · $more: another disk wasn't examined since this one's table went: first of all, for what hit one may have hit two · $calm: a missing partition nobody needs for starting the server · $later, $stuck: a restart has to wait, and nothing here helps the disk it waits for (hippoRestartWay()) · $hope: hippoHope()
 */
function hippoFileBoard(string $sit, string $kind, bool $after, bool $way, bool $kept, bool $held = false, ?string $todo = null, bool $more = false, bool $later = false, bool $calm = false, bool $stuck = false, bool $hope = false): array
{
    $board = fn (array $say): array => array_map(fn (string $k): array => $k === 'always' ? ['always', DISKSTATE_PARTS['always']] : ["@$k", HIPPO_PARTS[$k]], $say);
    if ($sit === 'table_lag') {
        return $board($later ? ['lag_later', ...($more ? ['exam_more'] : []), ...($stuck ? ['lag_stuck'] : [])] : ['lag']);
    }
    if ($sit === 'table_asked') {
        return $board(['stay_op', 'exam_ask']);
    }
    if ($sit === 'table_less') {
        return $board([...($calm ? [] : ['stay_op', 'diag_too']), 'table_less']);
    }
    if ($kind === 'parity') {
        return hippoBoard('table_parity', []);
    }
    if (in_array($sit, ['table_gone', 'table_lost'], true)) {
        $more = $more ? ['exam_more'] : [];
        $sheet = $way ? [$kept ? 'head' : 'sheet'] : ($kept ? ['head_only'] : []);
        return $board([...($after ? [] : [$todo === 'operate' ? 'stay_op' : 'stay']), 'format', ...match ($todo) {
            'operate' => [...$more, ...($after ? [] : ['copy']), 'safe_op', 'back_op'],
            'sheet'   => [...$more, ...$sheet, 'diag_too', ...($after ? [] : ['copy', 'back']), 'always'],
            'examine' => ['exam_ask', ...$sheet, 'diag_too', ...($after ? [] : ['copy'])],
            default   => [...$more, ...($kept ? ['head_only'] : []), 'diag_too', ...($after ? [] : ['copy']), 'ask', ...($hope ? ['hope'] : [])],
        }]);
    }
    if (in_array($sit, ['table_changed', 'mark_changed'], true) && !$after) {
        return hippoBoard($sit === 'mark_changed' && $held ? 'mark_held' : $sit, []);
    }
    if ($sit === 'head_half') {
        return array_map(fn (string $k): array => ["@$k", HIPPO_PARTS[$k]], [...($kept ? ['head_calm'] : []), 'copy']);
    }
    $way = $way && $sit !== 'mark_changed';
    $get = match (true) {
        $way  => [$kept ? 'head' : 'sheet'],
        $kept => ['head_only'],
        default => [],
    };
    return $board([...($after ? [] : ['stay']), 'format', ...$get, 'diag_too', ...($after ? [] : ['copy']), ...($way ? ($after ? [] : ['back']) : ['ask', ...($hope && $sit === 'mark_gone' ? ['hope'] : [])]), ...($way ? ['always'] : [])]);
}

/**
 * One advice a disk, never two that contradict each other. The disk file knows the cause: that a disk can't be mounted or opened (HIPPO_SHUT) becomes a sentence there, for the board of its own says
 * «no repair commands». A pool of several disks that goes on without this one: its board says what to do, the cause becomes a sentence there. A header with one good copy is the cause of neither: it steps aside
 */
function hippoOneAdvice(array $cases): array
{
    foreach ($cases as $i => $c) {
        if (!in_array($c['sit'], HIPPO_FILE_CASES, true)) {
            continue;
        }
        foreach ($cases as $k => $o) {
            $mine = ($o['p']['name'] ?? '') === $c['p']['name'];
            // … nor is a server that works with an old table the cause of a wrong key: with that one the disk was found
            if ($c['sit'] === 'head_half' && $mine && in_array($o['sit'], [...HIPPO_OUT, ...HIPPO_SHUT], true) || $c['sit'] === 'table_lag' && $mine && $o['sit'] === 'locked') {
                unset($cases[$i]);
            }
            if (isset($cases[$i], $cases[$k]) && $mine && in_array($o['sit'], HIPPO_OUT, true)) {
                $cases[$k]['p']['cause'] = explode('_', $c['sit'])[0];
                unset($cases[$i]);
            } elseif (isset($cases[$i], $cases[$k]) && in_array($o['sit'], HIPPO_SHUT, true) && ($mine || ($o['p']['pool'] ?? $o['p']['name'] ?? '') === $c['p']['pool'])) {
                $cases[$i]['p']['shut'] = true;
                if ($o['level'] === 'bad') {
                    $cases[$i]['level'] = 'bad';
                    $cases[$i]['board']['calm'] = false;
                }
                unset($cases[$k]);
            }
        }
    }
    return array_values($cases);
}

/**
 * A disk that can't be mounted or opened, in his file with a good table, and not examined since it is so ($f['shut']): the examination is the first step — it may find the table, the mark or the header gone,
 * and then another board holds. Not for one the examination leaves out: nobody is sent to a button that does nothing. $places: the patient's disks, as disks.ini has them
 */
function hippoExamFirst(array $f, array $cases, array $places): array
{
    if (hippoExamBar($cases) === 'ill') {
        return $cases;
    }
    foreach ($cases as $i => $c) {
        if (!in_array($c['sit'], HIPPO_CLOSED, true) || !is_array($c['board'])) {
            continue;
        }
        $since = (int) ($f['shut']["disk:{$c['p']['name']}|" . ($c['p']['id'] ?? '')] ?? $f['now']);
        $open = array_filter($places, function (array $d, $n) use ($f, $since): bool {
            $x = $f['file'][$n] ?? null;
            return is_array($x['e']['table'] ?? null) && (int) ($x['e']['seen'] ?? 0) < $since && !hippoExamOut($d) && hippoSureName($x['d'], (string) ($f['paths']['block'] ?? '')) !== '';
        }, ARRAY_FILTER_USE_BOTH);
        if ($open) {
            // «before anything else», the office's word for the diagnostics, would be a second first step: his own says the same without it
            $parts = array_map(fn (array $p): array => $p[0] === 'diag' ? ['@diag_too', HIPPO_PARTS['diag_too']] : $p, $c['board']['parts']);
            $cases[$i]['board']['parts'] = [['@exam_first', HIPPO_PARTS['exam_first']], ...$parts];
        }
    }
    return $cases;
}

/**
 * A parity disk that was here and is not any more: once the array was started without it, Unraid's place looks as if there had never been one
 * (recorded: no serial, grey). For HIPPO_DAYS, then it is taken as wanted. $was: {id, t: last seen}
 */
function hippoParityGone(string $name, array $was): array
{
    $board = diskstateBoard(['sit' => 'parity_off', 'id' => $was['id'], 'array' => true]);
    return ['name' => $name, 'kind' => 'parity', 'size' => null, 'fs' => '', 'id' => $was['id'], 'asleep' => false, 'verdict' => 'look', 'build' => null, 'smart' => [], 'looked' => $was['t'],
            'cases' => [['sit' => 'parity_gone', 'level' => 'look', 'p' => ['name' => $name, 'id' => $was['id'], 'array' => true, 'since' => $was['t']],
                         'board' => $board === null ? null : ['calm' => true, 'parts' => diskstateBoardParts($board)]]]];
}

/** What stands on one disk's SMART reading, for the details: when Unraid read it, the values that aren't 0, what they grew, watched since */
function hippoSmartRow(array $f, string $place, array $d): ?array
{
    $s = $f['smart'][$place] ?? null;
    $id = diskstateId($d);
    if ($s === null || $id === '') {
        return null;
    }
    $out = ['read' => $s['read'], 'from' => null, 'v' => [], 'none' => !$s['v']];         // none: it reports none of them (a virtual disk, SAS)
    foreach ($s['v'] as $k => $v) {
        $g = hippoGrew($f['counts']["smart:$id:$k"] ?? null, $f['now']);
        $out['from'] = $g !== null ? min($out['from'] ?? $g['from'], $g['from']) : $out['from'];
        if ($v > 0) {
            $out['v'][] = [(string) $k, $v, $g['n'] ?? 0];
        }
    }
    return $out;
}

/** How many there are, by kind and verdict */
function hippoTally(array $patients): array
{
    $n = ['disks' => 0, 'pools' => 0] + array_fill_keys(HIPPO_LEVELS, 0) + ['sleep' => 0];
    foreach ($patients as $p) {
        $n[$p['kind'] === 'pool' ? 'pools' : 'disks']++;
        $n[$p['verdict']]++;
        $n['sleep'] += $p['asleep'] ? 1 : 0;
    }
    return $n;
}
