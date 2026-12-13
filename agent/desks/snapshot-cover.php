<?php
declare(strict_types=1);

/*
 * Ms. Snapshotini's «Am I covered?» (round 1 of her page's concept, 2026-12-12): for every user share, whether her
 * schedules take it — per place its folder lies on — and which shares are a plain folder on a ZFS pool or ZFS array
 * disk (no dataset of their own: only a snapshot of the pool's root dataset holds them).
 *
 * Two steps, kept apart:
 *   the look   where each share's folder lies (snapshotCoverLook()): one is_dir() per share and place, in her scan
 *              only, never in the tick, on AWAKE places only (sleepingDisks()/baseAsleep()) — a sleeping place keeps
 *              its last answer with the time of that look. The shares come from /var/local/emhttp/shares.ini (RAM),
 *              the places from disks.ini (RAM). A light scan (the page's refresh) looks again only when the list of
 *              shares changed or the answer is older than SNAPSHOT_COVER_EVERY; her full scan (her start, «Tour»)
 *              always, with «wake» the sleeping ones too.
 *   the rules  snapshotCover(): pure, from her state (datasets, plans, snapshots) and that look — no disk touched.
 *              Only her ENABLED plans count (her lane: nobody else's snapshots are counted or mentioned).
 *
 *   ZFS, the share's dataset <place>/<share>   yes: a plan takes it, or one above it recursively; the datasets inside
 *                                              it that no plan takes make it «part» (`without`)
 *   ZFS, a plain folder                        yes only when a plan takes the place's root dataset, else «plain»
 *   btrfs                                      yes when a plan takes that disk (her btrfs snapshots are whole disks)
 *   any other file system                      «nofs»: no snapshots there
 *   taken by a plan, no snapshot of it yet     «wait», never yes: yes means a snapshot of her plans is really there
 *   the share                                  yes only when every place holding its folder is yes; «part» when a plan
 *                                              takes some of it; else «no» — nothing of hers holds it, a plain folder
 *                                              nobody holds included (the owner's choice, no fault)
 *
 * Not listed: the office's own share and Mr. Backupsy's backup place (his).
 * In her state as `cover` (additive: an older page ignores it, a state without it shows no tile); the Team Lead's hint
 * `plain_folder` and the Dashboard's line read it from the state file.
 */

const SNAPSHOT_COVER_EVERY = 1800;      // seconds a place's answer holds on a light scan
const SNAPSHOT_COVER_NAMES = 20;        // datasets named per «without» (all are counted)

/** Where she reads from — tests: `$GLOBALS['snapshotCoverHost']` (mnt, shares_ini, is_dir, skip) */
function snapshotCoverHost(): array
{
    return (array) ($GLOBALS['snapshotCoverHost'] ?? []) + ['mnt' => '/mnt', 'shares_ini' => OFFICE_SHARES_INI, 'is_dir' => 'is_dir', 'skip' => null];
}

/**
 * The places a share's folder can lie on: every array disk and pool of disks.ini with a mounted file system
 * (a pool's further devices — cache2 … — carry none). $ini: disks.ini by section (tests); read when null.
 *
 * @return array<string, array{fs: string, array: bool}>
 */
function snapshotCoverPlaces(?array $ini = null): array
{
    $out = [];
    foreach ($ini ?? readCfg(disksIniFile(), true) as $section => $d) {
        if (!is_array($d) || !in_array($d['type'] ?? '', ['Data', 'Cache'], true)) {
            continue;
        }
        $fs = strtolower((string) ($d['fsType'] ?? ''));
        $fs = str_starts_with($fs, 'luks:') ? substr($fs, 5) : $fs;
        $name = (string) ($d['name'] ?? $section);
        if ($fs === '' || $fs === 'auto' || ($d['fsStatus'] ?? 'Mounted') !== 'Mounted' || !preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{0,63}$/D', $name)) {
            continue;
        }
        $out[$name] = ['fs' => $fs, 'array' => $d['type'] === 'Data'];
    }
    return $out;
}

/**
 * Unraid's user shares with what the mover does with each (shares.ini, RAM).
 *
 * @return array<string, array{use: string, pool: string, pool2: string}>
 */
function snapshotCoverShares(?string $ini = null): array
{
    $out = [];
    foreach (readCfg($ini ?? (string) snapshotCoverHost()['shares_ini'], true) as $name => $s) {
        $name = (string) $name;
        if (!is_array($s) || $name === '' || $name === '.' || $name === '..' || str_contains($name, '/') || str_contains($name, "\0")) {
            continue;
        }
        $out[$name] = [
            'use'   => is_string($s['useCache'] ?? null) ? $s['useCache'] : 'no',
            'pool'  => is_string($s['cachePool'] ?? null) ? $s['cachePool'] : '',
            'pool2' => is_string($s['cachePool2'] ?? null) ? $s['cachePool2'] : '',
        ];
    }
    uksort($out, 'strnatcasecmp');
    return $out;
}

/**
 * Where the shares' folders lie: per place the shares with a folder at its top. A sleeping place is never asked — it
 * keeps what $old (her last state's `cover`) says of it, `looked` = when that was (null: never looked at since she
 * knows the place — then «not known», never «none»). $full: her full scan — every awake place; $wake: the sleeping
 * ones too, only ever because the user asked for it. Otherwise an awake place is asked again only when the list of
 * shares changed or its answer is older than SNAPSHOT_COVER_EVERY (or from a later time: the clock was set back).
 *
 * @param array<string, array{fs: string, array: bool}> $places
 * @param list<string>                                  $names   the shares
 * @param array<string, bool>                           $asleep  sleepingDisks()
 * @return array<string, array{fs: string, array: bool, asleep: bool, looked: ?int, shares: list<string>}>
 */
function snapshotCoverLook(array $places, array $names, ?array $old, array $asleep, bool $full, bool $wake, ?int $now = null): array
{
    $h = snapshotCoverHost();
    $now ??= time();
    $same = is_array($old['names'] ?? null) && $old['names'] === $names;
    $out = [];
    foreach ($places as $place => $p) {
        $place = (string) $place;
        $was = is_array($old['places'][$place] ?? null) ? $old['places'][$place] : null;
        $wasShares = $was !== null && is_array($was['shares'] ?? null) ? array_values(array_filter($was['shares'], 'is_string')) : null;
        $wasLooked = $was !== null && is_int($was['looked'] ?? null) && $was['looked'] > 0 ? $was['looked'] : null;
        if ($wasLooked === null) {
            $wasShares = null;                      // an answer without its time is none
        }
        if (baseAsleep($place, $asleep) && !$wake) {
            $out[$place] = $p + ['asleep' => true, 'looked' => $wasLooked, 'shares' => $wasShares ?? []];
            continue;
        }
        if (!$full && !$wake && $same && $wasShares !== null && $now >= $wasLooked && $now - $wasLooked < SNAPSHOT_COVER_EVERY) {
            $out[$place] = $p + ['asleep' => false, 'looked' => $wasLooked, 'shares' => $wasShares];
            continue;
        }
        $there = [];
        foreach ($names as $n) {
            if ($h['is_dir'](rtrim((string) $h['mnt'], '/') . "/$place/$n")) {
                $there[] = $n;
            }
        }
        $out[$place] = $p + ['asleep' => false, 'looked' => $now, 'shares' => $there];
    }
    return $out;
}

/**
 * The shares she doesn't list: the office's own and Mr. Backupsy's backup place (his lane)
 *
 * @return list<string>
 */
function snapshotCoverSkip(): array
{
    $h = snapshotCoverHost();
    if (is_array($h['skip'])) {
        return array_values($h['skip']);
    }
    $place = backupPlaceShare(backupReadSettings(BACKUP_DATA_DIR . '/settings.ini'))['share'];
    return array_values(array_unique(array_filter([BACKUP_OFFICE_SHARE, $place], fn ($s) => is_string($s) && $s !== '')));
}

/**
 * «Am I covered?» — the rules at the top of this file, from her state alone: $state with `zfs`, `btrfs` and `plans`
 * as her scan has them (the snapshots marked with whose they are), $look from snapshotCoverLook(), $shares from
 * snapshotCoverShares(), $skip the shares left out.
 *
 * @return array{time: int, names: list<string>, places: array, shares: list<array>, plain: array<string, list<string>>, n: int, of: int, newest: ?int}
 */
function snapshotCover(array $state, array $look, array $shares, array $skip = [], ?int $now = null): array
{
    $plans = [];
    foreach ((array) ($state['plans']['plans'] ?? []) as $p) {
        if (is_array($p) && is_string($p['id'] ?? null) && !empty($p['enabled']) && is_array($p['targets'] ?? null)) {
            $plans[] = $p;
        }
    }
    $vols = [];
    foreach ((array) ($state['zfs']['volumes'] ?? []) as $v) {
        if (is_array($v) && is_string($v['name'] ?? null)) {
            $vols[$v['name']] = $v;
        }
    }
    $mounts = [];
    foreach ((array) ($state['btrfs']['devices'] ?? []) as $d) {
        if (is_array($d) && is_string($d['name'] ?? null) && is_string($d['mount'] ?? null)) {
            $mounts[$d['name']] = $d['mount'];
        }
    }
    // her plans' newest snapshot per dataset (ZFS) or disk (btrfs) and plan
    $newest = [];
    foreach (['zfs', 'btrfs'] as $fs) {
        foreach ((array) ($state[$fs]['snapshots'] ?? []) as $s) {
            if (is_array($s) && ($s['src']['lane'] ?? '') === 'hers' && ($s['src']['by'] ?? '') === 'plan' && is_string($s['src']['plan'] ?? null) && is_string($s['ds'] ?? null)) {
                $newest[$s['ds']][$s['src']['plan']] = max($newest[$s['ds']][$s['src']['plan']] ?? 0, (int) ($s['t'] ?? 0));
            }
        }
    }
    /** the plans that take a ZFS dataset: itself, or — $above — one above it recursively */
    $taking = function (string $ds, bool $above = true) use ($plans): array {
        $ids = [];
        foreach ($plans as $p) {
            foreach ($p['targets'] as $t) {
                if (!is_string($t) || !str_starts_with($t, 'zfs:')) {
                    continue;
                }
                $n = substr($t, 4);
                if ($n === $ds || ($above && !empty($p['recursive']) && str_starts_with($ds, "$n/"))) {
                    $ids[$p['id']] = true;
                }
            }
        }
        return array_map('strval', array_keys($ids));
    };
    $newestOf = function (string $key, array $ids) use ($newest): ?int {
        $t = 0;
        foreach ($ids as $id) {
            $t = max($t, (int) ($newest[$key][$id] ?? 0));
        }
        return $t > 0 ? $t : null;
    };

    $rows = [];
    $plain = [];
    $n = 0;
    $top = null;
    $neverLooked = false;
    foreach ($look as $p) {
        $neverLooked = $neverLooked || (!empty($p['asleep']) && ($p['looked'] ?? null) === null);
    }
    foreach ($shares as $name => $ini) {
        $name = (string) $name;
        if (in_array($name, $skip, true)) {
            continue;
        }
        $places = [];
        foreach ($look as $place => $p) {
            $place = (string) $place;
            $fs = (string) ($p['fs'] ?? '');
            $ds = "$place/$name";
            $isDs = $fs === 'zfs' && isset($vols[$ds]);
            if (!$isDs && !in_array($name, (array) ($p['shares'] ?? []), true)) {
                continue;
            }
            $e = ['place' => $place, 'fs' => $fs, 'kind' => 'disk', 'state' => 'nofs', 'plans' => [], 'newest' => null]
                + (!empty($p['asleep']) ? ['asleep' => true, 'looked' => $p['looked'] ?? null] : []);
            if ($isDs) {
                $ids = $taking($ds);
                $inside = $without = $deep = [];
                foreach ($vols as $vn => $v) {
                    if (str_starts_with($vn, "$ds/") && empty($v['partner'])) {
                        $inside[] = $vn;
                        $got = $taking($vn);
                        if ($got) {
                            $deep = array_merge($deep, $got);
                        } else {
                            $without[] = substr($vn, strlen($ds) + 1);
                        }
                    }
                }
                $e['kind'] = 'dataset';
                $e['inside'] = count($inside);
                if ($ids) {
                    $e['state'] = $without ? 'part' : 'yes';
                    $e['plans'] = $ids;
                    $e['newest'] = $newestOf($ds, $ids);
                    if ($without) {
                        $e['without'] = array_slice($without, 0, SNAPSHOT_COVER_NAMES);
                        $e['without_n'] = count($without);
                    }
                } elseif ($deep) {
                    // only datasets inside it are taken: the share's own files are in no snapshot
                    $e['state'] = 'part';
                    $e['plans'] = array_values(array_unique($deep));
                    $e['only'] = count($inside) - count($without);
                } else {
                    $e['state'] = 'no';
                }
            } elseif ($fs === 'zfs') {
                $ids = $taking($place, false);           // the root dataset itself: recursive or not, it holds its own folders
                $e['kind'] = 'folder';
                $e['state'] = $ids ? 'yes' : 'plain';
                $e['plans'] = $ids;
                $e['newest'] = $newestOf($place, $ids);
                if (!$ids) {
                    $plain[$place][] = $name;
                }
            } elseif ($fs === 'btrfs') {
                $mount = $mounts[$place] ?? null;
                $ids = [];
                foreach ($plans as $pl) {
                    if ($mount !== null && in_array("btrfs:$mount", $pl['targets'], true)) {
                        $ids[] = (string) $pl['id'];
                    }
                }
                $e['state'] = $ids ? 'yes' : 'no';
                $e['plans'] = $ids;
                $e['newest'] = $mount !== null ? $newestOf($mount, $ids) : null;
            }
            // «yes» only once a snapshot of those plans is really there: taken by a plan that never made one (a disk that
            // always sleeps and is skipped) is «wait» — in a plan, nothing held yet
            if ($e['state'] === 'yes' && $e['newest'] === null) {
                $e['state'] = 'wait';
            }
            $places[] = $e;
        }
        // the share: «yes» when every place is; «part» when a plan takes some of it (held, held in part, or waiting for
        // its first snapshot); else nothing of hers holds it — «no» (a plain folder nobody holds too), «nofs» when no
        // place can have snapshots at all
        $states = array_values(array_unique(array_column($places, 'state')));
        $state1 = !$places ? ($neverLooked ? 'unknown' : 'none')
            : ($states === ['yes'] ? 'yes' : (array_intersect($states, ['yes', 'part', 'wait']) ? 'part' : ($states === ['nofs'] ? 'nofs' : 'no')));
        $n += $state1 === 'yes' ? 1 : 0;
        foreach ($places as $e) {
            $top = max((int) $top, (int) $e['newest']) ?: $top;
        }
        $rows[] = ['name' => $name, 'state' => $state1, 'use' => $ini['use'] ?? 'no', 'pool' => $ini['pool'] ?? '', 'pool2' => $ini['pool2'] ?? '', 'places' => $places];
    }
    return [
        'time'   => $now ?? time(),
        'names'  => array_map('strval', array_keys($shares)),
        'places' => $look,
        'shares' => $rows,
        'plain'  => $plain,           // per ZFS place the plain folders no plan holds (none when a plan takes its root)
        'n'      => $n,
        'of'     => count($rows),
        'newest' => $top,
    ];
}

/**
 * `cover` for her state, in her scan: the look (awake places only) and the rules. Never breaks a scan — what fails
 * is logged and her last answer kept. $old: her last state's `cover`.
 */
function snapshotCoverScan(array $state, ?array $old, bool $full, bool $wake): ?array
{
    try {
        $shares = snapshotCoverShares();
        $look = snapshotCoverLook(snapshotCoverPlaces(), array_map('strval', array_keys($shares)), $old, sleepingDisks(), $full, $wake);
        return snapshotCover($state, $look, $shares, snapshotCoverSkip());
    } catch (Throwable $e) {
        logLine('Ms. Snapshotini: «Am I covered?» not looked at: ' . $e->getMessage());
        return $old;
    }
}

/**
 * The Team Lead's hint `plain_folder`, from her state file alone (no disk, no pool asked): one per ZFS place with
 * plain folders that no plan of hers holds — `plain` is empty for a place whose root dataset a plan takes. The file
 * lies on the pool: only entries in exactly her shape count.
 *
 * @return list<array>
 */
function snapshotCoverFindings(?array $state): array
{
    $out = [];
    foreach (is_array($state['cover']['plain'] ?? null) ? $state['cover']['plain'] : [] as $place => $names) {
        $names = is_array($names) ? array_values(array_filter($names, fn ($n) => is_string($n) && $n !== '' && !str_contains($n, '/'))) : [];
        if ($names && preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{0,63}$/D', (string) $place)) {
            $out[] = finding('plain_folder', 'hint', false, ['pool' => (string) $place,
                'folders' => implode(', ', array_slice($names, 0, 8)) . (count($names) > 8 ? ' …' : '')], '#/snapshot/covered');
        }
    }
    return $out;
}
