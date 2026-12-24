<?php
declare(strict_types=1);

/*
 * What Dr. Hippocrash reads from the server — the one part of him that knows Unraid's files. He reads only: disks.ini, var.ini and Unraid's
 * own SMART readings (RAM), the look all share at pools and disks (agent/lib/disklook.php: awake pools only, with a time limit), and which
 * shares lie on a disk — the top folders of an AWAKE disk or pool, at most once a day by himself, once an hour while his page is open. That
 * look runs as a process of its own (HIPPO_MAP_JOB): a dying disk may keep whoever reads it waiting for ever, never the agent. A disk that
 * can't be mounted, one computed from parity (reading it would wake all the others) and a pool that stands still aren't looked into at all.
 *
 * What he keeps in the data folder (LETGO_DATA: gone with him):
 *   hippocrash-memory.json  {v, disks: diskLookMem(), counts: key => steps (hippoCount()), read: serial => when, raw: serial => Unraid's error count then, ids: place => serial, ids_seen, pools: name => {t, tolerates, plan, devices, filling}}
 *   hippocrash-map.json     {v, roots: disk or pool => {id, t, shares, tops: share => folders, tried}} — written by the job alone
 * Both read in exactly their shape, what they don't know kept, and with an end: a counter not read for DISKLOOK_FORGET, a pool or a place no
 * longer in Unraid (HIPPO_GONE), a `split` that has run on for HIPPO_SPLIT days.
 */

require_once __DIR__ . '/hippocrash-cases.php';
require_once __DIR__ . '/hippocrash-loss.php';

const HIPPO_MEMORY    = 'hippocrash-memory.json';
const HIPPO_MAP       = 'hippocrash-map.json';
const HIPPO_MAP_JOB   = 'hippocrash-map';
const HIPPO_MAP_DAY   = 86400;             // by himself: a disk's top folders once a day, and only while it is awake
const HIPPO_MAP_HOUR  = 3600;              // … while his page is open
const HIPPO_MAP_WAIT  = 180;               // s: a look that takes longer hangs on a disk: left behind
const HIPPO_GONE      = 60 * 86400;        // a place no longer in Unraid is forgotten
const HIPPO_SPLIT     = 30;                // days: a pool «may run on an old state», nobody answered, and it ran on: what runs counts from then on
const HIPPO_TOPS      = 300;               // folders of an app share

function hippoPaths(): array
{
    return $GLOBALS['hippoPaths'] ?? ['disk_state' => true, 'var_ini' => WA_VAR_INI, 'disks_ini' => disksIniFile(), 'devs_ini' => '/var/local/emhttp/devs.ini', 'shares_ini' => WA_SHARES_INI,
        'zpool' => bin('zpool') ?? 'zpool', 'btrfs' => bin('btrfs') ?? 'btrfs', 'sys_btrfs' => BTRFS_SYS, 'btrfs_scrubs' => '/var/lib/btrfs', 'engine' => BACKUP_DATA_DIR, 'smart' => WA_SMART_DIR, 'mnt' => '/mnt'];
}

/** What Unraid is at: ready — everything is started and can be judged (diskstateReady()) */
function hippoPhase(array $var): string
{
    return match (true) {
        diskstateReady($var) => 'ready',
        str_starts_with((string) ($var['mdState'] ?? ''), 'ERROR:TOO_MANY_MISSING_DISKS') => 'toomany',
        ($var['startMode'] ?? '') === 'Maintenance' && ($var['fsState'] ?? '') === 'Started' => 'maintenance',
        default => ['Starting' => 'starting', 'Stopping' => 'stopping', 'Stopped' => 'stopped', 'Formatting' => 'formatting', 'Clearing' => 'formatting'][$var['fsState'] ?? ''] ?? 'unread',
    };
}

/** His memory in exactly its shape; what he doesn't know stays in it */
function hippoMemory(?array $m): array
{
    $list = fn (string $k): array => array_filter(is_array($m[$k] ?? null) ? $m[$k] : [], 'is_array');
    return ['v' => 1, 'disks' => $m['disks'] ?? null, 'counts' => $list('counts'), 'pools' => $list('pools')] + ($m ?? []);
}

/**
 * One look at the server, and his memory brought up to date with it. $before: his patients of the last look, by name
 *
 * @return array{0: array<string, mixed>, 1: array<string, mixed>}  what hippoPatients() and hippoLoss() take · his memory
 */
function hippoFacts(array $paths, array $memory, array $before, int $now): array
{
    $disks = readCfg((string) $paths['disks_ini'], true);
    $var = readCfg((string) $paths['var_ini']);
    $phase = $disks ? hippoPhase($var) : 'unread';
    $ready = $phase === 'ready';
    $building = waBuilding($var, $disks);
    $own = diskLookMem($memory['disks']);
    $counts = $memory['counts'];

    // judged with the Night Watchman's memory where he works: what the user answered him counts here too
    $known = array_key_exists('known', $paths) ? $paths['known'] : diskLookKnown();
    $judge = $known ?? $own;
    foreach (['io', 'crc'] as $c) {
        $judge[$c] = [];                    // … but growth over HIPPO_DAYS, not since his last round
        foreach ($counts as $k => $steps) {
            if (preg_match("/^btrfs:(.+):$c$/D", (string) $k, $m) && ($g = hippoSteps($steps, $now))) {
                $judge[$c][$m[1]] = $g[0][1];
            }
        }
    }
    $look = $ready ? diskLook($paths, $judge, $now) : null;
    $pools = $smart = [];
    if ($look !== null) {
        $zfs = array_values(array_filter($look['pools'], fn (string $n): bool => !waArrayDiskPool($n) && diskstatePlain((string) ($disks[$n]['fsType'] ?? '')) === 'zfs'));
        $ask = $paths['pools'] ?? fn (array $disks, array $known, array $ask): array => waPoolRedundancy($disks, known: $known, ask: $ask);
        $pools = array_column($ask($disks, array_intersect_key($judge, ['clean' => 1, 'away' => 1]), $zfs), null, 'name');
        foreach ($pools as $n => $r) {
            if (empty($r['unread'])) {
                $memory['pools'][$n] = ['t' => $now, 'tolerates' => $r['tolerates'], 'plan' => $r['plan'], 'devices' => $r['devices'], 'filling' => $r['filling']];
            }
        }
        foreach (['io', 'crc'] as $c) {
            foreach ($look['btrfs'][$c] as $k => $v) {
                $steps = hippoCount($counts["btrfs:$k:$c"] ?? [], $v, $now);
                $clean = $look['btrfs']['clean'][explode(':', (string) $k)[0]] ?? null;
                // a scrub begun since then found nothing any more: what was counted before is done with
                $counts["btrfs:$k:$c"] = $clean !== null && count($steps) > 1 && $clean > $steps[count($steps) - 1][0] ? [[$clean, $v]] : $steps;
            }
        }
        $own = diskRemember(['known' => hippoAnswered($own['known'], $look, $now)] + array_diff_key($own, ['new' => 1]), $look, $now);
    }
    foreach ($disks as $section => $d) {
        $name = (string) ($d['name'] ?? $section);
        $id = diskstateId($d);
        if (!in_array($d['type'] ?? '', ['Parity', 'Data', 'Cache'], true) || ($d['device'] ?? '') === '' || !preg_match('/^[\w.~-]{1,64}$/D', $name)) {
            continue;
        }
        if ($id !== '') {
            $memory['ids'][$name] = $id;
            $memory['ids_seen'][$name] = $now;
            if ($ready) {
                $raw = num((string) ($d['numErrors'] ?? '0'));
                $counts["smart:$id:errors"] = hippoErrors($counts["smart:$id:errors"] ?? [], $raw, is_int($memory['raw'][$id] ?? null) ? $memory['raw'][$id] : null, $now);
                $memory['raw'][$id] = $raw;
                $memory['read'][$id] = $now;
            }
        }
        $smart[$name] = hippoSmart(waSmart($paths['smart'] . "/$name", []));
        foreach ($id === '' ? [] : ($smart[$name]['v'] ?? []) as $k => $v) {
            $counts["smart:$id:$k"] = hippoCount($counts["smart:$id:$k"] ?? [], $v, $now);
            $memory['read'][$id] = $now;
        }
    }
    $names = array_map(fn ($s, $d) => (string) ($d['name'] ?? $s), array_keys($disks), $disks);
    if ($ready) {
        foreach (['ids', 'ids_seen'] as $k) {
            $memory[$k] = array_intersect_key((array) ($memory[$k] ?? []), array_flip($names));
        }
        $memory['pools'] = array_filter($memory['pools'], fn (array $x, $n): bool => in_array((string) $n, $names, true) || clockPast((int) ($x['t'] ?? 0), $now) > $now - HIPPO_GONE, ARRAY_FILTER_USE_BOTH);
    }
    $kept = array_filter($memory['pools'], fn (array $x): bool => is_int($x['t'] ?? null) && is_int($x['devices'] ?? null) && array_key_exists('tolerates', $x));
    $gone = [];
    foreach ((array) ($memory['ids'] ?? []) as $n => $id) {
        $t = clockPast((int) ($memory['ids_seen'][$n] ?? 0), $now);
        if (is_string($id) && $t > $now - HIPPO_DAYS * 86400) {
            $gone[(string) $n] = ['id' => $id, 't' => $t];
        }
    }
    // a disk not read for so long: its counters go
    $read = array_filter((array) ($memory['read'] ?? []), fn ($t): bool => is_int($t) && clockPast($t, $now) > $now - DISKLOOK_FORGET);
    $memory = ['disks' => ['v' => 1] + array_diff_key($own, ['new' => 1]), 'read' => $read, 'raw' => array_intersect_key((array) ($memory['raw'] ?? []), $read),
               'counts' => array_filter($counts, fn ($k): bool => !preg_match('/^smart:(.+):\w+$/D', (string) $k, $m) || isset($read[$m[1]]), ARRAY_FILTER_USE_KEY)] + $memory;
    return [['now' => $now, 'phase' => $phase, 'ready' => $ready, 'disks' => array_combine($names, $disks), 'building' => $building, 'parity' => waParity($disks, $building), 'look' => $look,
             'gone' => $gone, 'first' => ($known ?? $own)['first'] ?? [], 'pools' => $pools, 'kept' => $kept, 'ids' => array_filter((array) ($memory['ids'] ?? []), 'is_string'), 'smart' => $smart, 'counts' => $memory['counts'], 'before' => $before], $memory];
}

/** Of his own memory's `known`: a pool that shrank or may run on an old state, and since when — answered by itself after HIPPO_SPLIT days; gone when it is over */
function hippoAnswered(array $known, array $look, int $now): array
{
    $out = [];
    foreach ($look['members'] as $key => $x) {
        if (in_array($x['sit'], ['split', 'shrunk'], true)) {
            $t = min((int) ($known[$key]['t'] ?? $now), $now);
            $out[$key] = ['sit' => $x['sit'], 'id' => (string) $x['id'], 'where' => $x['pool'], 't' => $t, 'rank' => 0] + ($now - $t >= HIPPO_SPLIT * 86400 ? ['ok' => true] : []);
        }
    }
    foreach ($known as $key => $k) {
        if (!isset($out[$key]) && !in_array($k['where'] ?? null, $look['pools'], true) && in_array($k['where'] ?? null, $look['names'], true)) {
            $out[$key] = $k;                // not looked at (it sleeps)
        }
    }
    return $out;
}

// ===================================================================== which shares lie where

function hippoMapFile(): string
{
    return $GLOBALS['hippoMapFile'] ?? DATA_DIR . '/' . HIPPO_MAP;
}

/** The map's places in exactly their shape */
function hippoMapRoots(?array $map): array
{
    $names = fn (mixed $l): array => array_values(array_filter(is_array($l) ? $l : [], fn ($n) => is_string($n) && $n !== '' && !str_contains($n, '/')));
    $out = [];
    foreach (is_array($map['roots'] ?? null) ? $map['roots'] : [] as $n => $r) {
        if (is_array($r) && is_int($r['t'] ?? null) && is_array($r['shares'] ?? null) && is_string($r['id'] ?? null)) {
            $out[(string) $n] = ['id' => $r['id'], 't' => $r['t'], 'shares' => $names($r['shares']), 'tops' => array_map($names, array_filter((array) ($r['tops'] ?? []), 'is_array'))];
        }
    }
    return $out;
}

/** What a place's content is known by: a pool's file system, else the disk's serial */
function hippoMapId(array $d): string
{
    return ($d['type'] ?? '') === 'Cache' && ($d['uuid'] ?? '') !== '' ? (string) $d['uuid'] : diskstateId($d);
}

/**
 * The map as it holds for the disks there are now, by place: an entry of another disk doesn't — unless this one is gone, computed from parity
 * or being rebuilt: then it holds what the one before it held
 */
function hippoMapNow(array $roots, array $disks, array $emulated): array
{
    return array_filter($roots, function (array $r, string $n) use ($disks, $emulated): bool {
        $d = $disks[$n] ?? null;
        return $d !== null && (($d['device'] ?? '') === '' || in_array($n, $emulated, true) || $r['id'] === hippoMapId($d));
    }, ARRAY_FILTER_USE_BOTH);
}

/** The places to look into now, the one tried longest ago first: awake, mounted, well enough to be read, not left out by the user, last looked at $age s ago or longer */
function hippoMapDue(array $patients, array $f, ?array $map, int $age, ?array $skip = null): array
{
    $roots = hippoMapRoots($map);
    $due = [];
    foreach ($patients as $p) {
        $n = $p['name'];
        $d = $f['disks'][$n] ?? [];
        $ill = array_filter($p['cases'], fn (array $c): bool => $c['level'] === 'bad' || in_array($c['sit'], ['reads', 'unknown'], true));
        if ($p['kind'] === 'parity' || $p['asleep'] || !$f['ready'] || ($d['fsStatus'] ?? '') !== 'Mounted' || in_array($n, $f['parity']['emulated'], true)
            || array_filter($ill, fn (array $c): bool => !in_array($c['sit'], ['reserve', 'shrunk', 'idle', 'btrfs'], true)) || officeRootSkipped($n, $skip)) {
            continue;
        }
        $r = $roots[$n] ?? null;
        $tried = min($f['now'], (int) ($map['roots'][$n]['tried'] ?? 0));
        $last = $r !== null && $r['id'] === hippoMapId($d) ? min($r['t'], $f['now']) : 0;
        if (max($last, $tried) <= $f['now'] - $age) {
            $due[$n] = $tried;
        }
    }
    asort($due);
    return array_map('strval', array_keys($due));
}

/** The shares in one place: those whose folder there holds anything, and an app share's folders. An empty folder left behind is no loss */
function hippoMapLook(string $dir, array $shares, array $apps): array
{
    $first = function (string $d): ?bool {
        $h = is_link($d) || !is_dir($d) ? false : @opendir($d);
        if ($h === false) {
            return null;
        }
        while (($e = readdir($h)) !== false && ($e === '.' || $e === '..')) {
        }
        closedir($h);
        return $e !== false;
    };
    $out = ['shares' => [], 'tops' => []];
    foreach ($shares as $s) {
        if ($first("$dir/$s") !== true) {
            continue;
        }
        $out['shares'][] = $s;
        if (in_array($s, $apps, true)) {
            $out['tops'][$s] = array_slice(array_values(array_filter(@scandir("$dir/$s") ?: [], fn (string $e): bool => $e[0] !== '.' && is_dir("$dir/$s/$e"))), 0, HIPPO_TOPS);
        }
    }
    return $out;
}

/**
 * The job (`php agent.php job hippocrash-map <place> …`), a process of its own: place after place, each checked again right before — awake,
 * mounted — and written at once, so that one that never answers costs only itself; `tried` before, so that it isn't first in line again.
 */
function hippoMapJob(array $places, ?array $paths = null): int
{
    $paths ??= hippoPaths();
    $shares = array_map('strval', array_keys(readCfg((string) $paths['shares_ini'], true)));
    $apps = array_map('strval', array_keys($paths['app_shares'] ?? backupAppShares()));
    foreach (array_slice($places, 0, 200) as $n) {
        $disks = readCfg((string) $paths['disks_ini'], true);
        $names = array_map(fn ($s, $d) => (string) ($d['name'] ?? $s), array_keys($disks), $disks);
        $disks = array_combine($names, $disks);
        $d = $disks[$n] ?? null;
        if (!is_string($n) || !preg_match('/^[\w.-]{1,64}$/D', $n) || $d === null || !in_array($d['type'] ?? '', ['Data', 'Cache'], true) || ($d['fsStatus'] ?? '') !== 'Mounted'
            || baseAsleep($n, array_map('diskAsleep', $disks)) || officeRootSkipped($n)) {
            continue;
        }
        hippoMapKeep($n, ['tried' => time()], $names);
        hippoMapKeep($n, ['id' => hippoMapId($d), 't' => time()] + hippoMapLook("{$paths['mnt']}/$n", $shares, $apps), $names);
    }
    return 0;
}

/** One place of the map brought up to date: what else stands in the file stays, a place no longer in Unraid goes after HIPPO_GONE */
function hippoMapKeep(string $n, array $entry, array $names): void
{
    $map = readJson(hippoMapFile()) ?? [];
    $now = time();
    $roots = array_filter(is_array($map['roots'] ?? null) ? $map['roots'] : [], fn ($r, $k): bool => is_array($r)
        && (in_array((string) $k, $names, true) || clockPast((int) ($r['t'] ?? 0), $now) > $now - HIPPO_GONE), ARRAY_FILTER_USE_BOTH);
    $roots[$n] = $entry + ($roots[$n] ?? []);
    writeAtomic(hippoMapFile(), jsonEncode(['v' => 1, 'roots' => $roots] + $map));
}
