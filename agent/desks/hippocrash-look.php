<?php
declare(strict_types=1);

/*
 * What Dr. Hippocrash reads from the server — the one part of him that knows Unraid's files. He reads only: disks.ini, var.ini and Unraid's
 * own SMART readings (RAM), the look all share at pools and disks (agent/lib/disklook.php: awake pools only, with a time limit) — and, only in an examination
 * (hippocrash-exam.php), which shares lie on a disk: its top folders. Both run as processes of their own (HIPPO_LOOK_JOB, HIPPO_MAP_JOB): a dying disk may keep whoever
 * reads it waiting for ever, never the agent. A disk that can't be mounted, one computed from parity (reading it would wake all the others) and one that is red aren't
 * looked into at all.
 *
 * What he keeps in the data folder (LETGO_DATA: gone with him):
 *   hippocrash-memory.json  {v, disks: diskLookMem(), counts: key => steps (hippoCount()), read: serial => when, raw: serial => Unraid's error count then, fresh: serial => when it last grew since the array was
 *                           started, found: serial => {t, n, over}: what it stood at when he came, ids: place => serial, ids_seen, pools: name => {t, tolerates, plan, devices, filling}}
 *   hippocrash-map.json     {v, roots: disk or pool => {id, t, shares, tops: share => folders}} — written by the job alone
 * Both read in exactly their shape, what they don't know kept, and with an end: a counter not read for DISKLOOK_FORGET, a pool or a place no
 * longer in Unraid (HIPPO_GONE), errors that no longer grow (HIPPO_FRESH). Only a pool that may run on an old state never goes by itself.
 */

require_once __DIR__ . '/hippocrash-cases.php';
require_once __DIR__ . '/hippocrash-loss.php';

const HIPPO_MEMORY    = 'hippocrash-memory.json';
const HIPPO_MAP       = 'hippocrash-map.json';
const HIPPO_MAP_JOB   = 'hippocrash-map';
const HIPPO_LOOK_JOB  = 'hippocrash-look';
const HIPPO_MAP_WAIT  = 180;               // s: a look (either one) that takes longer hangs on a disk: left behind
const HIPPO_GONE      = 60 * 86400;        // a place no longer in Unraid is forgotten
const HIPPO_SPLIT     = 30;                // days: nobody answered. A pool that shrank: taken as wanted, a quiet line · one that may show an old state: yellow instead of red, never gone
const HIPPO_TOPS      = 300;               // folders of an app share

function hippoPaths(): array
{
    return $GLOBALS['hippoPaths'] ?? ['disk_state' => true, 'var_ini' => WA_VAR_INI, 'disks_ini' => disksIniFile(), 'devs_ini' => '/var/local/emhttp/devs.ini', 'shares_ini' => WA_SHARES_INI,
        'zpool' => bin('zpool') ?? 'zpool', 'btrfs' => bin('btrfs') ?? 'btrfs', 'sys_btrfs' => BTRFS_SYS, 'btrfs_scrubs' => '/var/lib/btrfs', 'engine' => BACKUP_DATA_DIR, 'smart' => WA_SMART_DIR, 'mnt' => '/mnt', 'block' => '/sys/class/block', 'server' => hippoServerPaths()];
}

/**
 * The disks Unraid has given no place (its «Unassigned Devices»: a new one, a USB disk plugged in for a backup), by its name for them (dev1 …), from RAM: only their SMART values and self-tests are his
 * matter, in an examination too — what lies on them he doesn't know, so they are no patients and never in his disk file. $disks: disks.ini; whatever has a place there isn't listed twice.
 * sure: this device is the disk with this serial (hippoSureName()) — a dock gives two disks one serial, and Unraid's list may be older than the last plug pulled. If not, it is listed and left alone
 */
function hippoFreeDisks(array $paths, array $disks): array
{
    $file = (string) ($paths['devs_ini'] ?? '');
    $all = array_filter($file === '' ? [] : readCfg($file, true), fn (mixed $d): bool => is_array($d) && ($d['device'] ?? '') !== '' && diskstateId($d) !== '');
    $placed = array_filter($disks, fn (array $d): bool => ($d['device'] ?? '') !== '');
    $here = array_column($placed, 'device');
    $ids = array_count_values([...array_map('diskstateId', array_values($all)), ...array_map('diskstateId', array_values($placed))]);
    $out = [];
    foreach ($all as $section => $d) {
        $name = (string) ($d['name'] ?? $section);
        if (!in_array($d['device'], $here, true) && !isset($disks[$name]) && preg_match('/^[\w.~-]{1,64}$/D', $name)) {
            $d = ['place' => 'free', 'pool' => null, 'twin' => $ids[diskstateId($d)] > 1, 'bytes' => num((string) ($d['sectors'] ?? '0')) * (num((string) ($d['sector_size'] ?? '0')) ?: 512)] + $d;
            $out[$name] = ['sure' => hippoSureName($d, (string) ($paths['block'] ?? '/sys/class/block')) !== ''] + $d;
        }
    }
    return $out;
}

/** Every disk he can ask for its values or a self-test: those with a place, and the others he is sure of */
function hippoAskable(array $paths): array
{
    $disks = readCfg((string) $paths['disks_ini'], true);
    return hippoFileDisks($disks) + array_filter(hippoFreeDisks($paths, $disks), fn (array $d): bool => $d['sure']);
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
    if ($known !== null) {
        // … but one who came later can't have answered what he never saw: that old state stays open (diskLookSeed() shows it to him too)
        $knew = fn (string $p): bool => isset($known['built'][$p]['fell']) || !empty($known['built'][$p]['ans']) || isset($known['known']["$p:split"]);
        $judge = diskLookTake($judge, $own, array_values(array_filter(diskLookOpen($own), fn (string $p): bool => !$knew($p))));
    }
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
        // whoever gave no answer just now isn't asked again: that alone could take half a minute a pool
        $stats = fn (string $mount): ?array => in_array(basename($mount), $look['pools'], true) ? diskstateBtrfsStats((string) $paths['btrfs'], $mount, DISKLOOK_TIMEOUT) : null;
        $zfs = array_values(array_filter($look['pools'], fn (string $n): bool => !waArrayDiskPool($n) && diskstatePlain((string) ($disks[$n]['fsType'] ?? '')) === 'zfs'));
        $ask = $paths['pools'] ?? fn (array $disks, array $known, array $ask, callable $stats): array => waPoolRedundancy($disks, stats: $stats, known: $known, ask: $ask);
        $pools = array_column($ask($disks, array_intersect_key($judge, ['clean' => 1, 'away' => 1]), $zfs, $stats), null, 'name');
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
        $own = diskRemember(['known' => hippoAnswered($own['known'], $look, $now, array_map(fn (array $r): int => empty($r['unread']) ? (int) $r['devices'] : 0, $pools))] + array_diff_key($own, ['new' => 1]), $look, $now);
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
                $last = is_int($memory['raw'][$id] ?? null) ? $memory['raw'][$id] : null;
                $counts["smart:$id:errors"] = hippoErrors($counts["smart:$id:errors"] ?? [], $raw, $last, $now);
                if ($last === null && $raw > 0) {
                    $memory['found'][$id] = ['t' => $now, 'n' => $raw];         // when they came nobody knows
                } elseif ($last !== null && $raw < $last) {
                    unset($memory['fresh'][$id]);                               // the array was started anew
                    $memory['found'] = isset($memory['found'][$id]) ? [$id => ['over' => true] + $memory['found'][$id]] + $memory['found'] : $memory['found'] ?? [];
                }
                if ($last !== null && $raw !== $last && $raw > 0) {
                    $memory['fresh'][$id] = $now;
                }
                $memory['raw'][$id] = $raw;
                $memory['read'][$id] = $now;
            }
        }
        $smart[$name] = hippoSmart(waSmart(hippoSmartFile($paths, $name, $id), []));
        foreach ($id === '' ? [] : ($smart[$name]['v'] ?? []) as $k => $v) {
            $counts["smart:$id:$k"] = hippoCount($counts["smart:$id:$k"] ?? [], $v, $now);
            $memory['read'][$id] = $now;
        }
    }
    // those without a place: by his own readings alone (hippoSmartFile())
    $free = hippoFreeDisks($paths, $disks);
    foreach (array_filter($free, fn (array $d): bool => $d['sure']) as $name => $d) {
        $id = diskstateId($d);
        $smart[$name] = hippoSmart(waSmart(hippoSmartFile($paths, null, $id), []));
        foreach ($smart[$name]['v'] ?? [] as $k => $v) {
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
    $memory['fresh'] = array_filter((array) ($memory['fresh'] ?? []), fn ($t): bool => is_int($t) && clockPast($t, $now) > $now - HIPPO_FRESH);
    $memory['found'] = array_filter((array) ($memory['found'] ?? []), fn ($x): bool => is_array($x) && is_int($x['t'] ?? null) && is_int($x['n'] ?? null) && clockPast($x['t'], $now) > $now - HIPPO_DAYS * 86400);
    $byId = function (string $k) use ($memory, $disks): array {
        $out = [];
        foreach ($disks as $section => $d) {
            if (($x = $memory[$k][diskstateId($d)] ?? null) !== null && ($d['device'] ?? '') !== '') {
                $out[(string) ($d['name'] ?? $section)] = $x;
            }
        }
        return $out;
    };
    // a disk not read for so long: its counters go
    $read = array_filter((array) ($memory['read'] ?? []), fn ($t): bool => is_int($t) && clockPast($t, $now) > $now - DISKLOOK_FORGET);
    $memory = ['disks' => ['v' => 1] + array_diff_key($own, ['new' => 1]), 'read' => $read, 'raw' => array_intersect_key((array) ($memory['raw'] ?? []), $read),
               'counts' => array_filter($counts, fn ($k): bool => !preg_match('/^smart:(.+):\w+$/D', (string) $k, $m) || isset($read[$m[1]]), ARRAY_FILTER_USE_KEY)] + $memory;
    $named = array_combine($names, $disks);
    $kernel = array_filter(array_map(fn (array $d): ?array => hippoKernel(basename((string) $d['device']), (string) ($paths['block'] ?? '')), hippoFileDisks($named)));
    return [['now' => $now, 'phase' => $phase, 'ready' => $ready, 'paths' => $paths, 'disks' => $named, 'free' => $free, 'kernel' => $kernel, 'boot' => hippoBoot(), 'tests' => hippoTests(), 'why' => hippoWhyKept(), 'why_start' => hippoWhyStart($var), 'why_runs' => !empty(hippoExamRuns()['why']),
             'examined' => hippoFile()['at'] ?? null, 'file' => hippoFileNow(hippoFile(), $named, $now, (string) ($paths['block'] ?? '')), 'building' => $building, 'parity' => waParity($disks, $building), 'look' => $look,
             'gone' => $gone, 'fresh' => $ready ? array_map('strval', array_keys($byId('fresh'))) : [], 'found' => $byId('found'), 'away' => $ready ? hippoGoneDevices($disks, (string) ($paths['block'] ?? '')) : [],
             'known' => hippoKnown($own['known'], $known['known'] ?? []), 'check' => hippoCheck($var, $building), 'first' => ($known ?? $own)['first'] ?? [], 'shut' => $own['first'] ?? [], 'pools' => $pools, 'kept' => $kept, 'ids' => array_filter((array) ($memory['ids'] ?? []), 'is_string'), 'smart' => $smart, 'counts' => $memory['counts'], 'before' => $before], $memory];
}

/** Places whose device Unraid still names though the server has it no more ($block: /sys/class/block, RAM — nothing is asked, nothing wakes). A disk out of service says so itself */
function hippoGoneDevices(array $disks, string $block): array
{
    if ($block === '' || !(glob("$block/*") ?: [])) {
        return [];                          // nothing to compare with: nothing is claimed
    }
    $out = [];
    foreach ($disks as $section => $d) {
        $dev = (string) ($d['device'] ?? '');
        if (in_array($d['type'] ?? '', ['Parity', 'Data', 'Cache'], true) && preg_match('#^[\w./!-]{1,64}$#D', $dev) && !in_array($d['status'] ?? '', DISKSTATE_DISABLED, true)
            && !file_exists("$block/" . basename(str_replace('/', '!', $dev)))) {
            $out[] = (string) ($d['name'] ?? $section);
        }
    }
    return $out;
}

/** The last parity check, when it found errors: {t, n}. Whether they were corrected Unraid doesn't say here for sure. Null: none, or something runs now */
function hippoCheck(array $var, array $building): ?array
{
    $n = num((string) ($var['sbSyncErrs'] ?? '0'));
    $t = num((string) ($var['sbSynced2'] ?? '0')) ?: num((string) ($var['sbSynced'] ?? '0'));
    return $n > 0 && $t > 0 && !$building && num((string) ($var['mdResyncPos'] ?? '0')) === 0 && str_starts_with((string) ($var['mdResyncAction'] ?? ''), 'check') ? ['t' => $t, 'n' => $n] : null;
}

/** Are all the disks named in $ids («A, B») among those of $answered */
function hippoCovers(string $answered, string $ids): bool
{
    return $answered === $ids || ($answered !== '' && !array_diff(explode(', ', $ids), explode(', ', $answered)));
}

/**
 * What is known of the pools that shrank or may show an old state, by the look's keys: since when, and whether it is answered — at the Night Watchman's ($his), or by a
 * month without an answer. An answer holds for the disks it was given for, never for one more that goes
 */
function hippoKnown(array $own, array $his): array
{
    $out = [];
    foreach ($own + $his as $key => $k) {
        $h = $his[$key] ?? null;
        $same = $h !== null && empty($own[$key]['anew']) && (!isset($own[$key]) || hippoCovers((string) ($h['id'] ?? ''), (string) ($own[$key]['id'] ?? '')));
        $t = array_filter([$own[$key]['t'] ?? null, $same || !isset($own[$key]) ? $h['t'] ?? null : null], 'is_int');
        $out[$key] = ['t' => $t ? min($t) : null, 'ok' => !empty($own[$key]['ok']) || ($same && !empty($h['ok']))];
    }
    return array_filter($out, fn (array $k): bool => $k['t'] !== null);
}

/**
 * Of his own memory's `known`: a pool that shrank or may run on an old state, and since when; gone when it is over. One that shrank counts as wanted after HIPPO_SPLIT days
 * — an old state never. Another disk gone, or one more (also one nobody can name: the pool has fewer `devices`), begins anew. $devices: pool => how many it has now, 0 not known
 */
function hippoAnswered(array $known, array $look, int $now, array $devices = []): array
{
    $out = [];
    foreach ($look['members'] as $key => $x) {
        if (!in_array($x['sit'], ['split', 'shrunk'], true)) {
            continue;
        }
        $k = $known[$key] ?? null;
        $n = (int) ($devices[$x['pool']] ?? 0) ?: (int) ($k['devices'] ?? 0);
        $shrunk = $x['sit'] === 'shrunk';
        $less = $shrunk && $k !== null && $n < (int) ($k['devices'] ?? 0);
        $same = $k !== null && (!$shrunk || (hippoCovers((string) ($k['id'] ?? ''), (string) $x['id']) && !$less));
        $t = $same ? min((int) ($k['t'] ?? $now), $now) : $now;
        $out[$key] = ['sit' => $x['sit'], 'id' => (string) $x['id'], 'where' => $x['pool'], 't' => $t, 'rank' => 0, 'devices' => $n]
            + ($shrunk && $now - $t >= HIPPO_SPLIT * 86400 ? ['ok' => true] : [])
            + ($less && (string) ($k['id'] ?? '') === (string) $x['id'] || ($same && !empty($k['anew'])) ? ['anew' => true] : []);         // the Night Watchman goes by the serial alone: his answer was for fewer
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

/** The places an examination may look into: awake (or woken for it: `asleep` false), mounted, well enough to be read, not left out by the user */
function hippoMapPlaces(array $patients, array $f, ?array $skip = null): array
{
    $out = [];
    foreach ($patients as $p) {
        $n = $p['name'];
        $d = $f['disks'][$n] ?? [];
        $ill = array_filter($p['cases'], fn (array $c): bool => $c['level'] === 'bad' || in_array($c['sit'], ['reads', 'unknown'], true));
        if ($p['kind'] === 'parity' || $p['asleep'] || !$f['ready'] || ($d['fsStatus'] ?? '') !== 'Mounted' || in_array($n, $f['parity']['emulated'], true)
            || array_filter($ill, fn (array $c): bool => !in_array($c['sit'], ['reserve', 'shrunk', 'idle', 'btrfs'], true)) || officeRootSkipped($n, $skip)) {
            continue;
        }
        $out[] = (string) $n;
    }
    return $out;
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
 * The job (`php agent.php job hippocrash-map [--wake] <place> …`), a process of its own: place after place, each checked again right before — awake, unless the user had it
 * woken, and mounted — and written at once, so that one that never answers costs only itself. $hired: does he still work here
 */
function hippoMapJob(array $places, ?array $paths = null, ?callable $hired = null): int
{
    $paths ??= hippoPaths();
    $shares = array_map('strval', array_keys(readCfg((string) $paths['shares_ini'], true)));
    $apps = array_map('strval', array_keys($paths['app_shares'] ?? backupAppShares()));
    $wake = in_array('--wake', $places, true);
    foreach (array_slice(array_values(array_diff($places, ['--wake'])), 0, 200) as $n) {
        if ($hired !== null && !$hired()) {
            break;                          // let go meanwhile: nothing of his comes back
        }
        $disks = readCfg((string) $paths['disks_ini'], true);
        $names = array_map(fn ($s, $d) => (string) ($d['name'] ?? $s), array_keys($disks), $disks);
        $disks = array_combine($names, $disks);
        $d = $disks[$n] ?? null;
        if (!is_string($n) || !preg_match('/^[\w.-]{1,64}$/D', $n) || $d === null || !in_array($d['type'] ?? '', ['Data', 'Cache'], true) || ($d['fsStatus'] ?? '') !== 'Mounted'
            || (!$wake && baseAsleep($n, array_map('diskAsleep', $disks))) || officeRootSkipped($n)) {
            continue;
        }
        $seen = hippoMapLook("{$paths['mnt']}/$n", $shares, $apps);
        if ($hired === null || $hired()) {
            hippoMapKeep($n, ['id' => hippoMapId($d), 't' => time()] + $seen, $names);
        }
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
