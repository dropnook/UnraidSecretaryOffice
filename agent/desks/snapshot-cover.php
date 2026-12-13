<?php
declare(strict_types=1);

/*
 * Ms. Snapshotini's «Am I covered?» (round 1 of her page's concept, 2026-12-12): for every user share, whether her
 * schedules take it — per place its folder lies on — and which shares are a plain folder on a ZFS pool or ZFS array
 * disk (no dataset of their own: only a snapshot of the pool's root dataset holds them).
 *
 * ✓ is a promise: only when every place that holds the share is known, mounted, taken by an enabled plan and really has
 * a snapshot of hers. Anything unknown is never ✓.
 *
 * Two steps, kept apart:
 *   the look   where each share's folder lies (snapshotCoverLook()): one is_dir() per share and place, in her scan
 *              only, never in the tick, on AWAKE places only (sleepingDisks()/baseAsleep()) — a sleeping place keeps
 *              its last answer with the time of that look, and so does one that isn't mounted now (`away`), for as long
 *              as Unraid lists it. The shares come from /var/local/emhttp/shares.ini (RAM), the places from disks.ini
 *              (RAM), what is mounted there from /proc. A light scan (the page's refresh) looks again only when there
 *              is a share she never asked for there, when a ZFS place's datasets or the place's write counter changed
 *              (the mover was there), when a place is back, or when the answer is older than SNAPSHOT_COVER_EVERY; her
 *              full scan (her start, «Tour») always. A kept answer speaks only of the shares she asked for (the others:
 *              `unasked`), only of the file system it was given for, and its «not there» only for as long as nothing
 *              was written since, or the share may not write there (the others: `since`). Only the tour
 *              the person ticked («read sleeping disks too») wakes anything for it, and never a disk that can't have
 *              snapshots (xfs …): its answer comes when it is awake anyway.
 *   the rules  snapshotCover(): pure, from her state (datasets, plans, snapshots) and that look — no disk touched.
 *              Only her ENABLED plans count (her lane: nobody else's snapshots are counted or mentioned).
 *
 *   ZFS, a dataset mounted at the share's path yes: a plan takes it, or one above it recursively, and so every dataset
 *   (whatever its name)                        inside it, each with a snapshot of its own; those no plan takes make it
 *                                              «part» (`without`), those without a snapshot yet too (`waits`)
 *   ZFS, a plain folder                        yes only when a plan takes the place's root dataset, else «plain»; a
 *                                              dataset of that name that isn't mounted (`unmounted`): never yes
 *   btrfs                                      yes when a plan takes that disk (her btrfs snapshots are whole disks); a
 *                                              subvolume inside the share isn't in them: «part» (`subs`), a share that
 *                                              is one itself: «no» (`whole_sub`); not read yet: «part» (`subs_unread`)
 *   btrfs, a plain folder                      a share that came after the newest snapshot there (`fresh`) is in none: «wait»
 *   any other file system                      «nofs»: no snapshots there
 *   taken by a plan, no snapshot of it yet     «wait», never yes: yes means a snapshot of her plans is really there
 *   not mounted now                            «away»: what she last saw there, never yes
 *   the share                                  yes only when every place holding its folder is yes and no place is left
 *                                              she never looked at for it (`unseen`) or that sleeps and was written to
 *                                              since her look (`since`); «part» when a plan takes some of it;
 *                                              else «no» — nothing of hers holds it, a plain folder nobody holds
 *                                              included (the owner's choice, no fault)
 *   `gap`                                      what of a «part» (or «unknown») share the owner can change: «part»,
 *                                              «wait» (only a first snapshot is missing), «look» (only a tour or a
 *                                              mount) — null when only disks without snapshots, subvolumes (her plans
 *                                              can't take those) or a disk written to since her look are left: that
 *                                              counts as `far` (as far as it goes) and is never named as a gap — with
 *                                              nothing but `since` open it still counts as held (`n`): after every
 *                                              night of the mover the numbers would change else; its row says it
 *
 * Not listed: the office's own share and Mr. Backupsy's backup place (his).
 * In her state as `cover` (additive: an older page ignores it, a state without it shows no tile); the Team Lead's hint
 * `plain_folder` and the Dashboard's line read it from the state file.
 */

const SNAPSHOT_COVER_EVERY = 1800;      // seconds a place's answer holds on a light scan
const SNAPSHOT_COVER_NAMES = 20;        // datasets named per «without» (all are counted)

/** Where she reads from — tests: `$GLOBALS['snapshotCoverHost']` (mnt, shares_ini, shares_cfg, var_ini, is_dir, skip, mounts, images) */
function snapshotCoverHost(): array
{
    return (array) ($GLOBALS['snapshotCoverHost'] ?? []) + ['mnt' => '/mnt', 'shares_ini' => OFFICE_SHARES_INI, 'shares_cfg' => '/boot/config/shares', 'var_ini' => '/var/local/emhttp/var.ini', 'is_dir' => 'is_dir', 'skip' => null,
        'mounts' => null, 'images' => null];
}

/**
 * The ZFS datasets mounted under /mnt: mount point => dataset — from the mount table (/proc, no disk asked), so what
 * really lies there counts, never a dataset's name. The last one at a path lies on top.
 *
 * @return array<string, string>
 */
function snapshotCoverMounts(?array $table = null): array
{
    $h = snapshotCoverHost();
    if ($table === null && is_array($h['mounts'])) {
        return $h['mounts'];
    }
    $out = [];
    foreach ($table ?? mountTable() as $m) {
        if (!str_starts_with($m['mount'], '/mnt/')) {
            continue;
        }
        unset($out[$m['mount']]);
        if ($m['fs'] === 'zfs' && !str_contains($m['source'], '@')) {
            $out[$m['mount']] = $m['source'];
        }
    }
    return $out;
}

/** Can a place of this file system have snapshots of hers? */
function snapshotCoverCan(string $fs): bool
{
    return $fs === 'zfs' || $fs === 'btrfs';
}

/**
 * The places a share's folder can lie on: every array disk and pool of disks.ini with a mounted file system
 * (a pool's further devices — cache2 … — carry none). One Unraid lists but that isn't mounted now (unmountable, locked,
 * missing) is there as `away`; an empty slot (DISK_NP: no disk belongs there any more) is none. $ini: disks.ini by
 * section (tests); read when null. `writes`: Unraid's write counter of the place (numWrites, a pool's devices together;
 * kept up to date in RAM, the disk isn't asked) — missing, or 0 as after a reset, it says nothing and isn't there.
 *
 * @return array<string, array{fs: string, array: bool, away?: true, writes?: int}>
 */
function snapshotCoverPlaces(?array $ini = null): array
{
    $out = [];
    $ini ??= readCfg(disksIniFile(), true);
    $writes = function (string $place, bool $array) use ($ini): array {
        $n = 0;
        foreach ($ini as $section => $d) {
            $name = is_array($d) ? (string) ($d['name'] ?? $section) : '';
            if ($name === $place || (!$array && ($d['type'] ?? '') === 'Cache' && preg_match('/^' . preg_quote($place, '/') . '\d+$/D', $name))) {
                if (!ctype_digit((string) ($d['numWrites'] ?? ''))) {
                    return [];
                }
                $n += (int) $d['numWrites'];
            }
        }
        return $n > 0 ? ['writes' => $n] : [];
    };
    foreach ($ini as $section => $d) {
        if (!is_array($d) || !in_array($d['type'] ?? '', ['Data', 'Cache'], true)) {
            continue;
        }
        $fs = strtolower((string) ($d['fsType'] ?? ''));
        $fs = str_starts_with($fs, 'luks:') ? substr($fs, 5) : $fs;
        $fs = $fs === 'auto' ? '' : $fs;
        $name = (string) ($d['name'] ?? $section);
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{0,63}$/D', $name)) {
            continue;
        }
        if ($fs !== '' && ($d['fsStatus'] ?? 'Mounted') === 'Mounted') {
            $out[$name] = ['fs' => $fs, 'array' => $d['type'] === 'Data'] + $writes($name, $d['type'] === 'Data');
        } elseif (($d['status'] ?? '') !== 'DISK_NP'
            && !($d['type'] === 'Cache' && preg_match('/^(.*\D)\d+$/D', $name, $m) && isset($ini[$m[1]]))) {     // … cache2: cache says it
            $out[$name] = ['fs' => $fs, 'array' => $d['type'] === 'Data', 'away' => true] + $writes($name, $d['type'] === 'Data');
        }
    }
    return $out;
}

/**
 * Unraid's user shares with what the mover does with each and the array disks they may use (shares.ini; for all shares
 * var.ini — RAM both): `only` the included ones (none: all), `never` the excluded ones.
 *
 * @return array<string, array{use: string, pool: string, pool2: string, only?: list<string>, never?: list<string>}>
 */
function snapshotCoverShares(?string $ini = null): array
{
    $out = [];
    $list = fn (mixed $v): array => is_string($v) ? array_values(array_filter(array_map('trim', explode(',', $v)), fn ($x) => $x !== '')) : [];
    $var = readCfg((string) snapshotCoverHost()['var_ini']);
    $all = $list($var['shareUserInclude'] ?? '');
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
        $only = $list($s['include'] ?? '');
        $only = $only && $all ? (array_values(array_intersect($only, $all)) ?: ['-']) : ($only ?: $all);      // «-»: no disk at all
        $never = array_values(array_unique([...$list($s['exclude'] ?? ''), ...$list($var['shareUserExclude'] ?? '')]));
        $out[$name] += ($only ? ['only' => $only] : []) + ($never ? ['never' => $never] : []);
    }
    uksort($out, 'strnatcasecmp');
    return $out;
}

/**
 * May the share's files get onto this place by Unraid's settings — written there or brought by the mover? What isn't
 * known counts as yes.
 *
 * @param array{use?: string, pool?: string, pool2?: string, only?: list<string>, never?: list<string>} $share  snapshotCoverShares()
 */
function snapshotCoverMay(array $share, string $place, bool $array): bool
{
    $use = $share['use'] ?? '';
    $pools = array_filter([$share['pool'] ?? '', $share['pool2'] ?? ''], fn ($p) => $p !== '');
    if (!$array) {
        return $use !== 'no' && (!$pools || in_array($place, $pools, true));
    }
    return $use !== 'only' && !(in_array($use, ['yes', 'prefer'], true) && ($share['pool2'] ?? '') !== '')      // … pool to pool
        && (empty($share['only']) || in_array($place, $share['only'], true)) && !in_array($place, $share['never'] ?? [], true);
}

/**
 * Where the shares' folders lie: per place the shares with a folder at its top. A sleeping place is never asked — it
 * keeps what $old (her last state's `cover`) says of it, `looked` = when that was (null: never looked at since she
 * knows the place — then «not known», never «none»); one that isn't mounted now the same, as `away`. $full: her full
 * scan — every awake place; $wake (only with $full: the tour the person ticked): the sleeping ones too, as far as they
 * can have snapshots. Otherwise an awake place is asked again only when there is a share she didn't ask for, its
 * datasets (`sets`: the mover takes an emptied one away) or its write counter (`writes`) changed, when it was away, or
 * when its answer is older than SNAPSHOT_COVER_EVERY (or from a later time: the clock was set back).
 *
 * What a kept answer doesn't cover goes with it, while there is any:
 *   unasked  shares Unraid didn't list at that look and whose settings let them write there — or any, once a share that
 *            was or may have been there has gone from Unraid's list: it may be that one, renamed
 *   since    shares not there at that look that may have come since: the place sleeps or isn't mounted, its counter isn't
 *            the one of the look any more (or is missing), and Unraid's settings let the share write there, or were
 *            changed since the last scan (nobody knows what they were in between) — stays until the next look
 *   fresh    shares that came since she knows the place: the time of the look that found them (a snapshot from then or
 *            earlier may not hold them)
 * An answer given for another file system (the disk was replaced) is none.
 *
 * @param array<string, array{fs: string, array: bool, away?: true, writes?: int}> $places  snapshotCoverPlaces()
 * @param array<string, array>                          $shares  snapshotCoverShares()
 * @param array<string, bool>                           $asleep  sleepingDisks()
 * @param array<string, string>                         $mounts  snapshotCoverMounts()
 * @return array<string, array{fs: string, array: bool, asleep: bool, looked: ?int, shares: list<string>, sets?: string, away?: true, writes?: int,
 *     unasked?: list<string>, since?: list<string>, fresh?: array<string, int>}>
 */
function snapshotCoverLook(array $places, array $shares, ?array $old, array $asleep, bool $full, bool $wake, ?int $now = null, array $mounts = []): array
{
    $h = snapshotCoverHost();
    $now ??= time();
    $names = array_map('strval', array_keys($shares));
    $strings = fn (mixed $v): array => is_array($v) ? array_values(array_filter($v, 'is_string')) : [];
    $knew = $strings($old['names'] ?? null);
    $new = array_values(array_diff($names, $knew));
    // whose settings are the last scan's: their file is older than that (a minute off: the flash keeps times by 2 seconds, the
    // counter follows a write some seconds late). Every scan judges the time since the one before it; `since` keeps the rest
    $last = is_int($old['time'] ?? null) && $old['time'] <= $now ? $old['time'] - 60 : 0;
    $same = array_filter(array_diff($names, $new), function (string $n) use ($h, $last): bool {
        $file = "{$h['shares_cfg']}/$n.cfg";
        clearstatcache(true, $file);
        return is_file($file) && (int) filemtime($file) < $last;
    });
    $out = [];
    foreach ($places as $place => $p) {
        $place = (string) $place;
        $writes = $p['writes'] ?? null;             // before the look: what is written during it counts as later
        unset($p['writes']);
        $was = is_array($old['places'][$place] ?? null) ? $old['places'][$place] : null;
        if (!$knew || ($p['fs'] !== '' && is_string($was['fs'] ?? null) && $was['fs'] !== '' && $was['fs'] !== $p['fs'])) {
            $was = null;                            // a look without a single share to ask for says nothing either
        }
        $wasShares = is_array($was['shares'] ?? null) ? $strings($was['shares']) : null;
        $wasLooked = $was !== null && is_int($was['looked'] ?? null) && $was['looked'] > 0 ? $was['looked'] : null;
        if ($wasLooked === null) {
            $wasShares = null;                      // an answer without its time is none
        }
        $wasSets = is_string($was['sets'] ?? null) ? $was['sets'] : '';
        $wasWrites = is_int($was['writes'] ?? null) ? $was['writes'] : null;
        $unasked = $wasShares === null ? [] : $strings($was['unasked'] ?? null);
        $since = $wasShares === null ? [] : $strings($was['since'] ?? null);
        $gone = array_diff([...($wasShares ?? []), ...$unasked, ...$since], $names);
        $may = fn (string $n): bool => snapshotCoverMay($shares[$n], $place, $p['array']);
        $unasked = array_values(array_filter($names, fn ($n) => in_array($n, $unasked, true) || ($wasShares !== null && in_array($n, $new, true) && ($gone || $may($n)))));
        $fresh = $wasShares === null || !is_array($was['fresh'] ?? null) ? [] : array_filter($was['fresh'], 'is_int');
        $asleepNow = empty($p['away']) && baseAsleep($place, $asleep);
        if (($asleepNow || !empty($p['away'])) && $wasShares !== null && ($writes === null || $writes !== $wasWrites)) {
            array_push($since, ...array_filter(array_diff($names, $new, $wasShares), fn ($n) => $may($n) || !in_array($n, $same, true)));
        }
        $since = array_values(array_diff(array_intersect($names, $since), $unasked));
        $kept = ['looked' => $wasLooked, 'shares' => $wasShares ?? []] + ($wasSets !== '' ? ['sets' => $wasSets] : []) + ($wasWrites !== null ? ['writes' => $wasWrites] : [])
            + ($unasked ? ['unasked' => $unasked] : []) + ($since ? ['since' => $since] : []) + ($fresh ? ['fresh' => $fresh] : []);
        if (!empty($p['away'])) {
            $fs = $p['fs'] !== '' ? $p['fs'] : (is_string($was['fs'] ?? null) ? $was['fs'] : '');
            $out[$place] = ['fs' => $fs] + $p + ['asleep' => false] + $kept;
            continue;
        }
        if ($asleepNow && !($full && $wake && snapshotCoverCan($p['fs']))) {
            $out[$place] = $p + ['asleep' => true] + $kept;
            continue;
        }
        $sets = [];
        if ($p['fs'] === 'zfs') {
            foreach ($mounts as $path => $ds) {
                if (dirname((string) $path) === "/mnt/$place") {
                    $sets[] = "$path=$ds";
                }
            }
            sort($sets);
        }
        $sets = $p['fs'] === 'zfs' ? md5(implode("\n", $sets)) : '';
        if (!$full && $wasShares !== null && !$new && !$unasked && !$since && empty($was['away']) && $wasSets === $sets && $wasWrites === $writes
            && $now >= $wasLooked && $now - $wasLooked < SNAPSHOT_COVER_EVERY) {
            $out[$place] = $p + ['asleep' => false] + $kept;
            continue;
        }
        $there = [];
        foreach ($names as $n) {
            if ($h['is_dir'](rtrim((string) $h['mnt'], '/') . "/$place/$n")) {
                $there[] = $n;
            }
        }
        $fresh = array_fill_keys($wasShares === null ? [] : array_intersect($there, [...$unasked, ...$new]), $now) + array_intersect_key($fresh, array_flip($there));
        $out[$place] = $p + ['asleep' => false, 'looked' => $now, 'shares' => $there] + ($sets !== '' ? ['sets' => $sets] : []) + ($writes !== null ? ['writes' => $writes] : [])
            + ($fresh ? ['fresh' => $fresh] : []);
    }
    return $out;
}

/**
 * The shares Docker's and libvirt's image lie in (docker.cfg, domain.cfg): always in use while those services run, so
 * the mover leaves them where they are — and always Unraid's own `system`.
 *
 * @return list<string>
 */
function snapshotCoverImages(): array
{
    $h = snapshotCoverHost();
    if (is_array($h['images'])) {
        return array_values($h['images']);
    }
    $out = ['system'];
    foreach ([readCfg('/boot/config/docker.cfg')['DOCKER_IMAGE_FILE'] ?? '', readCfg('/boot/config/domain.cfg')['IMAGE_FILE'] ?? ''] as $file) {
        if (is_string($file) && preg_match('#^/mnt/[^/]+/([^/]+)/#', $file, $m)) {
            $out[] = $m[1];
        }
    }
    return array_values(array_unique($out));
}

/**
 * What helps a plain folder on a ZFS place: Unraid's mover makes it a dataset (the share away from the place and back)
 *   mover      both ways
 *   once       away only: files of the share belong on the array too, and the way back would bring all of them to the
 *              pool — the next file written to the pool makes the dataset
 * or else only a plan of the whole place, because
 *   name       ZFS takes no such name (letters, digits, blank and - _ . : only): once the folder is gone, nothing could
 *              be written to the share there any more
 *   system     Docker's or libvirt's image lies in it: in use as long as they run
 *   none       there is no other side for the mover (a pool without an array, an array without a pool)
 *   unmounted  a dataset of that name is there already, not mounted
 *
 * @param array<string, array> $look    snapshotCoverLook()
 * @param list<string>         $on      the places the share lies on
 * @param string               $use     shares.ini's useCache: yes, no, only, prefer
 * @param list<string>         $images  snapshotCoverImages()
 */
function snapshotCoverWay(string $share, string $place, array $look, array $on, string $use, array $images, bool $unmounted = false): string
{
    if (!preg_match('/^[A-Za-z0-9_.: -]+$/D', $share)) {
        return 'name';
    }
    if ($unmounted) {
        return 'unmounted';
    }
    if (in_array($share, $images, true)) {
        return 'system';
    }
    $array = !empty($look[$place]['array']);
    if (!array_filter($look, fn ($p) => empty($p['away']) && !empty($p['array']) !== $array)) {
        return 'none';
    }
    $files = array_filter($on, fn ($o) => !empty($look[$o]['array']));
    return !$array && $files && in_array($use, ['yes', 'no'], true) ? 'once' : 'mover';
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
 * snapshotCoverShares(), $skip the shares left out, $mounts from snapshotCoverMounts() (null: each dataset where its
 * mountpoint says), $images from snapshotCoverImages().
 *
 * @return array{time: int, names: list<string>, places: array, shares: list<array>, plain: array<string, list<string>>, n: int, far: int, of: int, newest: ?int}
 */
function snapshotCover(array $state, array $look, array $shares, array $skip = [], ?int $now = null, ?array $mounts = null, array $images = ['system']): array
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
    $says = [];                             // where each dataset says it is mounted
    foreach ($vols as $name => $v) {
        if (is_string($v['mount'] ?? null)) {
            $says[$v['mount']] = (string) $name;
        }
    }
    $mounts ??= $says;
    $disks = [];
    foreach ((array) ($state['btrfs']['devices'] ?? []) as $d) {
        if (is_array($d) && is_string($d['name'] ?? null) && is_string($d['mount'] ?? null)) {
            $disks[$d['name']] = $d;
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
    $named = fn (string $key, array $names): array => $names ? [$key => array_slice($names, 0, SNAPSHOT_COVER_NAMES), "{$key}_n" => count($names)] : [];

    /** a share on a dataset of its own */
    $parent = is_string($state['zfs']['docker_parent'] ?? null) ? $state['zfs']['docker_parent'] : null;
    $dataset = function (string $ds, string $name, string $path) use ($vols, $mounts, $taking, $newestOf, $named, $parent): array {
        $inside = [];
        foreach ($vols as $vn => $v) {
            $vn = (string) $vn;
            if (empty($v['partner']) && str_starts_with($vn, "$ds/")) {
                $inside[$vn] = substr($vn, strlen($ds) + 1);
            }
        }
        foreach ($mounts as $at => $vn) {
            if (str_starts_with((string) $at, "$path/") && $vn !== $ds && empty($vols[$vn]['partner'])
                && (isset($vols[$vn]) || !snapshotIsDockerLayer($vn, 'legacy', $parent))) {       // (Docker's layers aren't in her list: no datasets inside)
                $inside[$vn] ??= substr((string) $at, strlen($path) + 1);       // one from elsewhere, mounted in here
            }
        }
        $ids = $taking($ds);
        $own = $newestOf($ds, $ids);
        $without = $waits = $deep = [];
        $top = (int) $own;
        foreach ($inside as $vn => $short) {
            $got = $taking((string) $vn);
            $t = $newestOf((string) $vn, $got);
            $top = max($top, (int) $t);
            $deep = array_merge($deep, $got);
            if (!$got) {
                $without[] = $short;
            } elseif ($t === null) {
                $waits[] = $short;
            }
        }
        $e = ['kind' => 'dataset', 'ds' => $ds, 'inside' => count($inside), 'newest' => $top ?: null];
        if ($ids) {
            $wait = $top === 0;                     // nothing of it has a snapshot yet
            $waits = $wait ? [] : array_merge($own === null ? [$name] : [], $waits);
            return $e + ['state' => $without || $waits ? 'part' : ($wait ? 'wait' : 'yes'), 'plans' => $ids] + $named('without', $without) + $named('waits', $waits);
        }
        // only datasets inside it are taken: the share's own files are in no snapshot
        return $e + ($deep ? ['state' => 'part', 'plans' => array_values(array_unique($deep)), 'only' => count($inside) - count($without)] : ['state' => 'no']);
    };
    /** a snapshot of a whole place from before the share came there doesn't hold it */
    $holds = fn (?int $t, string $place, string $name): ?int => $t !== null && $t <= (int) ($look[$place]['fresh'][$name] ?? 0) ? null : $t;
    /** a share as a plain folder on ZFS: only the place's root dataset holds it — recursive or not, it holds its own folders */
    $folder = function (string $place, string $name) use ($mounts, $taking, $newestOf, $holds): array {
        $root = $mounts["/mnt/$place"] ?? $place;
        $ids = $taking($root, false);
        $t = $holds($newestOf($root, $ids), $place, $name);
        return ['kind' => 'folder', 'ds' => $root, 'state' => !$ids ? 'plain' : ($t === null ? 'wait' : 'yes'), 'plans' => $ids, 'newest' => $t];
    };
    /** a share on a btrfs disk: her snapshots are whole disks, without the subvolumes inside */
    $btrfs = function (string $place, string $name) use ($disks, $plans, $newestOf, $holds): array {
        $mount = $disks[$place]['mount'] ?? null;
        $ids = [];
        foreach ($plans as $pl) {
            if ($mount !== null && in_array("btrfs:$mount", $pl['targets'], true)) {
                $ids[] = (string) $pl['id'];
            }
        }
        $subs = $disks[$place]['subs'] ?? null;
        $in = is_array($subs) && is_array($subs[$name] ?? null) ? array_values(array_filter((array) ($subs[$name]['names'] ?? []), 'is_string')) : [];
        if ($in === ['']) {
            return ['state' => 'no', 'ds' => $mount, 'plans' => $ids, 'whole_sub' => true];      // not in the disk's snapshot
        }
        if (!$ids) {
            return ['state' => 'no'] + ($mount !== null ? ['ds' => $mount] : []);
        }
        $t = $holds($newestOf($mount, $ids), $place, $name);
        $e = ['ds' => $mount, 'plans' => $ids, 'newest' => $t];
        if ($in) {
            return $e + ['state' => 'part', 'subs' => $in, 'subs_n' => max(count($in), (int) ($subs[$name]['n'] ?? 0))];
        }
        if (!is_array($subs)) {
            return $e + ['state' => $t === null ? 'wait' : 'part', 'subs_unread' => true];
        }
        return $e + ['state' => $t === null ? 'wait' : 'yes'];
    };

    /** what the owner can change of one place: part | wait | look, or null (the top of this file) */
    $todo = fn (array $e): ?string => match (true) {
        $e['state'] === 'away', !empty($e['subs_unread']) && $e['state'] === 'part' => 'look',
        $e['state'] === 'wait', !empty($e['subs']) && $e['newest'] === null => 'wait',
        !empty($e['subs']), !empty($e['whole_sub']), in_array($e['state'], ['yes', 'nofs'], true) => null,
        $e['state'] === 'part' && !empty($e['waits_n']) && empty($e['without_n']) => 'wait',
        default => 'part',
    };
    $rows = [];
    $plain = [];
    $n = $far = 0;
    $top = null;
    foreach ($shares as $name => $ini) {
        $name = (string) $name;
        if (in_array($name, $skip, true)) {
            continue;
        }
        $places = [];
        $unseen = $since = [];
        foreach ($look as $place => $p) {
            $place = (string) $place;
            $fs = (string) ($p['fs'] ?? '');
            $path = "/mnt/$place/$name";
            $there = in_array($name, (array) ($p['shares'] ?? []), true);
            $ds = $fs === 'zfs' && empty($p['away']) ? ($mounts[$path] ?? null) : null;
            // a dataset that belongs there but isn't mounted: what is in it nobody sees, so nothing may call it held
            $off = $ds === null && $fs === 'zfs' ? ($says[$path] ?? null) : null;
            $never = ($p['looked'] ?? null) === null || (!$there && in_array($name, (array) ($p['unasked'] ?? []), true));
            if ($never && $ds === null) {
                $unseen[] = $place;
            } elseif ($ds === null && !$there && $off === null && in_array($name, (array) ($p['since'] ?? []), true)) {
                $since[] = $place;
            }
            if ($ds === null && !$there && ($off === null || $never)) {
                continue;
            }
            $e = ['place' => $place, 'fs' => $fs, 'kind' => 'disk', 'plans' => [], 'newest' => null]
                + (!empty($p['asleep']) ? ['asleep' => true, 'looked' => $p['looked'] ?? null] : []);
            if (!empty($p['away'])) {
                $got = ['state' => 'away', 'looked' => $p['looked'] ?? null];
            } elseif ($ds !== null) {
                $got = $dataset($ds, $name, $path);
            } elseif ($fs === 'zfs' && $there) {
                $got = $folder($place, $name);
                if ($off !== null) {
                    $got = ['state' => $got['state'] === 'plain' ? 'plain' : 'part', 'unmounted' => $off] + $got;
                }
            } elseif ($fs === 'zfs') {
                $got = ['state' => 'away', 'unmounted' => $off];
            } elseif ($fs === 'btrfs') {
                $got = $btrfs($place, $name);
            } else {
                $got = ['state' => 'nofs'];
            }
            $places[] = $got + $e;
        }
        $on = array_column($places, 'place');
        foreach ($places as $i => $e) {
            if ($e['state'] === 'plain') {
                $plain[$e['place']][] = $name;
                $places[$i]['way'] = snapshotCoverWay($name, $e['place'], $look, $on, (string) ($ini['use'] ?? 'no'), $images, isset($e['unmounted']));
            }
        }
        // the share: «yes» when every place is and none is unknown; «part» when a plan takes some of it (held, held in part, or
        // waiting for its first snapshot); else nothing of hers holds it — «no» (a plain folder nobody holds too), «nofs» when
        // no place can have snapshots at all
        $states = array_values(array_unique(array_column($places, 'state')));
        $known = array_values(array_diff($states, ['away']));
        if ($known && !array_intersect($states, ['yes', 'part', 'wait'])) {
            $since = [];                    // nothing of hers holds it, whatever came since: nothing to say
        }
        $state1 = !$known ? ($places || $unseen || $since ? 'unknown' : 'none')
            : ($states === ['yes'] && !$unseen && !$since ? 'yes' : (array_intersect($states, ['yes', 'part', 'wait']) ? 'part' : ($known === ['nofs'] ? 'nofs' : 'no')));
        // what of it the owner can change (the top of this file)
        $gap = null;
        if ($state1 === 'part' || $state1 === 'unknown') {
            $open = array_map($todo, $places);
            $lookable = array_filter($unseen, fn ($u) => !empty($look[$u]['away']) || snapshotCoverCan((string) ($look[$u]['fs'] ?? '')));
            $gap = in_array('part', $open, true) ? 'part' : (in_array('wait', $open, true) ? 'wait' : ($lookable || in_array('look', $open, true) ? 'look' : null));
        }
        $held = $states === ['yes'] && !$unseen;        // … but for `since`
        $n += $held ? 1 : 0;
        $far += $state1 === 'part' && $gap === null && !$held ? 1 : 0;
        foreach ($places as $e) {
            $top = max((int) $top, (int) $e['newest']) ?: $top;
        }
        $rows[] = ['name' => $name, 'state' => $state1, 'gap' => $gap, 'use' => $ini['use'] ?? 'no', 'pool' => $ini['pool'] ?? '', 'pool2' => $ini['pool2'] ?? '', 'places' => $places]
            + ($unseen ? ['unseen' => $unseen] : []) + ($since ? ['since' => $since] : []);
    }
    return [
        'time'   => $now ?? time(),
        'names'  => array_map('strval', array_keys($shares)),
        'places' => $look,
        'shares' => $rows,
        'plain'  => $plain,           // per ZFS place the plain folders no plan holds (none when a plan takes its root)
        'n'      => $n,               // held whole, as far as she knows (those with only `since` open too)
        'far'    => $far,             // held as far as it goes: nothing left the owner can change
        'of'     => count($rows),
        'newest' => $top,
    ];
}

/**
 * `cover` for her state, in her scan: the look (awake places only) and the rules. Never breaks a scan — what fails
 * is logged and her last answer kept. $old: her last state's `cover`. $wake counts only with $full: the tour the person
 * ticked. Everything else that wakes a pool (a plan, «wake and hold» …) wakes that pool alone, never a disk for this.
 */
function snapshotCoverScan(array $state, ?array $old, bool $full, bool $wake): ?array
{
    try {
        $shares = snapshotCoverShares();
        if (!$shares && !empty($old['names'])) {        // Unraid lists none just now (the array starting …): what she knew stays for the next scan
            return array_intersect_key($old, ['time' => 1, 'names' => 1, 'places' => 1]) + snapshotCover($state, [], []);
        }
        $mounts = snapshotCoverMounts();
        $look = snapshotCoverLook(snapshotCoverPlaces(), $shares, $old, sleepingDisks(), $full, $wake, null, $mounts);
        return snapshotCover($state, $look, $shares, snapshotCoverSkip(), null, $mounts, snapshotCoverImages());
    } catch (Throwable $e) {
        logLine('Ms. Snapshotini: «Am I covered?» not looked at: ' . $e->getMessage());
        return $old;
    }
}

/**
 * The Team Lead's hint `plain_folder`, from her state file alone (no disk, no pool asked): one per ZFS place with
 * plain folders that no plan of hers holds, while she has one — `plain` is empty for a place whose root dataset a plan takes. The file
 * lies on the pool: only entries in exactly her shape count.
 *
 * @return list<array>
 */
function snapshotCoverFindings(?array $state): array
{
    $out = [];
    if (!is_array($state['plans']['plans'] ?? null) || !$state['plans']['plans']) {
        return [];           // no schedule: she snapshots nothing on her own, so nothing is missing in it
    }
    foreach (is_array($state['cover']['plain'] ?? null) ? $state['cover']['plain'] : [] as $place => $names) {
        $names = is_array($names) ? array_values(array_filter($names, fn ($n) => is_string($n) && $n !== '' && !str_contains($n, '/'))) : [];
        if ($names && preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{0,63}$/D', (string) $place)) {
            $out[] = finding('plain_folder', 'hint', false, ['pool' => (string) $place,
                'folders' => implode(', ', array_slice($names, 0, 8)) . (count($names) > 8 ? ' …' : '')], '#/snapshot/covered');
        }
    }
    return $out;
}
