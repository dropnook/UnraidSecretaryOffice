<?php
declare(strict_types=1);

/*
 * What an interrupted move of the office's can leave in a share — swept by the .plg's remove (2026-12-10, the owner: «nothing
 * of USO behind»; the files the office moved may stay where they are, a copy or a duplicate of ours may not). Run as
 * `php agent.php job remove-leftovers` while the plugin's scripts and the data folder are still there (the shares come from
 * Jack Streamer's and Ms. Moverelli's settings), after `agent.sh release` (nothing of the office runs any more; the remove
 * refuses while one of their runs goes).
 *
 * The same sweep runs when Jack Streamer or Ms. Moverelli is let go (2026-12-10, the owner): their let-go's clearing
 * (agent/lib/letgo.php) reads their shares before their settings go and starts it in the background
 * (officeLeftoversLetGo(): `php agent.php job letgo-leftovers <desk> <shares>`) — one implementation for both.
 *
 * What a run that was killed (SIGKILL, a power cut) can leave, and what goes (only a plain file, not changed for
 * LEFTOVER_QUIET s — nobody is writing it). A copy goes only when it is proven to hold nothing the original doesn't
 * (1.99.7, the review: size and mtime were a guess — a file retagged in place keeps its mtime): its bytes read side by
 * side with the original's (officeLeftoverSame(), like `cmp`):
 *   gather       `.uso-gather-copy` in a folder on an array disk: the gather's own name for its copy before it is sure —
 *                its original is deleted only after the copy got its real name, so it is still there (gather/README.md)
 *   partial      `<name>.partial`: Unraid's move binary's (Ms. Moverelli's runs, Jack Streamer's way back) and Smart Mover's
 *                own copy before its rename — only while `<name>` is still a file on another disk or pool of the share
 *                (Smart Mover's office_partial_leftovers(), the same place) and the partial is the start of it, byte for byte
 *   rsync        `.<name>.XXXXXX` on Jack Streamer's pool: rsync's temporary file of a fill — only while `<name>` is still
 *                on an array disk (its source) and the temporary file is the start of it, byte for byte
 *   jack-copy    `.uso-jack-copy-<hex>` (or rsync's `..uso-jack-copy-<hex>.XXXXXX`) on any disk or pool of the share: Jack
 *                Streamer's fill copy under its temporary name (1.99.8; a mover may have carried it to an array disk) — only
 *                while its real name lies beside it (the name whose hash it carries, in the same folder) and the copy is the
 *                start of that file, byte for byte (all of it: the same file). Without its real name beside it: unclear
 *   duplicate    a file on Jack Streamer's pool that is also on an array disk under the same path, same size, same mtime
 *                (rsync -a keeps it) and the same bytes: a fill killed after the copy and before the source went — the
 *                pool's copy goes, the array's original stays (what his own dropCopy() does)
 * Every one of Unraid's own disks and pools is looked at, a sleeping one too (1.99.7, the owner: a let-go and the remove
 * are one click of his — a disk woken once is harmless; the desks' own runs still never wake one). Only Unraid's own
 * (officeUnraidBases(): disks.ini's data disks, the pools' configs on the flash — never an Unassigned Devices pool).
 * Unclear stays and is named, always (`unsure`, the paths in `unclear`, at most LEFTOVER_NAMED): every `.partial` that
 * isn't proven (its original elsewhere with other bytes, or nowhere — another tool's stays), rsync's shape whose source
 * is there with other bytes, and a file on Jack Streamer's pool that is on an array disk too but not the same (neither
 * side is sure). Mounts are not crossed, links
 * never followed, `.zfs`, the storerooms and the restore asides never entered. At most LEFTOVER_BUDGET s (`cut`; a
 * comparison cut short leaves its file, the sweep stops).
 *
 * The plugin's remove goes further (officeRemoveLeftoversJob()): the office's holds on snapshots released
 * (officeReleaseHolds() — the snapshots stay, deletable), Ms. Dustdevil's storerooms and Mr. Restori's set-aside folders
 * deleted for good (officeRemoveHidden()).
 */

const LEFTOVER_GATHER  = '.uso-gather-copy';
const LEFTOVER_JACK_COPY = '/^\.?\.uso-jack-copy-([0-9a-f]{12})(?:\.[A-Za-z0-9]{6})?$/D';   // Jack Streamer's fill copy (jackRunCopyTmp()), rsync's of one
const LEFTOVER_QUIET   = 600;
const LEFTOVER_BUDGET  = 120;
const LEFTOVER_NAMED   = 20;       // unclear ones named at most (the rest counted)
const LEFTOVER_WAIT    = 10800;    // a let-go's sweep waits at most this long for a move going on (s) — the remove looks again
const LEFTOVER_SKIP_TOP = ['user', 'user0', 'addons', 'disks', 'remotes', 'rootshare'];   // under /mnt: no disk or pool of its own
const LEFTOVER_SKIP_DIR = '/^(?:\.zfs|[._]UnraidSecretaryOffice-(?:trash|restore).*)$/D';
const LEFTOVER_CHUNK   = 1 << 20;  // the comparison reads this much of each side at a time

/**
 * Unraid's own disks and pools by name — the only places the remove and a mover's let-go touch (1.99.7, the review: an
 * Unassigned Devices ZFS pool, a replica of the user's, is none of the office's): the data disks of disks.ini (`type`
 * Data, or named disk<N>) and the pools Unraid keeps a config of on the flash (/boot/config/pools/<name>.cfg). Read from
 * Unraid's bookkeeping only, never from a disk. $o: disks_ini, pools_dir (the tests').
 *
 * @return list<string>
 */
function officeUnraidBases(array $o = []): array
{
    $out = [];
    foreach (readCfg((string) ($o['disks_ini'] ?? disksIniFile()), true) as $section => $d) {
        $name = (string) ($d['name'] ?? $section);
        if ((trim((string) ($d['type'] ?? ''), '"') === 'Data' || preg_match('/^disk\d+$/D', $name)) && preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,63}$/D', $name)) {
            $out[] = $name;
        }
    }
    foreach (glob(rtrim((string) ($o['pools_dir'] ?? '/boot/config/pools'), '/') . '/*.cfg') ?: [] as $file) {
        $name = basename($file, '.cfg');
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,63}$/D', $name) && !preg_match('/^disk\d+$/D', $name)) {
            $out[] = $name;
        }
    }
    return array_values(array_unique($out));
}

/**
 * Is file $a, all of it, the start of file $b — byte for byte, read side by side ($b at least as long; equal sizes: the
 * same file)? Null: can't be told — unreadable, or past $until (hrtime) — then the file stays.
 */
function officeLeftoverSame(string $a, string $b, int $until): ?bool
{
    $fa = @fopen($a, 'rb');
    $fb = $fa ? @fopen($b, 'rb') : false;
    try {
        if (!$fa || !$fb) {
            return null;
        }
        while (true) {
            if (hrtime(true) > $until) {
                return null;
            }
            $x = fread($fa, LEFTOVER_CHUNK);
            if ($x === false) {
                return null;
            }
            if ($x === '') {
                return feof($fa) ? true : null;
            }
            $y = '';
            while (strlen($y) < strlen($x) && !feof($fb)) {
                $more = fread($fb, strlen($x) - strlen($y));
                if ($more === false) {
                    return null;
                }
                $y .= $more;
            }
            if ($x !== $y) {
                return false;
            }
        }
    } finally {
        $fa && fclose($fa);
        $fb && fclose($fb);
    }
}

/**
 * A share's places on the disks and pools: base => path — only Unraid's own ($bases: officeUnraidBases()), a sleeping
 * one too (it wakes)
 *
 * @param list<string>|null $bases
 * @return array<string, string>
 */
function officeLeftoverRoots(string $mnt, string $share, ?array $bases = null): array
{
    $bases ??= officeUnraidBases();
    $out = [];
    foreach (glob(rtrim($mnt, '/') . '/*', GLOB_ONLYDIR) ?: [] as $base) {
        $name = basename($base);
        $path = "$base/$share";
        if (in_array($name, LEFTOVER_SKIP_TOP, true) || is_link($base) || !in_array($name, $bases, true)) {
            continue;
        }
        if (is_dir($path) && !is_link($path)) {
            $out[$name] = $path;
        }
    }
    return $out;
}

/**
 * The sweep. $shares: share => Jack Streamer's pool for it ('' when not his: only `gather` and `partial` there). $o: mnt,
 * bases, now, budget (the tests'). {removed: [{path, why}], unsure: n, unclear: [path], cut: bool}
 *
 * @param array<string, string> $shares
 */
function officeRemoveLeftovers(array $shares, array $o = []): array
{
    $mnt = rtrim((string) ($o['mnt'] ?? '/mnt'), '/');
    $bases = $o['bases'] ?? officeUnraidBases();
    $now = (int) ($o['now'] ?? time());
    $until = hrtime(true) + (int) ($o['budget'] ?? LEFTOVER_BUDGET) * 1_000_000_000;
    $out = ['removed' => [], 'unsure' => 0, 'unclear' => [], 'cut' => false];
    $unclear = function (string $p) use (&$out): void {
        $out['unsure']++;
        if (count($out['unclear']) < LEFTOVER_NAMED) {
            $out['unclear'][] = $p;
        }
    };
    $plain = function (string $p): ?array {
        clearstatcache(true, $p);
        $st = @lstat($p);
        return $st !== false && ($st['mode'] & 0170000) === 0100000 ? $st : null;
    };
    foreach ($shares as $share => $jackPool) {
        $share = (string) $share;
        if (!preg_match('/^[^\/\x00]{1,64}$/D', $share) || $share === '.' || $share === '..') {
            continue;
        }
        $roots = officeLeftoverRoots($mnt, $share, $bases);
        $arrays = array_filter($roots, fn ($b) => (bool) preg_match('/^disk\d+$/D', (string) $b), ARRAY_FILTER_USE_KEY);
        foreach ($roots as $base => $root) {
            $mine = $jackPool !== '' && $base === $jackPool;
            $dirs = new RecursiveCallbackFilterIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
                fn (SplFileInfo $f) => !($f->isDir() && !$f->isLink() && preg_match(LEFTOVER_SKIP_DIR, $f->getFilename())));
            $dev = @stat($root)['dev'] ?? null;
            // the same path as a plain file on another disk or pool of the share: [path, stat]
            $elsewhere = function (string $rel, array $in) use ($plain, $base): ?array {
                foreach ($in as $b => $r) {
                    if ($b !== $base && ($s = $plain("$r/$rel")) !== null) {
                        return ["$r/$rel", $s];
                    }
                }
                return null;
            };
            // $p holds nothing its original $orig doesn't (the start of it; $equal: all of it)? null: out of time or unreadable
            $proven = function (string $p, array $st, array $orig, bool $equal) use ($until): ?bool {
                if ($equal ? $orig[1]['size'] !== $st['size'] || $orig[1]['mtime'] !== $st['mtime'] : $st['size'] > $orig[1]['size']) {
                    return false;
                }
                return officeLeftoverSame($p, $orig[0], $until);
            };
            try {
                foreach (new RecursiveIteratorIterator($dirs, RecursiveIteratorIterator::LEAVES_ONLY, RecursiveIteratorIterator::CATCH_GET_CHILD) as $f) {
                    if (hrtime(true) > $until) {
                        $out['cut'] = true;
                        return $out;
                    }
                    $p = $f->getPathname();
                    $st = $plain($p);
                    if ($st === null || $st['dev'] !== $dev || $st['mtime'] > $now - LEFTOVER_QUIET) {
                        continue;
                    }
                    $rel = substr($p, strlen($root) + 1);
                    $name = $f->getFilename();
                    $why = null;
                    $orig = null;
                    $kind = null;
                    if ($name === LEFTOVER_GATHER) {
                        $why = 'gather';
                    } elseif (preg_match(LEFTOVER_JACK_COPY, $name, $m)) {
                        // its real name: the name in the same folder whose hash it carries — never another copy of that kind
                        $kind = 'jack-copy';
                        foreach (@scandir(dirname($p), SCANDIR_SORT_NONE) ?: [] as $n) {
                            if (!preg_match(LEFTOVER_JACK_COPY, (string) $n) && substr(sha1((string) $n), 0, 12) === $m[1]
                                && ($sn = $plain(dirname($p) . "/$n")) !== null) {
                                $orig = [dirname($p) . "/$n", $sn];
                                break;
                            }
                        }
                        if ($orig === null) {
                            $unclear($p);       // not proven: its real name not beside it (maybe the only copy)
                            continue;
                        }
                    } elseif (str_ends_with($name, '.partial') && strlen($name) > 8) {
                        [$kind, $orig] = ['partial', $elsewhere(substr($rel, 0, -8), $roots)];
                        if ($orig === null) {
                            $unclear($p);       // not proven: its original nowhere (another tool's)
                            continue;
                        }
                    } elseif ($mine && preg_match('/^\.(.+)\.[A-Za-z0-9]{6}$/sD', $name, $m)) {
                        [$kind, $orig] = ['rsync', $elsewhere((dirname($rel) === '.' ? '' : dirname($rel) . '/') . $m[1], $arrays)];
                        if ($orig === null) {
                            continue;           // no source on an array disk: not rsync's (a dotfile)
                        }
                    } elseif ($mine && $st['nlink'] === 1) {
                        [$kind, $orig] = ['duplicate', $elsewhere($rel, $arrays)];
                        if ($orig === null) {
                            continue;           // only on the pool: what he laid out
                        }
                    }
                    if ($kind !== null && $orig !== null) {
                        $same = $proven($p, $st, $orig, $kind === 'duplicate');
                        if ($same === null && hrtime(true) > $until) {
                            $out['cut'] = true;
                            return $out;
                        }
                        if ($same !== true) {
                            $unclear($p);       // both there, but not proven the same: neither is sure
                            continue;
                        }
                        $why = $kind;
                    }
                    if ($why !== null && @unlink($p)) {
                        $out['removed'][] = ['path' => $p, 'why' => $why];
                    }
                }
            } catch (UnexpectedValueException) {
                // a folder that went away or can't be read: what was found so far stands
            }
        }
    }
    return $out;
}

/**
 * The shares whose leftovers are looked for: share => Jack Streamer's pool for it ('' when only Ms. Moverelli moves it) —
 * from their settings as they are now (read before a let-go clears them). $desks: whose (jack, moverelli).
 *
 * @param list<string> $desks
 * @return array<string, string>
 */
function officeLeftoverShares(array $desks = ['jack', 'moverelli']): array
{
    $shares = [];
    try {
        if (in_array('jack', $desks, true) && function_exists('jackReadSettings') && ($s = jackReadSettings()) !== null) {
            $pool = basename(rtrim((string) ($s['cache_path'] ?? ''), '/'));
            foreach (jackMappedShares($s) as $share) {
                $shares[$share] = $pool;
            }
        }
    } catch (Throwable $e) {
        fwrite(STDERR, 'Jack Streamer\'s settings: ' . $e->getMessage() . "\n");
    }
    try {
        if (in_array('moverelli', $desks, true) && defined('MOVERELLI_DATA') && ($set = moverelliSettings(MOVERELLI_DATA)) !== null) {
            foreach (moverelliShares($set, moverelliHost()['shares_dir']) as $row) {
                if ($row['mode'] !== 'none') {
                    $shares[$row['share']] ??= '';
                }
            }
        }
    } catch (Throwable $e) {
        fwrite(STDERR, 'Ms. Moverelli\'s settings: ' . $e->getMessage() . "\n");
    }
    return $shares;
}

/**
 * Jack Streamer's or Ms. Moverelli's let-go (their part 'letgo' → 'clear', agent/lib/letgo.php — before their settings go):
 * the sweep of their shares started in the background (atd: it walks shares, never in the agent's tick). What it says
 * for the clearing's log line; nothing set up: nothing. Can't be started (atd off): said in the log, the clearing goes
 * on (the plugin's remove looks again). $launch, $shares: the tests' (the launch given the job's arguments).
 *
 * @param array<string, string>|null $shares
 * @return list<string>
 */
function officeLeftoversLetGo(string $desk, ?callable $launch = null, ?array $shares = null): array
{
    $shares ??= officeLeftoverShares([$desk]);
    if (!$shares) {
        return [];
    }
    $args = [PHP_BINARY, OFFICE_DIR . '/agent/agent.php', 'job', 'letgo-leftovers', $desk, jsonEncode($shares)];
    try {
        ($launch ?? $GLOBALS['leftoverLaunch'] ?? fn (array $a) => hostLaunch('letgo-leftovers', $a))($args);
    } catch (Throwable $e) {
        logLine("Let go: $desk — leftovers of interrupted moves not looked for: " . $e->getMessage());
        return [];
    }
    return ['leftovers of interrupted moves looked for in the background (' . implode(', ', array_keys($shares)) . ')'];
}

/**
 * Is a move going right now — Unraid's own mover, a run of Ms. Moverelli's or the joint run? Then a file can lie on both
 * sides for a moment (copied, its source not deleted yet): no sweep meanwhile.
 */
function officeLeftoversMoving(): bool
{
    return (function_exists('jackMoverRunning') && jackMoverRunning()) || (function_exists('moverelliBusy') && is_dir(MOVERELLI_DATA) && moverelliBusy());
}

/**
 * `php agent.php job letgo-leftovers <desk> <shares as JSON>` (officeLeftoversLetGo()): the sweep — once no move goes (at
 * most LEFTOVER_WAIT s, looked at every minute) — and one line in the office's log when there is something to say: what
 * went, what stays unclear (named). Every minute of the wait and right before the sweep
 * (1.99.7, the review): the desk still let go (hired again: its shares are its own again — nothing done; the staff list
 * not read cleanly: nothing done either) and the plugin still the one that started it (agent.php the same file: removed
 * or updated — nothing done, the new code or the remove looks itself; the remove also ends this job). $o: the sweep's
 * (the tests'), log, moving, sleep, hired (still hired? — a callable), installed (still there? — a callable).
 */
function officeLetGoLeftoversJob(string $desk, string $json, array $o = []): int
{
    $log = $o['log'] ?? 'logLine';
    $shares = json_decode($json, true);
    if (!preg_match('/^[a-z]{1,32}$/D', $desk) || !is_array($shares) || array_filter($shares, fn ($p) => !is_string($p))) {
        $log("Let go: leftovers of interrupted moves — a request not in the office's shape ($desk), nothing done");
        return 2;
    }
    $agent = OFFICE_DIR . '/agent/agent.php';
    $ino = @fileinode($agent);
    $hired = $o['hired'] ?? fn (): bool => ($h = letGoStaffHired()) === null || in_array($desk, $h, true);
    $installed = $o['installed'] ?? function () use ($agent, $ino): bool {
        clearstatcache(true, $agent);
        return $ino !== false && @fileinode($agent) === $ino;
    };
    $gone = function () use ($hired, $installed, $log, $desk): bool {
        $why = $hired() ? 'hired again (or the staff list can\'t be read cleanly)' : (!$installed() ? 'the plugin was removed or updated meanwhile' : null);
        $why !== null && $log("Let go: $desk — leftovers of interrupted moves not looked for: $why");
        return $why !== null;
    };
    $moving = $o['moving'] ?? 'officeLeftoversMoving';
    for ($waited = 0; $moving(); $waited += 60) {
        if ($waited >= LEFTOVER_WAIT) {
            $log("Let go: $desk — leftovers of interrupted moves not looked for: a move kept going (the plugin's remove looks again)");
            return 0;
        }
        ($o['sleep'] ?? 'sleep')(60);
        if ($gone()) {
            return 0;
        }
    }
    if ($gone()) {
        return 0;
    }
    $r = officeRemoveLeftovers($shares, $o);
    $said = [];
    if ($r['removed']) {
        $said[] = 'removed ' . count($r['removed']) . ': ' . implode(', ', array_map(fn ($x) => "{$x['path']} ({$x['why']})", $r['removed']));
    }
    if ($r['unsure']) {
        $said[] = "left, unclear ({$r['unsure']}): " . implode(', ', $r['unclear']) . ($r['unsure'] > count($r['unclear']) ? ' …' : '');
    }
    if ($r['cut']) {
        $said[] = 'stopped after ' . LEFTOVER_BUDGET . ' s (the plugin\'s remove looks again)';
    }
    if ($said) {
        $log("Let go: $desk — leftovers of interrupted moves: " . implode('; ', $said));
    }
    return 0;
}

/**
 * The office's holds on snapshots released (the plugin's remove — coordinator's decision 2026-12-10): Ms. Snapshotini's
 * tags (SNAPSHOT_HOLD_TAGS, the old name too) on every snapshot of a pool of Unraid's own (officeUnraidBases(): an
 * Unassigned Devices pool is never asked), a sleeping one too (1.99.7, the owner: the remove may wake it); the snapshots
 * stay, deletable now. $o: zfs (a callable like run(), given zfs's arguments), zpool (the pools' names), bases (the
 * tests'). {released: n, failed: [snap]}
 */
function officeReleaseHolds(array $o = []): array
{
    $zfs = $o['zfs'] ?? function (array $args): array {
        $bin = bin('zfs');
        return $bin === null ? [127, '', 'no zfs'] : run(array_merge([$bin], $args), 120);
    };
    $out = ['released' => 0, 'failed' => []];
    $pools = array_values(array_intersect($o['zpool'] ?? officeZpools(), $o['bases'] ?? officeUnraidBases()));
    $tags = defined('SNAPSHOT_HOLD_TAGS') ? SNAPSHOT_HOLD_TAGS : ['unraid-secretary-office', 'snapshots-webseite'];
    foreach ($pools as $pool) {
        [$exit, $list] = $zfs(['get', '-H', '-p', '-r', '-t', 'snapshot', '-o', 'name,value', 'userrefs', $pool]);
        $held = [];
        foreach ($exit === 0 ? explode("\n", $list) : [] as $line) {
            $f = explode("\t", $line);
            if (count($f) === 2 && (int) $f[1] > 0) {
                $held[] = $f[0];
            }
        }
        foreach (array_chunk($held, 200) as $batch) {
            [, $holds] = $zfs(array_merge(['holds', '-H'], $batch));
            foreach (explode("\n", $holds) as $line) {
                $f = array_map('trim', explode("\t", $line));
                if (count($f) >= 2 && in_array($f[1], $tags, true)) {
                    [$e] = $zfs(['release', $f[1], $f[0]]);
                    $e === 0 ? $out['released']++ : $out['failed'][] = $f[0];
                }
            }
        }
    }
    return $out;
}

/** The ZFS pools `zpool list` names (none without zfs) */
function officeZpools(): array
{
    $bin = bin('zpool');
    [$exit, $list] = $bin === null ? [127, ''] : run([$bin, 'list', '-H', '-o', 'name'], 30);
    return $exit === 0 ? array_values(array_filter(explode("\n", trim($list)), fn ($l) => $l !== '')) : [];
}

// a dataset Ms. Dustdevil put away (<storeroom>-<run>-<name>, a partner's unit too) or Mr. Restori's pull put aside
// (<set-aside>-<stamp>-<share>) — exactly the names they give, either spelling
const LEFTOVER_HIDDEN_DS = '/^[._]UnraidSecretaryOffice-(?:trash|restore)-\d{8}-\d{6}(?:-\d+)?-.+$/sD';
// a run in a storeroom or set-aside folder (clRunCreate(): <stamp>, <stamp>-<n>, being emptied: .purging)
const LEFTOVER_RUN = '/^\d{8}-\d{6}(?:-\d+)?(?:\.purging)?$/D';

/**
 * Did `zfs receive` make $ds, one above it or one of $inside (a replica, a copy sent from elsewhere — 1.99.7, the
 * review: a replica of the user's may hold a storeroom's dataset by the same name)? ZFS's signs: a property whose source
 * is `received`, a `receive_resume_token`. Null: zfs couldn't say — then it isn't touched either.
 *
 * @param list<string> $inside
 */
function officeZfsReceived(string $ds, array $inside, callable $zfs): ?bool
{
    $names = [];
    for ($n = $ds; str_contains($n, '/'); $n = dirname($n)) {
        $names[] = $n;
    }
    $names = array_values(array_unique(array_merge($names, [$n], $inside)));
    [$e1, $received] = $zfs(array_merge(['get', '-H', '-o', 'name', '-s', 'received', 'all'], $names));
    [$e2, $tokens] = $zfs(array_merge(['get', '-H', '-o', 'name,value', 'receive_resume_token'], $names));
    if ($e1 !== 0 || $e2 !== 0) {
        return null;
    }
    if (trim((string) $received) !== '') {
        return true;
    }
    foreach (explode("\n", trim((string) $tokens)) as $line) {
        $f = explode("\t", $line);
        if (count($f) === 2 && !in_array(trim($f[1]), ['', '-'], true)) {
            return true;
        }
    }
    return false;
}

/**
 * A storeroom or set-aside folder in a share's top on $base (or beside Compose Manager's projects there): is it the
 * office's own, here — not a copy of one (1.99.7, the review: a replica of `cache` on another pool, an rsync of a share
 * into another holds the same names)? Yes only when nothing says otherwise:
 *   - the filesystem it lies on (a ZFS dataset) and those above it carry no sign of `zfs receive` (officeZfsReceived());
 *   - Ms. Dustdevil's own records (each run's manifest.json): every entry is a run of hers (LEFTOVER_RUN), every manifest
 *     there is hers, and none names another place: an item's `from` under /mnt lies in this share (on this disk or pool,
 *     or through /mnt/user), a dataset it put away (`as` «@…») on this pool. A run without a manifest says nothing
 *     against it (being written or emptied).
 * Anything unreadable or of another shape: not the office's (it stays, named). $mounts: mountTable()'s entries.
 */
function officeHiddenOurs(string $p, string $mnt, string $base, string $share, array $mounts, callable $zfs): bool
{
    $best = null;
    foreach ($mounts as $m) {
        $at = rtrim((string) ($m['mount'] ?? ''), '/');
        if ($at !== '' && under($p, $at) && ($best === null || strlen($at) > strlen((string) $best['mount']))) {
            $best = $m + ['mount' => $at];
        }
    }
    if ($best !== null && ($best['fs'] ?? '') === 'zfs' && officeZfsReceived((string) ($best['source'] ?? ''), [], $zfs) !== false) {
        return false;
    }
    $here = '#^' . preg_quote($mnt, '#') . '/(?:user0?|' . preg_quote($base, '#') . ')/' . preg_quote($share, '#') . '(?:/|$)#';
    foreach (@scandir($p) ?: [] as $run) {
        if ($run === '.' || $run === '..') {
            continue;
        }
        clearstatcache(true, "$p/$run");
        $st = @lstat("$p/$run");
        if (!preg_match(LEFTOVER_RUN, $run) || $st === false || ($st['mode'] & 0170000) !== 0040000) {
            return false;
        }
        $file = "$p/$run/manifest.json";
        $mf = @lstat($file);
        if ($mf === false) {
            continue;
        }
        $j = ($mf['mode'] & 0170000) === 0100000 && $mf['size'] <= (4 << 20) ? json_decode((string) @file_get_contents($file), true) : null;
        if (!is_array($j) || !str_starts_with((string) ($j['written_by'] ?? ''), 'Unraid Secretary Office') || !is_array($j['items'] ?? null)) {
            return false;
        }
        foreach ($j['items'] as $it) {
            $from = is_array($it) ? ($it['from'] ?? null) : null;
            $as = is_array($it) ? ($it['as'] ?? null) : null;
            if (!is_array($it) || (is_string($from) && under($from, $mnt) && !preg_match($here, $from))
                || (is_string($as) && str_starts_with($as, '@') && explode('/', substr($as, 1))[0] !== $base)) {
                return false;
            }
        }
    }
    return true;
}

/**
 * The datasets the office's own records name as put away or set aside — dataset => true: the `as` «@<dataset>» of every
 * item in Ms. Dustdevil's manifests (each run's manifest.json in a storeroom or set-aside folder of $places: the flash
 * for a partner's unit, a share's top, beside the projects) and the `to_dataset` of every set-aside in Mr. Restori's
 * journals ($restore/<id>/journal.json: a share his pull put aside). Only plain files, no links, in the office's shape.
 *
 * @param list<string> $places
 * @param list<string> $names
 * @return array<string, true>
 */
function officeHiddenRecorded(array $places, array $names, string $restore): array
{
    $out = [];
    $read = function (string $file): ?array {
        clearstatcache(true, $file);
        $st = @lstat($file);
        $j = $st !== false && ($st['mode'] & 0170000) === 0100000 && $st['size'] <= (4 << 20) ? json_decode((string) @file_get_contents($file), true) : null;
        return is_array($j) ? $j : null;
    };
    foreach ($places as $place) {
        foreach ($names as $n) {
            $dir = "$place/$n";
            if (is_link($dir) || !is_dir($dir)) {
                continue;
            }
            foreach (@scandir($dir) ?: [] as $run) {
                if (!preg_match(LEFTOVER_RUN, $run) || is_link("$dir/$run") || ($j = $read("$dir/$run/manifest.json")) === null
                    || !str_starts_with((string) ($j['written_by'] ?? ''), 'Unraid Secretary Office') || !is_array($j['items'] ?? null)) {
                    continue;
                }
                foreach ($j['items'] as $it) {
                    $as = is_array($it) ? ($it['as'] ?? null) : null;
                    if (is_string($as) && str_starts_with($as, '@') && str_contains($as, '/') && preg_match(LEFTOVER_HIDDEN_DS, basename($as))) {
                        $out[substr($as, 1)] = true;
                    }
                }
            }
        }
    }
    foreach (@scandir($restore) ?: [] as $id) {
        if (!preg_match('/^\d{8}-\d{6}-[0-9a-f]{4}$/D', $id) || is_link("$restore/$id") || ($j = $read("$restore/$id/journal.json")) === null) {
            continue;
        }
        foreach ((array) ($j['aside'] ?? []) as $a) {
            $to = is_array($a) ? ($a['to_dataset'] ?? null) : null;
            if (is_string($to) && str_contains($to, '/') && preg_match(LEFTOVER_HIDDEN_DS, basename($to))) {
                $out[$to] = true;
            }
        }
    }
    return $out;
}

/**
 * Ms. Dustdevil's storerooms and Mr. Restori's set-aside folders deleted for good (the plugin's remove — the owner,
 * 2026-12-10: permanent; 1.99.7: «Alles löschen, auch Snapshots»), under either name (OFFICE_STOREROOM*, OFFICE_ASIDE*)
 * — only on Unraid's own disks and pools (officeUnraidBases(): never an Unassigned Devices pool), a sleeping one too
 * (it wakes: the remove is one click of the owner's), only what is the office's own (1.99.7, the review):
 *   datasets   named exactly as they name them (LEFTOVER_HIDDEN_DS: put away next to a storeroom, a partner's unit put
 *              away, a share Mr. Restori's pull put aside) and named so by the office's own records here
 *              (officeHiddenRecorded(): a replica of the user's carries the same last name, but under another path —
 *              and `zfs send -R` of a dataset without properties of its own leaves no sign of `zfs receive`, Tower
 *              2026-12-10): destroyed with its snapshots and what is inside it (`zfs destroy -r` on exactly that
 *              dataset — never one above it, never -R: a clone elsewhere makes zfs refuse); one without a record, or
 *              one that `zfs receive` made, that lies in such a tree or holds one, stays, named (`unclear`); one zfs
 *              refuses stays (`left`)
 *   folders    in a share's top folder on every disk and pool (shares, Docker's volumes beside its data), beside
 *              Compose Manager's projects — only when it is the office's own here (officeHiddenOurs(), else `unclear`) —
 *              on the flash, in libvirt.img while it is mounted: removed with all in it, never through a link, never
 *              across a mount (letGoRemove()); a snapshot of the share above may keep its old state — that is the share's
 * $o: names (whose places: default all four; Ms. Dustdevil's let-go only her storerooms' — officeLetGoStoreroomsJob()),
 * tops (false: not the shares' tops nor beside the projects — Mr. Restori's let-go: he never makes his places there),
 * mnt, flash, libvirt, compose (the projects' folder), zfs, zpool, bases, mounts, restore (Mr. Restori's journals'
 * folder), recorded (the tests'). {gone: [path], left: [path], unclear: [path], unknown: [pool or dataset zfs couldn't
 * answer for — among `unclear` too, or not looked at]}
 */
function officeRemoveHidden(array $o = []): array
{
    $mnt = rtrim((string) ($o['mnt'] ?? '/mnt'), '/');
    $bases = $o['bases'] ?? officeUnraidBases();
    $zfs = $o['zfs'] ?? function (array $args): array {
        $bin = bin('zfs');
        return $bin === null ? [127, '', 'no zfs'] : run(array_merge([$bin], $args), 300);
    };
    $names = $o['names'] ?? [OFFICE_STOREROOM, OFFICE_STOREROOM_OLD, OFFICE_ASIDE, OFFICE_ASIDE_OLD];
    $out = ['gone' => [], 'left' => [], 'unclear' => [], 'unknown' => []];
    // the folders: where Ms. Dustdevil and Mr. Restori make them — the flash and libvirt.img are this server's own; a
    // share's top (and beside the projects) only when its records say it is the office's here: place => [base, share]
    $places = [rtrim((string) ($o['flash'] ?? '/boot/config'), '/') => null];
    $libvirt = rtrim((string) ($o['libvirt'] ?? '/etc/libvirt'), '/');
    if (is_dir("$libvirt/qemu") || isset($o['libvirt'])) {
        $places[$libvirt] = null;              // libvirt.img mounted (the VM service runs): else nothing of it to reach
    }
    $tops = [];
    foreach (($o['tops'] ?? true) ? glob("$mnt/*", GLOB_ONLYDIR) ?: [] : [] as $base) {
        $name = basename($base);
        if (in_array($name, LEFTOVER_SKIP_TOP, true) || is_link($base) || !in_array($name, $bases, true)) {
            continue;
        }
        $tops[$name] = $base;
        foreach (glob("$base/*", GLOB_ONLYDIR) ?: [] as $share) {
            if (!is_link($share)) {
                $places[$share] = [$name, basename($share)];
            }
        }
    }
    // beside Compose Manager's projects (clComposeRoot(): its trash is next to that folder) — through a share: on its disks
    $compose = rtrim((string) ($o['compose'] ?? trim((string) (readCfg('/boot/config/plugins/compose.manager/compose.manager.cfg')['PROJECTS_FOLDER'] ?? ''))), '/');
    if ($compose !== '' && ($o['tops'] ?? true) && preg_match('#^' . preg_quote($mnt, '#') . '/(user0?|[^/]+)/(([^/]+).*)$#D', dirname($compose), $m) && !str_contains($m[2], '..')) {
        foreach (in_array($m[1], ['user', 'user0'], true) ? $tops : array_intersect_key($tops, [$m[1] => 1]) as $name => $base) {
            $places["$base/$m[2]"] ??= [$name, $m[3]];
        }
    }
    // the datasets the office's own records name (read before any folder goes): Ms. Dustdevil's manifests, Mr. Restori's journals
    $recorded = $o['recorded'] ?? officeHiddenRecorded(array_keys($places), $names, (string) ($o['restore'] ?? DATA_DIR . '/restore'));
    foreach (array_intersect($o['zpool'] ?? officeZpools(), $bases) as $pool) {
        [$exit, $list] = $zfs(['list', '-H', '-o', 'name', '-r', '-t', 'filesystem,volume', $pool]);
        $exit === 0 || $out['unknown'][] = $pool;
        $all = $exit === 0 ? array_values(array_filter(explode("\n", trim((string) $list)), fn ($l) => $l !== '')) : [];
        $done = [];
        foreach ($all as $ds) {
            if (!str_contains($ds, '/') || !preg_match(LEFTOVER_HIDDEN_DS, basename($ds)) || !array_filter($names, fn ($n) => str_starts_with(basename($ds), "$n-"))
                || array_filter($done, fn ($d) => str_starts_with($ds, "$d/"))) {
                continue;          // a pool itself never; one inside another goes (or stays) with it
            }
            $done[] = $ds;
            $inside = array_values(array_filter($all, fn ($d) => str_starts_with($d, "$ds/")));
            $received = isset($recorded[$ds]) ? officeZfsReceived($ds, $inside, $zfs) : true;
            if ($received !== false) {
                $out['unclear'][] = $ds;        // no record of the office's names it here (a copy, a replica: its records name the source), or received
                $received === null && $out['unknown'][] = $ds;      // zfs couldn't say
                continue;
            }
            [$e] = $zfs(['destroy', '-r', $ds]);                  // with its snapshots and what is inside it
            $out[$e === 0 ? 'gone' : 'left'][] = $ds;
        }
    }
    $mounts = null;
    foreach ($places as $place => $where) {
        $place = (string) $place;
        foreach ($names as $n) {
            $p = "$place/$n";
            clearstatcache(true, $p);
            $st = @lstat($p);
            if ($st === false || ($st['mode'] & 0170000) !== 0040000) {
                continue;
            }
            $parent = @stat($place);
            if ($parent === false || $parent['dev'] !== $st['dev']) {
                $out['left'][] = $p;           // a mount of its own (a dataset left above, something mounted): never crossed
                continue;
            }
            $mounts ??= $o['mounts'] ?? mountTable();
            if ($where !== null && !officeHiddenOurs($p, $mnt, $where[0], $where[1], $mounts, $zfs)) {
                $out['unclear'][] = $p;
                continue;
            }
            letGoRemove($p, [$place]);
            clearstatcache(true, $p);
            $out[file_exists($p) ? 'left' : 'gone'][] = $p;
        }
    }
    return $out;
}

/**
 * Ms. Dustdevil's let-go (1.99.7, the owner's rule 7): her storerooms deleted for good, with everything in them, by the
 * remove's own code (officeRemoveHidden() with only the storerooms' names: Mr. Restori's set-aside places are his). Her
 * clearing starts it in the background (atd: it walks the shares and may wake a sleeping disk — her let-go is one click
 * of the owner's), once: while her own files are still there (a let-go not cleared yet). What it says for the clearing's
 * log line; atd off: said in the log, nothing started (the remove deletes them all the same). $launch: the tests'.
 *
 * @return list<string>
 */
function officeStoreroomsLetGo(?callable $launch = null): array
{
    $args = [PHP_BINARY, OFFICE_DIR . '/agent/agent.php', 'job', 'letgo-storerooms'];
    try {
        ($launch ?? $GLOBALS['storeroomLaunch'] ?? fn (array $a) => hostLaunch('letgo-storerooms', $a))($args);
    } catch (Throwable $e) {
        logLine('Let go: cleanup — her storerooms not deleted: ' . $e->getMessage());
        return [];
    }
    return ['her storerooms deleted in the background'];
}

/**
 * `php agent.php job letgo-storerooms` (officeStoreroomsLetGo()): Ms. Dustdevil still let go (hired again, or the staff
 * list unreadable: nothing), her storerooms deleted; one line in the office's log: how many went, what stays (maybe not
 * the office's, couldn't go). $o: officeRemoveHidden()'s (the tests'), log, hired.
 */
function officeLetGoStoreroomsJob(array $o = []): int
{
    $log = $o['log'] ?? 'logLine';
    if (($o['hired'] ?? fn (): bool => ($h = letGoStaffHired()) === null || in_array('cleanup', $h, true))()) {
        $log('Let go: cleanup — her storerooms not deleted: hired again (or the staff list can\'t be read cleanly)');
        return 0;
    }
    $lock = officeLetGoLock('storerooms', $o['run_dir'] ?? null);
    if ($lock === null) {
        return 0;                       // another sweep's job at it
    }
    $r = officeRemoveHidden(['names' => [OFFICE_STOREROOM, OFFICE_STOREROOM_OLD]] + $o);
    $said = ['deleted for good: ' . count($r['gone']) . ($r['gone'] ? ' (' . implode(', ', $r['gone']) . ')' : '')];
    $r['unclear'] && $said[] = 'kept, maybe not the office\'s own (a copy, a replica): ' . implode(', ', $r['unclear']);
    $r['left'] && $said[] = 'could not be deleted: ' . implode(', ', $r['left']);
    $log('Let go: cleanup — her storerooms ' . implode('; ', $said));
    flock($lock, LOCK_UN);
    fclose($lock);
    return 0;
}

/**
 * Mr. Restori's let-go (1.99.7, the owner: everything of his goes, his set-aside places too, for good): his set-aside places
 * (`.UnraidSecretaryOffice-restore` on the flash, in libvirt.img, a share's dataset his pull put aside — with its
 * snapshots) deleted by the remove's own code (officeRemoveHidden() with only the set-aside names: Ms. Dustdevil's
 * storerooms are hers), then his journals and records in the data folder (LETGO_DATA: they name the datasets — read
 * first, deleted last). His clearing starts it in the background (atd: zfs looks at every pool of Unraid's and may wake a
 * sleeping one — his let-go is one click of the owner's) while his journals are still there — once per staff list as it
 * stands in this agent (a sweep again at the agent's next start or the list's next change: the Team Lead's minute retry
 * for another desk at work doesn't start it anew). What it says for the clearing's log line; atd off: said in the log,
 * nothing started (the remove deletes them all the same). $launch, $staff: the tests'.
 *
 * @return list<string>
 */
function officeAsidesLetGo(?callable $launch = null, ?string $staff = null): array
{
    $staff ??= $GLOBALS['agentStaffFile'] ?? DATA_DIR . '/office/staff.json';
    clearstatcache(true, $staff);
    $st = @stat($staff);
    $stamp = $st === false ? 'none' : "{$st['ino']}:{$st['mtime']}:{$st['size']}";
    if (($GLOBALS['officeAsidesStarted'] ?? null) === $stamp) {
        return [];
    }
    $args = [PHP_BINARY, OFFICE_DIR . '/agent/agent.php', 'job', 'letgo-asides'];
    try {
        ($launch ?? $GLOBALS['asideLaunch'] ?? fn (array $a) => hostLaunch('letgo-asides', $a))($args);
    } catch (Throwable $e) {
        logLine('Let go: restore — his set-aside places not deleted: ' . $e->getMessage());
        return [];
    }
    $GLOBALS['officeAsidesStarted'] = $stamp;
    return ['his set-aside places and journals deleted in the background'];
}

/**
 * A let-go's background job alone at a time (two sweeps may each start one): its lock in RAM (RUN_DIR/letgo-<name>.lock),
 * held until the job ends; null when another holds it. $runDir: the tests'.
 *
 * @return resource|null
 */
function officeLetGoLock(string $name, ?string $runDir = null)
{
    $runDir ??= RUN_DIR;
    @mkdir($runDir, 0700, true);
    $h = @fopen("$runDir/letgo-$name.lock", 'c');
    if ($h && flock($h, LOCK_EX | LOCK_NB)) {
        return $h;
    }
    $h && fclose($h);
    return null;
}

/** Mr. Restori hired again — or the staff list can't be read cleanly (then nothing of his is touched) */
function officeAsidesHired(): bool
{
    return ($h = letGoStaffHired()) === null || in_array('restore', $h, true);
}

/**
 * `php agent.php job letgo-asides` (officeAsidesLetGo()): Mr. Restori still let go (hired again, or the staff list
 * unreadable: nothing), his set-aside places deleted for good — read by his journals first (officeHiddenRecorded()) —,
 * then his journals and records (letGoDataPaths('restore')). His journals stay while anything they name might still be
 * there: a place that couldn't be deleted, a pool or dataset zfs couldn't answer for (they name it: the next sweep tries
 * again), or he was hired again meanwhile. One line in the office's log. $o: officeRemoveHidden()'s (the tests'), log,
 * hired, data (the data folder), run_dir.
 */
function officeLetGoAsidesJob(array $o = []): int
{
    $log = $o['log'] ?? 'logLine';
    $hired = $o['hired'] ?? 'officeAsidesHired';
    if ($hired()) {
        $log('Let go: restore — his set-aside places not deleted: hired again (or the staff list can\'t be read cleanly)');
        return 0;
    }
    $lock = officeLetGoLock('asides', $o['run_dir'] ?? null);
    if ($lock === null) {
        return 0;                       // another sweep's job at it
    }
    $data = rtrim((string) ($o['data'] ?? DATA_DIR), '/');
    // never the shares' tops: he puts nothing there (the flash, libvirt.img, a pool's dataset)
    $r = officeRemoveHidden(['names' => [OFFICE_ASIDE, OFFICE_ASIDE_OLD], 'restore' => "$data/restore", 'tops' => false] + $o);
    $said = ['deleted for good: ' . count($r['gone']) . ($r['gone'] ? ' (' . implode(', ', $r['gone']) . ')' : '')];
    $r['unclear'] && $said[] = 'kept, maybe not the office\'s own (a copy, a replica): ' . implode(', ', $r['unclear']);
    $r['left'] && $said[] = 'could not be deleted: ' . implode(', ', $r['left']);
    $r['unknown'] && $said[] = 'zfs could not say for: ' . implode(', ', $r['unknown']);
    if ($r['left'] || $r['unknown']) {
        $said[] = 'his journals kept (they name them), tried again at the next sweep';
    } elseif (($o['hired'] ?? 'officeAsidesHired')()) {      // asked again: he may be hired again while it ran
        $said[] = 'his journals kept: hired again meanwhile';
    } else {
        $gone = array_values(array_filter(letGoDataPaths('restore', $data), fn (string $p): bool => letGoRemove($p, [$data])));
        $said[] = 'his journals and records deleted (' . ($gone ? implode(', ', array_map('basename', $gone)) : 'none there') . ')';
    }
    $log('Let go: restore — his set-aside places ' . implode('; ', $said));
    flock($lock, LOCK_UN);
    fclose($lock);
    return 0;
}

/**
 * `php agent.php job remove-leftovers` (the .plg's remove, while the plugin's scripts and the data folder are still there):
 * the leftovers of Jack Streamer's and Ms. Moverelli's shares swept, the office's holds released, the storerooms and
 * set-aside folders deleted. Lines: «removed <why> <path>», «unclear <path>», «hidden <path>» (deleted), «hidden-left
 * <path>», «hidden-unclear <path>» (maybe not the office's: stays), «hold-left <snapshot>» (a hold that couldn't be
 * released), then «summary removed=<n> unsure=<n> cut=<0|1> moving=<0|1> released=<n> hidden=<n>». $o: each part's (the
 * tests': leftovers, holds, hidden — callables standing in for them).
 */
function officeRemoveLeftoversJob(array $o = []): int
{
    // a move going on (Unraid's own mover: the remove refuses only while one of the office's runs goes): no sweep, said
    $r = ($o['leftovers'] ?? fn () => officeLeftoversMoving() ? ['removed' => [], 'unsure' => 0, 'unclear' => [], 'cut' => false, 'moving' => true]
                                                               : officeRemoveLeftovers(officeLeftoverShares()))();
    $h = ($o['holds'] ?? fn () => officeReleaseHolds())();
    $x = ($o['hidden'] ?? fn () => officeRemoveHidden())();     // after the holds: a held snapshot keeps its dataset
    foreach ($r['removed'] as $y) {
        echo "removed {$y['why']} {$y['path']}\n";
    }
    foreach ($r['unclear'] ?? [] as $p) {
        echo "unclear $p\n";
    }
    foreach ($x['gone'] as $p) {
        echo "hidden $p\n";
    }
    foreach ($x['left'] as $p) {
        echo "hidden-left $p\n";
    }
    foreach ($x['unclear'] ?? [] as $p) {
        echo "hidden-unclear $p\n";
    }
    foreach ($h['failed'] as $p) {
        echo "hold-left $p\n";
    }
    echo 'summary removed=' . count($r['removed']) . " unsure={$r['unsure']} cut=" . (int) $r['cut'] . ' moving=' . (int) !empty($r['moving'])
        . " released={$h['released']} hidden=" . count($x['gone']) . "\n";
    return 0;
}

/**
 * The schedules an earlier remove put aside (2026-10-08 to 1.99.6: <file>.removed-<YYYYMMDD-HHMMSS> on the flash, put back
 * by the next install's agent). Since 2026-12-10 (the owner: a removed office leaves nothing behind, a new install never
 * brings old jobs back) the remove deletes the cron file, and an aside an older remove left is deleted here at the agent's
 * start (setUp(), after the migration steps) — never put back; one line in agent.log. Not a migration step (lib/migrate.php
 * never deletes): it runs at every start. Only plain files named exactly so (a link is none). $log for the tests.
 *
 * @return list<string>  the asides deleted
 */
function officeCronBack(string $file = OFFICE_CRON, ?callable $log = null): array
{
    $gone = [];
    foreach (glob($file . '.removed-*') ?: [] as $f) {
        clearstatcache(true, $f);
        if (preg_match('/\.removed-\d{8}-\d{6}\z/', $f) && is_file($f) && !is_link($f) && @unlink($f)) {
            $gone[] = basename($f);
        }
    }
    if ($gone) {
        ($log ?? 'logLine')('Schedules: what an earlier remove of the plugin put aside is deleted, never put back (' . implode(', ', $gone) . ')');
    }
    return $gone;
}
