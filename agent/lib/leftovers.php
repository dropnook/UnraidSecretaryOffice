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
 * Mr. Restori's let-go (officeLetGoAsidesJob(), 1.99.8 — never the only copy) adds: held (what his journals of a restore
 * that didn't finish name: such a dataset, a place holding such a path, stays — `held`), named (what his journals of a
 * finished restore name — given, his place on the flash and in libvirt.img goes per <stamp> folder, never whole: one a
 * finished journal names goes, one holding a `held` path stays (`held`), any other stays, named (`unnamed`: its journal
 * may be gone while it holds a kept copy — the second code review's N1), the place itself only once empty), live (a
 * dataset he put aside => the one it was: it goes only while that one is there, else `held`), snaps (true: a dataset with
 * the engine's backup snapshots stays — `backups` —, one with a held snapshot stays at once — `holds`), record (each
 * dataset written into the Night Watchman's record before it goes — not written: it stays, tried again), stop (asked
 * before each deletion: true — `stopped`, nothing more), only (keys: a dataset, a folder, a <stamp> folder, `pool:<name>`
 * — a retry of what couldn't go); `retry` names the keys of what couldn't go. A sleeping disk or pool may wake, on a
 * retry too (the owner: a let-go needs the disks).
 *
 * @return array{gone: list<string>, left: list<string>, unclear: list<string>, unknown: list<string>, held: list<string>, backups: list<string>,
 *               holds: list<string>, unnamed: list<string>, retry: list<string>, stopped: bool}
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
    $out = ['gone' => [], 'left' => [], 'unclear' => [], 'unknown' => [], 'held' => [], 'backups' => [], 'holds' => [], 'unnamed' => [], 'retry' => [],
            'stopped' => false];
    $held = (array) ($o['held'] ?? []);
    $live = (array) ($o['live'] ?? []);
    $only = isset($o['only']) && is_array($o['only']) ? $o['only'] : null;
    $stop = function () use (&$out, $o): bool {
        return $out['stopped'] = $out['stopped'] || (isset($o['stop']) && (bool) ($o['stop'])());
    };
    $prefixes = !empty($o['snaps']) ? ($o['prefixes'] ?? officeBackupPrefixes()) : [];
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
        $mine = $only === null ? null : array_values(array_filter(array_keys($only), fn ($k) => $k === "pool:$pool" || str_starts_with((string) $k, "$pool/")));
        if ($mine === [] || $out['stopped']) {
            continue;                   // a retry: only the pools where something stayed
        }
        [$exit, $list] = $zfs(['list', '-H', '-o', 'name', '-r', '-t', 'filesystem,volume', $pool]);
        if ($exit !== 0) {
            $out['unknown'][] = $pool;
            $out['retry'][] = "pool:$pool";
        }
        $all = $exit === 0 ? array_values(array_filter(explode("\n", trim((string) $list)), fn ($l) => $l !== '')) : [];
        $done = [];
        foreach ($all as $ds) {
            if (!str_contains($ds, '/') || !preg_match(LEFTOVER_HIDDEN_DS, basename($ds)) || !array_filter($names, fn ($n) => str_starts_with(basename($ds), "$n-"))
                || array_filter($done, fn ($d) => str_starts_with($ds, "$d/"))) {
                continue;          // a pool itself never; one inside another goes (or stays) with it
            }
            $done[] = $ds;
            if ($only !== null && !isset($only[$ds]) && !isset($only["pool:$pool"])) {
                continue;
            }
            if (isset($held[$ds])) {
                $out['held'][] = $ds;           // what a restore that didn't finish put aside: maybe the only copy
                continue;
            }
            $inside = array_values(array_filter($all, fn ($d) => str_starts_with($d, "$ds/")));
            $received = isset($recorded[$ds]) ? officeZfsReceived($ds, $inside, $zfs) : true;
            if ($received !== false) {
                $out['unclear'][] = $ds;        // no record of the office's names it here (a copy, a replica: its records name the source), or received
                if ($received === null) {
                    $out['unknown'][] = $ds;    // zfs couldn't say
                    $out['retry'][] = $ds;
                }
                continue;
            }
            if (isset($live[$ds]) && !in_array($live[$ds], $all, true)) {
                $out['held'][] = $ds;           // the share it was is gone: maybe the only copy
                continue;
            }
            $snaps = null;
            if (!empty($o['snaps'])) {
                $snaps = officeDatasetSnaps($ds, $zfs, $prefixes);
                if ($snaps === null) {
                    $out['unknown'][] = $ds;
                    $out['retry'][] = $ds;
                    continue;
                }
                if ($snaps['backup'] || $snaps['held']) {
                    $out[$snaps['backup'] ? 'backups' : 'holds'][] = $ds;
                    continue;
                }
            }
            if ($stop()) {
                break 2;
            }
            if (isset($o['record']) && !($o['record'])(['do' => 'destroyed', 'ds' => $ds, 'snaps' => $snaps['snaps'] ?? [], 'bytes' => $snaps['bytes'] ?? 0])) {
                $out['left'][] = "$ds (not noted for the Night Watchman)";      // never deleted unnoted (the reviews' N5): tried again
                $out['retry'][] = $ds;
                continue;
            }
            [$e] = $zfs(['destroy', '-r', $ds]);                  // with its snapshots and what is inside it
            $out[$e === 0 ? 'gone' : 'left'][] = $ds;
            $e === 0 || $out['retry'][] = $ds;
        }
    }
    $mounts = null;
    // his let-go's rule for a set-aside place on the flash or in libvirt.img ($o['named'] — see there): false when asked to stop
    $named = array_map('officeAsideNorm', array_keys((array) ($o['named'] ?? [])));
    $heldNorm = array_map(fn ($h): string => officeAsideNorm((string) $h), array_keys($held));
    $hiddenStamps = function (string $p, int $dev) use (&$out, $only, $named, $heldNorm, $stop): bool {
        $np = officeAsideNorm($p);
        foreach (@scandir($p) ?: [] as $e) {
            if ($e === '.' || $e === '..') {
                continue;
            }
            $sp = "$p/$e";
            if ($only !== null && !isset($only[$sp])) {
                continue;                       // a retry: only what couldn't go
            }
            clearstatcache(true, $sp);
            $sst = @lstat($sp);
            $in = fn (array $list): bool => (bool) array_filter($list, fn (string $x): bool => under($x, "$np/$e"));
            if ($sst === false || ($sst['mode'] & 0170000) !== 0040000 || !preg_match('/^\d{8}-\d{6}$/D', $e)) {
                $out['unnamed'][] = $sp;        // not a folder of his restore's time: stays
            } elseif ($in($heldNorm)) {
                $out['held'][] = $sp;           // a restore that didn't finish put (or was putting) something there
            } elseif (!$in($named)) {
                $out['unnamed'][] = $sp;        // no journal of a finished restore names it (maybe a kept copy's): stays
            } elseif ($sst['dev'] !== $dev) {
                $out['left'][] = $sp;           // a mount of its own: never crossed
            } else {
                if ($stop()) {
                    return false;
                }
                // no line in the Night Watchman's record: it covers only what he watches (shares, disks, pools) — never the
                // flash or libvirt.img (the third review's F7)
                letGoRemove($sp, [$p]);
                clearstatcache(true, $sp);
                $left = file_exists($sp) || is_link($sp);
                $out[$left ? 'left' : 'gone'][] = $sp;
                $left && $out['retry'][] = $sp;
            }
        }
        clearstatcache(true, $p);
        @rmdir($p);                             // the place itself once nothing is left in it
        return true;
    };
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
            if (isset($o['named']) && $where === null) {
                // his let-go (1.99.8, the second code review's N1/N2): his place on the flash or in libvirt.img per <stamp>
                // folder — only one a finished restore's journal names goes, never one an unfinished one names; any other
                // stays, named (a kept copy whose journal went, a folder of another shape)
                if (!$hiddenStamps($p, $st['dev'])) {
                    break 2;
                }
                continue;
            }
            if ($only !== null && !isset($only[$p])) {
                continue;
            }
            if (array_filter(array_keys($held), fn ($h) => under((string) $h, $p))) {
                $out['held'][] = $p;           // it holds what a restore that didn't finish put aside
                continue;
            }
            $mounts ??= $o['mounts'] ?? mountTable();
            if ($where !== null && !officeHiddenOurs($p, $mnt, $where[0], $where[1], $mounts, $zfs)) {
                $out['unclear'][] = $p;
                continue;
            }
            if ($stop()) {
                break 2;
            }
            letGoRemove($p, [$place]);
            clearstatcache(true, $p);
            $left = file_exists($p);
            $out[$left ? 'left' : 'gone'][] = $p;
            $left && $out['retry'][] = $p;
        }
    }
    $out['retry'] = array_values(array_unique($out['retry']));
    return $out;
}

/**
 * Ms. Dustdevil's let-go (1.99.7, the owner's rule 7): her storerooms deleted for good, with everything in them, by the
 * remove's own code (officeRemoveHidden() with only the storerooms' names: Mr. Restori's set-aside places are his). Her
 * clearing starts it in the background (atd: it walks the shares and may wake a sleeping disk — her let-go is one click
 * of the owner's), only by the note of her let-go here (letGoStoreroomsDue(): until 1.99.12 any file of hers was enough, and
 * the agent writes those on an office she never worked in), once per let-go in this agent; one not carried out yet is
 * started again at the agent's next start. What it says for the clearing's log line; atd off: said in the log, nothing
 * started (the remove deletes them all the same). $launch, $staff: the tests'.
 *
 * @return list<string>
 */
function officeStoreroomsLetGo(?callable $launch = null, ?string $staff = null): array
{
    $note = letGoStoreroomsDue($staff);
    if ($note === null || ($GLOBALS['storeroomsStarted'] ?? null) === $note['id']) {
        return [];
    }
    $GLOBALS['storeroomsStarted'] = $note['id'];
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
 * `php agent.php job letgo-storerooms` (officeStoreroomsLetGo()): Ms. Dustdevil still let go by the same note (hired again,
 * the staff list unreadable, no note: nothing — asked again before each deletion), her storerooms deleted; one line in
 * the office's log: how many went, what stays (maybe not the office's, couldn't go). Then that let-go is done
 * (letGoSpend()): it never deletes again. $o: officeRemoveHidden()'s (the tests'), log, hired, staff.
 */
function officeLetGoStoreroomsJob(array $o = []): int
{
    $log = $o['log'] ?? 'logLine';
    $staff = $o['staff'] ?? null;
    $lock = officeLetGoLock('storerooms', $o['run_dir'] ?? null);
    if ($lock === null) {
        return 0;                       // another sweep's job at it
    }
    $note = letGoStoreroomsDue($staff);
    $hired = $o['hired'] ?? fn (): bool => $note === null || (letGoStoreroomsDue($staff)['id'] ?? null) !== $note['id'];
    if ($hired()) {
        $log('Let go: cleanup — her storerooms not deleted: hired again, the staff list can\'t be read cleanly, or no let-go of hers noted here that isn\'t carried out');
        flock($lock, LOCK_UN);
        fclose($lock);
        return 0;
    }
    $r = officeRemoveHidden(['names' => [OFFICE_STOREROOM, OFFICE_STOREROOM_OLD], 'stop' => $hired] + $o);
    if (!$r['stopped'] && $note !== null) {
        letGoSpend('cleanup', $note['id'], $staff);
    }
    $said = ['deleted for good: ' . count($r['gone']) . ($r['gone'] ? ' (' . implode(', ', $r['gone']) . ')' : '')];
    $r['unclear'] && $said[] = 'kept, maybe not the office\'s own (a copy, a replica): ' . implode(', ', $r['unclear']);
    $r['left'] && $said[] = 'could not be deleted: ' . implode(', ', $r['left']);
    $r['stopped'] && $said[] = 'stopped: she was hired again';
    $log('Let go: cleanup — her storerooms ' . implode('; ', $said));
    flock($lock, LOCK_UN);
    fclose($lock);
    return 0;
}

// what Mr. Restori leaves beside what he brings back (agent/desks/restore*.php): <x>.aside-<stamp> (rsDoAside(): a folder,
// a file, a share's or a database's dataset, libvirt.img; mfDoAside()), <x>.putback-<stamp> (a put back's), <file>.restored-
// aside-<stamp> (rsAsideFor() off the flash), <folder>.before-dataset-<stamp> (mdDoAside()) — <stamp> his restore's own time
const LEFTOVER_ASIDE_NAME = '/\.(aside|putback|restored-aside|before-dataset)-(\d{8}-\d{6})$/D';
const LEFTOVER_ASIDE_ID   = '/^(\d{8}-\d{6})-[0-9a-f]{4}$/D';      // a journal's folder: <time>-<random> (RS_ID_PATTERN)
// his let-go (1.99.8, the reviews): a set-aside that couldn't be deleted is tried again on at most LEFTOVER_LETGO_TRIES days,
// and not after LEFTOVER_LETGO_DAYS since the first try failed — then it is kept, named once, and his job ends for good
const LEFTOVER_LETGO_TRIES = 3;
const LEFTOVER_LETGO_DAYS  = 7;
const LEFTOVER_LETGO_CLICK = 'letgo-click.json';        // in his journals' folder: a let-go clicked under 1.99.8 or later
const LEFTOVER_LETGO_STATE = 'letgo-tries.json';        // … what is tried again (officeAsidesTries())
const LEFTOVER_LETGO_RECORD_MAX = 1 << 20;              // the let-go's record for the Night Watchman: rotated to .1 beyond

/**
 * Mr. Restori's journals ($restore/<id>/journal.json — only plain files, no links, at most 4 MB), each with its folder's
 * name, its restore's own time and whether it FINISHED (officeAsideJournalDone()).
 *
 * @return list<array{id: string, stamp: string, j: array, done: bool}>
 */
function officeAsideJournals(string $restore): array
{
    $out = [];
    foreach (@scandir($restore) ?: [] as $id) {
        $file = "$restore/$id/journal.json";
        clearstatcache(true, $file);
        $st = preg_match(LEFTOVER_ASIDE_ID, $id, $m) && !is_link("$restore/$id") ? @lstat($file) : false;
        $j = $st !== false && ($st['mode'] & 0170000) === 0100000 && $st['size'] <= (4 << 20) ? json_decode((string) @file_get_contents($file), true) : null;
        if (is_array($j)) {
            $out[] = ['id' => $id, 'stamp' => $m[1], 'j' => $j, 'done' => officeAsideJournalDone($j)];
        }
    }
    return $out;
}

/**
 * Every place a journal of his names as somewhere he put or left something (1.99.8, the second code review's N1/N2): each
 * set-aside's `to`, `to_dataset` (a safety dump: its folder too), what a «make it a dataset» put aside (`mf_aside`) and the
 * `to`/`to_dataset` of EVERY step — a restore cut between rsDoAside()'s rename and the journal's next write has its step
 * `aside` running with its `to`, and `aside` still empty. Paths and dataset names as written (absolute paths only).
 *
 * @return list<string>
 */
function officeAsideJournalTos(array $j): array
{
    $tos = [];
    $mf = is_array($j['mf_aside'] ?? null) ? $j['mf_aside'] : [];
    $tos[] = $mf['aside'] ?? null;
    $tos[] = $mf['to'] ?? null;
    foreach ((array) ($j['aside'] ?? []) as $a) {
        if (is_array($a)) {
            $tos[] = $a['to'] ?? null;
            $tos[] = $a['to_dataset'] ?? null;
            ($a['what'] ?? '') === 'safety_dump' && is_string($a['to'] ?? null) && $tos[] = dirname($a['to']);
        }
    }
    foreach ((array) ($j['steps'] ?? []) as $s) {
        if (is_array($s)) {
            $tos[] = $s['to'] ?? null;
            $tos[] = $s['to_dataset'] ?? null;
        }
    }
    return array_values(array_unique(array_filter($tos, fn ($t): bool => is_string($t) && $t !== '' && !str_contains($t, '{'))));
}

/** A path his records name, its set-aside place under the name it has now (`_UnraidSecretaryOffice-restore` was its name before) — to compare */
function officeAsideNorm(string $path): string
{
    return str_replace('/' . OFFICE_ASIDE_OLD, '/' . OFFICE_ASIDE, $path);
}

/**
 * Did a restore of his finish, so that what it put aside is no more than an earlier version (1.99.8, the code review's F1:
 * a restore that failed or was cut off — the `move` after its `aside` never ran — leaves the user's data ONLY in the
 * aside)? Its own `result` ok or warnings (the job's last word: never queued, running, failed, interrupted, refused or
 * missing) and no put back of it open: none, or one that finished (ok, warnings) or never began (refused). A put back's
 * own journal (kind putback) by the same rule: one that failed after its own aside leaves the restored version in the
 * `.putback-` and the original in the `.aside-` — both stay.
 */
function officeAsideJournalDone(array $j): bool
{
    if (!in_array($j['result'] ?? null, ['ok', 'warnings'], true)) {
        return false;
    }
    $pb = $j['putback'] ?? null;
    return $pb === null || (is_array($pb) && in_array($pb['result'] ?? null, ['ok', 'warnings', 'refused'], true));
}

/**
 * What Mr. Restori's journals (officeAsideJournals()) name beside what he brought back: every `aside` entry whose `to` has
 * one of his names (LEFTOVER_ASIDE_NAME — `to_dataset`, `dataset` with it when he renamed a dataset), the dataset a «make
 * it a dataset» put aside (`mf_aside`), the folder it renamed first (its `md_aside` step), and the folder of each safety
 * dump (`what` safety_dump: <place>/restore/<app>/<stamp>). Each with its journal's own time, the place it was put aside
 * from (`from`: the live place — null for a dump) and whether its restore finished (`done`: false when ANY journal naming
 * it didn't). Anything else they name (his set-aside places, Ms. Dustdevil's storerooms, a VM's definition) is not of this
 * kind: officeRemoveHidden() and her let-go take those.
 *
 * @return array<string, array{path: string, ds: ?string, from_ds: ?string, from: ?string, kind: string, stamp: string, done: bool}>  path => what
 */
function officeAsidesNamed(string $restore): array
{
    $out = [];
    foreach (officeAsideJournals($restore) as ['stamp' => $stamp, 'j' => $j, 'done' => $done]) {
        $add = function (mixed $to, mixed $ds, mixed $fromDs, string $kind, mixed $from) use (&$out, $stamp, $done): void {
            if (!is_string($to) || $to === '' || $to[0] !== '/' || str_contains($to, '{')) {
                return;
            }
            if (isset($out[$to])) {
                $out[$to]['done'] = $out[$to]['done'] && $done;        // one journal of an unfinished restore names it: it stays
                return;
            }
            $out[$to] = ['path' => $to, 'ds' => is_string($ds) && $ds !== '' ? $ds : null, 'from_ds' => is_string($fromDs) && $fromDs !== '' ? $fromDs : null,
                         'from' => is_string($from) && $from !== '' && $from[0] === '/' ? $from : null, 'kind' => $kind, 'stamp' => $stamp, 'done' => $done];
        };
        foreach ((array) ($j['aside'] ?? []) as $a) {
            $to = is_array($a) ? ($a['to'] ?? null) : null;
            if (!is_string($to)) {
                continue;
            }
            if (($a['what'] ?? '') === 'safety_dump') {
                $add(dirname($to), null, null, 'dump', null);
            } elseif (preg_match(LEFTOVER_ASIDE_NAME, $to)) {
                $add($to, $a['to_dataset'] ?? null, $a['dataset'] ?? null, 'aside', $a['from'] ?? null);
            }
        }
        $mf = is_array($j['mf_aside'] ?? null) ? $j['mf_aside'] : [];
        $add($mf['aside'] ?? null, $mf['to'] ?? null, $mf['dataset'] ?? null, 'aside', $mf['path'] ?? null);
        foreach ((array) ($j['steps'] ?? []) as $s) {
            if (is_array($s) && ($s['do'] ?? '') === 'md_aside' && ($s['state'] ?? '') === 'ok') {
                $add($s['to'] ?? null, null, null, 'aside', $s['path'] ?? null);
            }
        }
    }
    return $out;
}

/**
 * For his let-go's sweep of his set-aside places (officeRemoveHidden()): what his journals of a restore that didn't
 * finish name (`held`: a dataset his pull put aside, every place they put something or a step was putting something —
 * officeAsideJournalTos(); a <stamp> folder of a set-aside place holding one stays whole), what his journals of a
 * FINISHED restore name (`named`: only a <stamp> folder of his set-aside place on the flash or in libvirt.img that one of
 * them names goes — the second code review's N1: never the whole place, whose kept copy no journal may name any more),
 * and for a finished one, the dataset each set-aside dataset was (`live`: it goes only while that one is there — the
 * share's place not empty).
 *
 * @return array{held: array<string, true>, named: array<string, true>, live: array<string, string>}
 */
function officeAsidesHiddenHeld(string $restore): array
{
    $held = $named = $live = [];
    foreach (officeAsideJournals($restore) as ['j' => $j, 'done' => $done]) {
        foreach ((array) ($j['aside'] ?? []) as $a) {
            if ($done && is_array($a) && is_string($a['to_dataset'] ?? null) && is_string($a['dataset'] ?? null) && $a['dataset'] !== '') {
                $live[$a['to_dataset']] = $a['dataset'];
            }
        }
        foreach (officeAsideJournalTos($j) as $to) {
            $done ? $named[$to] = true : $held[$to] = true;
        }
    }
    return ['held' => $held, 'named' => $named, 'live' => array_diff_key($live, $held)];
}

/**
 * Where a path of his lies on Unraid's own disks and pools (a path through /mnt/user or /mnt/user0: on each of them that
 * has its share), or in libvirt.img while it is mounted: [the folder it must stay inside (the share's top on that disk or
 * pool, libvirt's folder), the path there] — null for any other place (an Unassigned Devices pool, the flash, a path not
 * clean): never touched.
 *
 * @param list<string> $bases
 * @return list<array{0: string, 1: string}>|null
 */
function officeAsideParts(string $path, string $mnt, array $bases, string $libvirt): ?array
{
    if (preg_match('#(^|/)\.\.?(/|$)|//|[\x00-\x1f]#', $path)) {
        return null;
    }
    if (str_starts_with($path, "$libvirt/")) {
        return is_dir("$libvirt/qemu") ? [[$libvirt, $path]] : null;          // libvirt.img mounted (the VM service runs)
    }
    if (!preg_match('#^' . preg_quote($mnt, '#') . '/([^/]+)/([^/]+)/(.+)$#sD', $path, $m)) {
        return null;
    }
    $on = in_array($m[1], ['user', 'user0'], true) ? $bases : (in_array($m[1], $bases, true) ? [$m[1]] : []);
    if (!$on || in_array($m[1], array_diff(LEFTOVER_SKIP_TOP, ['user', 'user0']), true)) {
        return null;
    }
    return array_map(fn (string $b): array => ["$mnt/$b/$m[2]", "$mnt/$b/$m[2]/$m[3]"], array_values($on));
}

/** The engine's snapshot prefixes, every one it ever used here (uso-backup-, unraidbackup-, the one its settings name) */
function officeBackupPrefixes(): array
{
    try {
        $own = backupEngineSnapPrefixes();
    } catch (Throwable) {
        $own = [];
    }
    return array_values(array_unique(array_filter(array_merge([BACKUP_SNAP_PREFIX, BACKUP_SNAP_PREFIX_LEGACY], $own), fn ($p) => is_string($p) && $p !== '')));
}

/**
 * A dataset he would destroy, and those inside it, as `zfs list -r` sees them: its snapshots' names, whether one is the
 * engine's backup ($prefixes — 1.99.8, the owner: such a dataset stays, with its snapshots) or held (`zfs hold`: userrefs —
 * zfs would refuse; Ms. Snapshotini's «Keep»), and the bytes the datasets reference (the Night Watchman's record).
 * Null: zfs couldn't say.
 *
 * @param list<string> $prefixes
 * @return array{snaps: list<string>, backup: bool, held: bool, bytes: int}|null
 */
function officeDatasetSnaps(string $ds, callable $zfs, array $prefixes): ?array
{
    [$e, $text] = $zfs(['list', '-H', '-p', '-t', 'filesystem,volume,snapshot', '-o', 'name,referenced,userrefs', '-r', $ds]);
    if ($e !== 0) {
        return null;
    }
    $out = ['snaps' => [], 'backup' => false, 'held' => false, 'bytes' => 0];
    foreach (explode("\n", trim((string) $text)) as $line) {
        $f = explode("\t", $line);
        if (count($f) < 3 || ($f[0] !== $ds && !str_starts_with($f[0], "$ds/") && !str_starts_with($f[0], "$ds@"))) {
            continue;
        }
        $at = strpos($f[0], '@');
        if ($at === false) {
            $out['bytes'] += max(0, (int) $f[1]);
            continue;
        }
        $out['snaps'][] = $f[0];
        $name = substr($f[0], $at + 1);
        $out['backup'] = $out['backup'] || (bool) array_filter($prefixes, fn (string $p): bool => str_starts_with($name, $p));
        $out['held'] = $out['held'] || (int) $f[2] > 0;
    }
    return $out;
}

/**
 * What lies in a file or folder he deletes (never following a link, never across a mount): its entries (the folder
 * itself and every one in it — what a filesystem counts as unlinked) and their bytes on disk — for the Night Watchman's
 * record, written before it goes.
 *
 * @return array{files: int, bytes: int}
 */
function officeTreeTally(string $path, ?int $dev = null): array
{
    $st = @lstat($path);
    if ($st === false || ($dev !== null && $st['dev'] !== $dev)) {
        return ['files' => 0, 'bytes' => 0];
    }
    $out = ['files' => 1, 'bytes' => max(0, (int) $st['blocks']) * 512];
    if (($st['mode'] & 0170000) === 0040000) {
        foreach (@scandir($path) ?: [] as $n) {
            if ($n !== '.' && $n !== '..') {
                $t = officeTreeTally("$path/$n", $st['dev']);
                $out['files'] += $t['files'];
                $out['bytes'] += $t['bytes'];
            }
        }
    }
    return $out;
}

/**
 * The record of what his let-go deletes (1.99.8, the interaction review: the Night Watchman read the office's own deletions
 * as an attack): one line per dataset — {t, do: destroyed, ds, snaps: [<dataset>@<name>], bytes} — and per file or folder —
 * {t, do: deleted, path, fs, files, bytes} — appended BEFORE it goes, under a lock, in a folder only root can write
 * (data/office/letgo/deletes.jsonl; .1 beyond LEFTOVER_LETGO_RECORD_MAX), read by the Night Watchman like the partner
 * door's record (watchmanLetGoDeletes()). Never through a link. $file: the tests'.
 */
function officeLetGoRecord(array $e, ?string $file = null): bool
{
    $file ??= $GLOBALS['officeLetGoRecordFile'] ?? DATA_DIR . '/office/letgo/deletes.jsonl';
    $dir = dirname($file);
    clearstatcache(true, $dir);
    if (is_link($dir) || (file_exists($dir) && !is_dir($dir)) || (!is_dir($dir) && !is_dir(dirname($dir)))) {
        return false;
    }
    if (!is_dir($dir)) {
        $old = umask(0077);
        @mkdir($dir, 0700);
        umask($old);
    }
    $st = @lstat($dir);
    if ($st && (($st['mode'] & 0077) || $st['uid'] !== 0)) {
        @lchown($dir, 0);
        @lchgrp($dir, 0);
        @chmod($dir, 0700);
        clearstatcache(true, $dir);
        $st = @lstat($dir);
    }
    if (!$st || ($st['mode'] & 0170000) !== 0040000 || ($st['mode'] & 0077) || is_link($file)) {
        return false;
    }
    $line = jsonEncode(['t' => time()] + $e) . "\n";
    $old = umask(0077);
    $h = @fopen($file, 'a');
    umask($old);
    if (!$h) {
        return false;
    }
    flock($h, LOCK_EX);
    $fst = fstat($h);
    if ($fst && (($fst['mode'] & 0170000) !== 0100000 || $fst['nlink'] !== 1)) {
        fclose($h);
        return false;
    }
    if ($fst && $fst['size'] + strlen($line) > LEFTOVER_LETGO_RECORD_MAX && @rename($file, "$file.1")) {
        flock($h, LOCK_UN);
        fclose($h);
        $old = umask(0077);
        $h = @fopen($file, 'a');
        umask($old);
        if (!$h) {
            return false;
        }
        flock($h, LOCK_EX);
    }
    $ok = fwrite($h, $line) === strlen($line);
    flock($h, LOCK_UN);
    fclose($h);
    return $ok;
}

/**
 * What Mr. Restori left beside what he brought back, deleted for good at his let-go (1.99.8, the owner 2026-12-11: «his
 * ordinary set-asides go with his let-go too») — ONLY what his journals name (officeAsidesNamed()) and only while it still
 * is exactly that: his name with his restore's own time, on Unraid's own disks and pools or in libvirt.img (officeAsideParts()),
 *   a dataset  (he renamed one aside): named <dataset>.<his suffix>-<time> beside the one it was (same parent, so the same
 *              pool), still mounted where his journal says, no sign of `zfs receive` on it, above or inside it
 *              (officeZfsReceived()) — `zfs destroy -r` on exactly it, its snapshots with it, as his set-aside places go;
 *   a file or folder  on the filesystem of the folder it lies in (never a mount of its own, no mount inside it, no link on
 *              the way, not on a received dataset) — removed through letGoRemove() (never following a link, never
 *              across a mount);
 *   a safety dump's folder  <place>/restore/<app>/<time> holding only files — then its emptied <app> and restore folders.
 * Never the only copy (1.99.8, the reviews; the owner: when in doubt, keep): what a restore put aside that didn't finish
 * (officeAsideJournalDone(): failed, cut off, its put back open or failed — its safety dump too), and an aside whose
 * place it was put aside from is empty now (nothing there on any part: `from`), stay (`held`); a dataset carrying the
 * engine's backup snapshots stays with them (`backups`); one with a held snapshot stays at once (`holds`: zfs would
 * refuse). Each thing that goes is written into the Night Watchman's record first ($o['record'] — when that fails, it
 * stays: `left`, tried again). A sleeping disk may wake
 * (his let-go is one click of the owner's — its retries too); $o['only'] (keys: what his journals name) the retry's.
 * What his journals name in another shape, or where zfs can't say, stays (`unclear`, `unknown`); what is beside them with
 * one of his names but no journal names stays too (`unnamed` — looked for only in the folders his journals name, never
 * by walking a share; not on a retry). $o['stop'] asked before each deletion (hired again meanwhile: nothing more —
 * `stopped`). $o: restore (his journals' folder), mnt, libvirt, bases, zpool, zfs, mounts, prefixes (the tests').
 * {gone, left, unclear, unnamed, unknown, held, backups, holds: [path or key], retry: [key — tried again], stopped}
 *
 * @return array{gone: list<string>, left: list<string>, unclear: list<string>, unnamed: list<string>, unknown: list<string>, held: list<string>,
 *               backups: list<string>, holds: list<string>, retry: list<string>, stopped: bool}
 */
function officeRemoveAsides(array $o = []): array
{
    $mnt = rtrim((string) ($o['mnt'] ?? '/mnt'), '/');
    $libvirt = rtrim((string) ($o['libvirt'] ?? '/etc/libvirt'), '/');
    $bases = $o['bases'] ?? officeUnraidBases();
    $zfs = $o['zfs'] ?? function (array $args): array {
        $bin = bin('zfs');
        return $bin === null ? [127, '', 'no zfs'] : run(array_merge([$bin], $args), 300);
    };
    $only = isset($o['only']) && is_array($o['only']) ? $o['only'] : null;
    $stop = $o['stop'] ?? null;
    $record = $o['record'] ?? null;
    $out = ['gone' => [], 'left' => [], 'unclear' => [], 'unnamed' => [], 'unknown' => [], 'held' => [], 'backups' => [], 'holds' => [],
            'retry' => [], 'stopped' => false];
    $named = officeAsidesNamed((string) ($o['restore'] ?? DATA_DIR . '/restore'));
    if (!$named) {
        return $out;
    }
    $prefixes = $o['prefixes'] ?? officeBackupPrefixes();
    $mounts = $o['mounts'] ?? mountTable();
    $pools = null;
    $lists = [];                       // pool => [dataset => mountpoint] (null: zfs couldn't say)
    $list = function (string $pool) use (&$lists, &$pools, $o, $bases, $zfs): ?array {
        $pools ??= array_values(array_intersect($o['zpool'] ?? officeZpools(), $bases));
        if (!in_array($pool, $pools, true)) {
            return [];
        }
        if (!array_key_exists($pool, $lists)) {
            [$e, $text] = $zfs(['list', '-H', '-o', 'name,mountpoint', '-r', '-t', 'filesystem', $pool]);
            $lists[$pool] = null;
            if ($e === 0) {
                $lists[$pool] = [];
                foreach (explode("\n", trim((string) $text)) as $line) {
                    $f = explode("\t", $line);
                    count($f) === 2 && $lists[$pool][$f[0]] = $f[1];
                }
            }
        }
        return $lists[$pool];
    };
    // the filesystem a path lies on: its mount (mountTable()'s longest one above it)
    $fsOf = function (string $p) use ($mounts): ?array {
        $best = null;
        foreach ($mounts as $m) {
            $at = rtrim((string) ($m['mount'] ?? ''), '/');
            if ($at !== '' && under($p, $at) && ($best === null || strlen($at) > strlen((string) $best['mount']))) {
                $best = $m + ['mount' => $at];
            }
        }
        return $best;
    };
    $stopped = function () use (&$out, $stop): bool {
        return $out['stopped'] = $out['stopped'] || ($stop !== null && (bool) $stop());
    };
    $mine = [];                         // every place the journals name (to tell the unnamed ones apart)
    $folders = [];                      // the folders they lie in (looked into for unnamed ones)
    foreach ($named as $u) {
        $parts = officeAsideParts($u['path'], $mnt, $bases, $libvirt) ?? [];
        foreach ($parts as [$root, $p]) {
            $mine[$p] = true;
            $folders[dirname($p)] = $u['kind'];
        }
    }
    foreach ($named as $key => $u) {
        $key = (string) $key;
        if ($only !== null && !isset($only[$key])) {
            continue;                                // a retry: only what couldn't go last time
        }
        if ($out['stopped']) {
            break;
        }
        $parts = officeAsideParts($u['path'], $mnt, $bases, $libvirt);
        $nm = [];
        $ok = $u['kind'] === 'dump'
            ? $parts !== null && basename($u['path']) === $u['stamp'] && preg_match('#/(?:backup|unraid-backup)/restore/[^/]+/\d{8}-\d{6}$#D', $u['path'])
            : $parts !== null && preg_match(LEFTOVER_ASIDE_NAME, $u['path'], $nm) && $nm[2] === $u['stamp'];
        if (!$u['done']) {
            $out['held'][] = $u['ds'] ?? $u['path'];          // its restore didn't finish: maybe the only copy (whatever its shape or place)
            continue;
        }
        if (!$ok) {
            $out['unclear'][] = $u['path'];        // not his shape, his time or a place of Unraid's own: it stays
            continue;
        }
        $pool = $u['ds'] !== null ? explode('/', $u['ds'])[0] : null;
        // the place it was put aside from: on the dataset's own pool, else on every part of its share
        $live = $u['from'] === null ? null : officeAsideParts($u['from'], $mnt, $pool !== null ? [$pool] : $bases, $libvirt);
        if ($u['kind'] !== 'dump') {
            $there = false;
            foreach ($live ?? [] as [, $lp]) {
                clearstatcache(true, $lp);
                $there = $there || @lstat($lp) !== false;
            }
            if (!$there) {
                $out['held'][] = $u['ds'] ?? $u['path'];      // nothing at the place it came from: maybe the only copy
                continue;
            }
        }
        // a dataset he renamed aside: <dataset>.<suffix>-<time> beside the one it was, where his journal says it is mounted
        if ($u['ds'] !== null) {
            $tail = '.' . $nm[1] . '-' . $nm[2];
            if ($u['from_ds'] === null || !str_contains($u['ds'], '/') || $u['ds'] !== $u['from_ds'] . $tail || preg_match('/[\s@#%]/', $u['ds'])) {
                $out['unclear'][] = $u['ds'];
                continue;
            }
            $all = $list((string) $pool);
            if ($all === null) {
                $out['unknown'][] = $u['ds'];
                $out['retry'][] = $key;
                continue;
            }
            if (!isset($all[$u['ds']])) {
                continue;                            // gone already (put back, put away into Ms. Dustdevil's storeroom)
            }
            if (!in_array($all[$u['ds']], array_column($parts, 1), true)) {
                $out['unclear'][] = $u['ds'];        // mounted elsewhere than his journal says
                continue;
            }
            $inside = array_values(array_filter(array_keys($all), fn ($d) => str_starts_with((string) $d, $u['ds'] . '/')));
            $received = officeZfsReceived($u['ds'], $inside, $zfs);
            if ($received !== false) {
                $out['unclear'][] = $u['ds'];
                if ($received === null) {
                    $out['unknown'][] = $u['ds'];
                    $out['retry'][] = $key;
                }
                continue;
            }
            $snaps = officeDatasetSnaps($u['ds'], $zfs, $prefixes);
            if ($snaps === null) {
                $out['unknown'][] = $u['ds'];
                $out['retry'][] = $key;
                continue;
            }
            if ($snaps['backup'] || $snaps['held']) {
                $out[$snaps['backup'] ? 'backups' : 'holds'][] = $u['ds'];     // kept with its snapshots / zfs would refuse
                continue;
            }
            if ($stopped()) {
                break;
            }
            if ($record !== null && !$record(['do' => 'destroyed', 'ds' => $u['ds'], 'snaps' => $snaps['snaps'], 'bytes' => $snaps['bytes']])) {
                $out['left'][] = $u['ds'] . ' (not noted for the Night Watchman)';     // never deleted unnoted (the reviews' N5): tried again
                $out['retry'][] = $key;
                continue;
            }
            [$e, , $err] = $zfs(['destroy', '-r', $u['ds']]) + [2 => ''];
            $out[$e === 0 ? 'gone' : 'left'][] = $u['ds'] . ($e === 0 ? '' : ' (zfs: ' . mb_substr(trim((string) $err), 0, 200) . ')');
            if ($e === 0) {
                clearstatcache(true, $all[$u['ds']]);
                @rmdir($all[$u['ds']]);            // the empty folder ZFS may leave at its mountpoint
            } else {
                $out['retry'][] = $key;
            }
            continue;
        }
        foreach ($parts as [$root, $p]) {
            clearstatcache(true, $p);
            $st = @lstat($p);
            if ($st === false) {
                continue;                            // not on this disk or pool (or gone already)
            }
            $parent = dirname($p);
            $pst = @stat($parent);
            $fs = $fsOf($p);
            $inner = array_filter($mounts, fn ($m) => under(rtrim((string) ($m['mount'] ?? ''), '/'), $p));
            $real = @realpath($parent);
            $dump = $u['kind'] !== 'dump' || ($st['mode'] & 0170000) === 0040000 && !array_filter(@scandir($p) ?: [], function (string $n) use ($p): bool {
                if ($n === '.' || $n === '..') {
                    return false;
                }
                $x = @lstat("$p/$n");
                return $x === false || ($x['mode'] & 0170000) !== 0100000;      // only plain files in a dump's folder
            });
            if ($pst === false || $pst['dev'] !== $st['dev'] || $real !== $parent || $inner || !$dump
                || ($fs !== null && ($fs['fs'] ?? '') === 'zfs' && officeZfsReceived((string) ($fs['source'] ?? ''), [], $zfs) !== false)) {
                $out['unclear'][] = $p;              // a mount of its own or inside it, a link on the way, a received copy, not his dump
                continue;
            }
            if ($stopped()) {
                break 2;
            }
            if ($record !== null) {
                $t = officeTreeTally($p);
                if (!$record(['do' => 'deleted', 'path' => $p, 'fs' => (string) ($fs['fs'] ?? ''), 'files' => $t['files'], 'bytes' => $t['bytes']])) {
                    $out['left'][] = "$p (not noted for the Night Watchman)";       // never deleted unnoted (the reviews' N5): tried again
                    $out['retry'][] = $key;
                    continue;
                }
            }
            letGoRemove($p, [$root]);
            clearstatcache(true, $p);
            $gone = !file_exists($p) && !is_link($p);
            $out[$gone ? 'gone' : 'left'][] = $p;
            if (!$gone) {
                $out['retry'][] = $key;
            }
            if ($gone && $u['kind'] === 'dump' && @rmdir(dirname($p))) {
                @rmdir(dirname($p, 2));            // its app's folder, then restore/, once empty
            }
        }
    }
    // beside them: what has one of his names (a dump's folder: a time) and no journal names — it stays, named (not on a retry)
    foreach ($only === null ? $folders : [] as $dir => $kind) {
        foreach (is_dir((string) $dir) && !is_link((string) $dir) ? @scandir((string) $dir) ?: [] : [] as $n) {
            $p = "$dir/$n";
            if (!isset($mine[$p]) && ($kind === 'dump' ? preg_match('/^\d{8}-\d{6}$/D', $n) : preg_match(LEFTOVER_ASIDE_NAME, $n))) {
                $out['unnamed'][] = $p;
            }
        }
    }
    foreach (['unclear', 'unknown', 'held', 'retry'] as $k) {
        $out[$k] = array_values(array_unique($out[$k]));
    }
    return $out;
}

/**
 * Mr. Restori's let-go (1.99.7, the owner: everything of his goes, his set-aside places too, for good): his set-aside places
 * (`.UnraidSecretaryOffice-restore` on the flash, in libvirt.img, a share's dataset his pull put aside — with its
 * snapshots) deleted by the remove's own code (officeRemoveHidden() with only the set-aside names: Ms. Dustdevil's
 * storerooms are hers), then his journals and records in the data folder (LETGO_DATA: they name the datasets — read
 * first, deleted last). His clearing starts it in the background (atd: zfs looks at every pool of Unraid's and may wake a
 * sleeping one — his let-go is one click of the owner's) while his journals are still there — once per staff list as it
 * stands in this agent (a sweep again at the agent's next start or the list's next change: the Team Lead's minute retry
 * for another desk at work doesn't start it anew; 1.99.8: the Team Lead's round tries again — caretakerLetGoRetry(), $again
 * true: `--retry`; it may wake a disk, as the let-go itself (the owner) — while his journals are still there and a retry
 * is due, and asks for $quiet: the job then logs only what changed, and says nothing when atd can't take it). What it says for the clearing's log line; atd off: said in the
 * log, nothing started (the remove deletes them all the same). $launch, $staff: the tests'. Also beside what he brought
 * back (officeRemoveAsides(): what his journals name).
 *
 * @return list<string>
 */
function officeAsidesLetGo(?callable $launch = null, ?string $staff = null, bool $again = false, bool $quiet = false): array
{
    $staff ??= $GLOBALS['agentStaffFile'] ?? DATA_DIR . '/office/staff.json';
    clearstatcache(true, $staff);
    $st = @stat($staff);
    $stamp = $st === false ? 'none' : "{$st['ino']}:{$st['mtime']}:{$st['size']}";
    if (!$again && ($GLOBALS['officeAsidesStarted'] ?? null) === $stamp) {
        return [];
    }
    $args = [PHP_BINARY, OFFICE_DIR . '/agent/agent.php', 'job', 'letgo-asides', ...($again ? ['--retry'] : []), ...($quiet ? ['--quiet'] : [])];
    try {
        ($launch ?? $GLOBALS['asideLaunch'] ?? fn (array $a) => hostLaunch('letgo-asides', $a))($args);
    } catch (Throwable $e) {
        $quiet || logLine('Let go: restore — his set-aside places not deleted: ' . $e->getMessage());
        return [];
    }
    $GLOBALS['officeAsidesStarted'] = $stamp;
    return ['his set-aside places and journals deleted in the background'];
}

/**
 * Mr. Restori hired again (the third review's F4): his let-go's click and its job's state (LEFTOVER_LETGO_CLICK,
 * LEFTOVER_LETGO_STATE) go — an earlier let-go's click never stands for a later one. The web side's hire does it
 * (src/staff.php, officeStaffRestoreHired()), the Team Lead's tick too when he sees him hired anew. Only plain files,
 * never through a link. True when something went.
 */
function officeAsidesHiredAgain(string $restore): bool
{
    clearstatcache(true, $restore);
    if (is_link($restore) || !is_dir($restore)) {
        return false;
    }
    $gone = false;
    foreach ([LEFTOVER_LETGO_CLICK, LEFTOVER_LETGO_STATE] as $f) {
        clearstatcache(true, "$restore/$f");
        if (is_file("$restore/$f") && !is_link("$restore/$f")) {
            $gone = @unlink("$restore/$f") || $gone;
        }
    }
    return $gone;
}

/**
 * The let-go click beside his journals (the let-go action writes it with its note's id: src/staff.php,
 * officeStaffRestoreClick()): {t, id} — null when there is none in exactly that shape (a let-go of an older version: his
 * ordinary set-asides stay, named once).
 *
 * @return array{t: int, id: string}|null
 */
function officeAsidesClick(string $restore): ?array
{
    $file = "$restore/" . LEFTOVER_LETGO_CLICK;
    clearstatcache(true, $file);
    $st = @lstat($file);
    $j = $st !== false && ($st['mode'] & 0170000) === 0100000 && $st['size'] < 4096 ? json_decode((string) @file_get_contents($file), true) : null;
    return is_array($j) && ($j['v'] ?? null) === 1 && is_int($j['t'] ?? null) && is_string($j['id'] ?? null) && preg_match('/^[0-9a-f]{12}$/D', $j['id'])
        ? ['t' => $j['t'], 'id' => $j['id']] : null;
}

/**
 * What his let-go's job tries again (beside his journals, LEFTOVER_LETGO_STATE): the let-go it belongs to (`click`: the
 * click's id, null for an older let-go), when the first try failed (`first`), and per thing that couldn't go — the key his
 * sweep knows it by (a path his journals name, a dataset, a <stamp> folder, `pool:<name>`) — on how many days it was tried
 * (`n`) and the last day (`day`, Ymd); what an earlier run of it kept (`keep`: maybe the only copy, backup snapshots, a
 * held snapshot — a retry looks only at what couldn't go); once the job ended with journals kept (officeAsidesKeptJournals()
 * — a later let-go and the remove still know what stays): when (`ended`) and which journals (`kept`: their folders'
 * names). Null: none in exactly that shape (the job's first run for this let-go).
 *
 * @return array{click: ?string, first: ?int, items: array<string, array{n: int, day: string}>, ended: ?int, kept: list<string>, keep: list<string>}|null
 */
function officeAsidesTries(string $restore): ?array
{
    $file = "$restore/" . LEFTOVER_LETGO_STATE;
    clearstatcache(true, $file);
    $st = @lstat($file);
    $j = $st !== false && ($st['mode'] & 0170000) === 0100000 && $st['size'] < (1 << 20) ? json_decode((string) @file_get_contents($file), true) : null;
    if (!is_array($j) || ($j['v'] ?? null) !== 1 || !is_array($j['items'] ?? null) || !array_key_exists('click', $j) || !array_key_exists('first', $j)
        || !(is_string($j['click']) || $j['click'] === null) || !(is_int($j['first']) || $j['first'] === null)) {
        return null;
    }
    $items = [];
    foreach ($j['items'] as $k => $t) {
        if (is_array($t) && is_int($t['n'] ?? null) && is_string($t['day'] ?? null) && preg_match('/^\d{8}$/D', $t['day'])) {
            $items[(string) $k] = ['n' => $t['n'], 'day' => $t['day']];
        }
    }
    $kept = array_values(array_filter(is_array($j['kept'] ?? null) ? $j['kept'] : [], fn ($id): bool => is_string($id) && (bool) preg_match(LEFTOVER_ASIDE_ID, $id)));
    $keep = array_values(array_filter(is_array($j['keep'] ?? null) ? $j['keep'] : [], fn ($k): bool => is_string($k) && $k !== ''));
    return ['click' => $j['click'], 'first' => $j['first'], 'items' => $items, 'ended' => is_int($j['ended'] ?? null) ? $j['ended'] : null, 'kept' => $kept,
            'keep' => $keep];
}

/**
 * Did his let-go's job end for this let-go, keeping only journals that name what stays (officeAsidesTries()'s `ended`,
 * the same click)? Not when a journal it didn't keep is there (hired again since, a restore of his: a let-go to come).
 */
function officeAsidesEnded(string $restore): bool
{
    $t = officeAsidesTries($restore);
    if ($t === null || $t['ended'] === null || $t['click'] !== (officeAsidesClick($restore)['id'] ?? null)) {
        return false;
    }
    foreach (@scandir($restore) ?: [] as $id) {
        if (preg_match(LEFTOVER_ASIDE_ID, $id) && !in_array($id, $t['kept'], true)) {
            return false;
        }
    }
    return true;
}

/**
 * The journals of his that stay at his let-go: their folders' names — every journal of a restore that didn't finish
 * (officeAsideJournalDone(); the third review's F2: whatever became of what it names — libvirt.img not mounted, a place not
 * Unraid's own, zfs not answering), every folder whose journal can't be read (finished or not can't be told), and every
 * journal that names something his let-go keeps ($kept: paths, datasets, <stamp> folders — maybe the only copy, backup
 * snapshots, a held snapshot). They stay so that a later let-go and the plugin's remove still know what stays; «Put back»
 * of one works only while everything it names is still there (a finished restore's other set-asides may have gone).
 *
 * @param list<string> $kept
 * @return list<string>
 */
function officeAsidesKeptJournals(string $restore, array $kept): array
{
    $kept = array_map('officeAsideNorm', $kept);
    $read = [];
    foreach (officeAsideJournals($restore) as $e) {
        $read[$e['id']] = $e;
    }
    $out = [];
    foreach (@scandir($restore) ?: [] as $id) {
        if (!preg_match(LEFTOVER_ASIDE_ID, $id) || is_link("$restore/$id") || !is_dir("$restore/$id")) {
            continue;
        }
        $e = $read[$id] ?? null;
        if ($e === null || !$e['done']) {
            $out[] = $id;               // can't be read, or its restore didn't finish
            continue;
        }
        foreach (officeAsideJournalTos($e['j']) as $to) {
            $to = officeAsideNorm($to);
            if (array_filter($kept, fn (string $k): bool => under($to, $k))) {
                $out[] = $id;
                break;
            }
        }
    }
    return $out;
}

/**
 * Is a retry of his let-go's job due (the Team Lead's round, caretakerLetGoRetry())? Not when what stayed was tried today
 * already; while no try is recorded yet, yes. Never asks which disk sleeps (the owner: a let-go may wake one, its retry too).
 */
function officeAsidesRetryDue(string $restore, int $now): bool
{
    if (officeAsidesEnded($restore)) {
        return false;                  // ended: what stays, stays (its journals kept)
    }
    $t = officeAsidesTries($restore);
    if ($t !== null && $t['click'] === (officeAsidesClick($restore)['id'] ?? null)) {
        $old = $t['first'] !== null && $now - $t['first'] >= LEFTOVER_LETGO_DAYS * 86400;
        return $old || (bool) array_filter($t['items'], fn (array $x): bool => $x['day'] !== date('Ymd', $now));
    }
    return true;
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

/**
 * A put back of his waits while his let-go's job holds its lock (1.99.8, the code review's F5: hired again and «Put back»
 * of a journal the job is deleting from): the lock shared, polled each second ($tick: the put back's heartbeat; true =
 * asked to stop: null). Held until the put back ends, so no let-go job starts meanwhile. $runDir: the tests'.
 *
 * @return resource|null
 */
function officeLetGoWait(string $name, ?callable $tick = null, ?string $runDir = null)
{
    $runDir ??= RUN_DIR;
    @mkdir($runDir, 0700, true);
    $h = @fopen("$runDir/letgo-$name.lock", 'c');
    if (!$h) {
        return null;
    }
    while (!flock($h, LOCK_SH | LOCK_NB)) {
        if ($tick !== null && $tick()) {
            fclose($h);
            return null;
        }
        usleep(1000000);
    }
    return $h;
}

/**
 * Was Mr. Restori let go here, by the note of it (src/staff.php, officeLetGoNoted()), and not hired since? Never because he
 * isn't on the list. His journals lead to what is deleted, so they must be the ones that were there then: the click
 * beside them carries the same note's id (not so for journals brought back from a backup, or of an older let-go).
 * $staff, $restore (his journals' folder): the tests'.
 */
function officeAsidesLetGoHere(?string $staff = null, ?string $restore = null): bool
{
    $staff ??= letGoStaffFile();
    $restore ??= DATA_DIR . '/restore';
    $hired = letGoStaffHired($staff);
    $note = $hired === null || in_array('restore', $hired, true) ? null : officeLetGoNoted($staff, 'restore');
    if ($note === null) {
        return false;
    }
    return (officeAsidesClick($restore)['id'] ?? null) === $note['id'] || !preg_grep(LEFTOVER_ASIDE_ID, @scandir($restore) ?: []);
}

/** Mr. Restori hired again, the staff list not read cleanly, or no let-go of his noted here (then nothing of his is touched) */
function officeAsidesHired(): bool
{
    return !officeAsidesLetGoHere();
}

/**
 * `php agent.php job letgo-asides [--retry] [--quiet]` (officeAsidesLetGo()): Mr. Restori still let go (hired again, or the
 * staff list unreadable: nothing — asked again before each deletion), his set-aside places deleted for good — read by his
 * journals first (officeHiddenRecorded()) —, then his journals and records (letGoDataPaths('restore')). 1.99.8 (the
 * owner): first what he left beside what he brought back, as his journals name it (officeRemoveAsides()) — only for a
 * let-go clicked under 1.99.8 or later (officeAsidesClick(); an older one: named once, they stay). Never the only copy:
 * what a restore that didn't finish put aside stays, in his set-aside places too (officeAsidesHiddenHeld()); a dataset
 * with the engine's backup snapshots stays; a held snapshot keeps its dataset at once. Each thing deleted is written into
 * the Night Watchman's record first (officeLetGoRecord()).
 * What couldn't go (zfs refused, a file stayed, zfs couldn't say, the Night Watchman's record not written) is tried again
 * on another day, by the Team Lead's round (caretakerLetGoRetry()) — only that, a sleeping disk may wake — on at most
 * LEFTOVER_LETGO_TRIES days and not after LEFTOVER_LETGO_DAYS: then kept, named once; his journals stay meanwhile
 * (LEFTOVER_LETGO_STATE beside them); a due one not found that day (gone already, or its place not there — libvirt.img
 * not mounted, a pool not imported) is no more tried, said (the third review's F6). Then the job ends for good: the
 * journals that name what it keeps (maybe the only copy, backup snapshots, a held snapshot) and every journal of a restore
 * that didn't finish stay (officeAsidesKeptJournals(): a later let-go and the remove still know what stays; «Put back» of
 * one works only while everything it names is still there), noted as ended (officeAsidesEnded(): nothing tried again);
 * his other journals and records go.
 * One line in the office's log — with $o['quiet'] only when something changed.
 * $o: officeRemoveHidden()'s and officeRemoveAsides()'s (the tests'), log, hired, data (the data folder), run_dir, quiet,
 * retry (the Team Lead's round), now, record.
 */
function officeLetGoAsidesJob(array $o = []): int
{
    $log = $o['log'] ?? 'logLine';
    $hired = $o['hired'] ?? 'officeAsidesHired';
    if ($hired()) {
        $log('Let go: restore — his set-aside places not deleted: hired again, the staff list can\'t be read cleanly, or no let-go of his noted here');
        return 0;
    }
    $lock = officeLetGoLock('asides', $o['run_dir'] ?? null);
    if ($lock === null) {
        return 0;                       // another sweep's job at it
    }
    $release = function () use ($lock): int {
        flock($lock, LOCK_UN);
        fclose($lock);
        return 0;
    };
    $data = rtrim((string) ($o['data'] ?? DATA_DIR), '/');
    $restore = "$data/restore";
    $now = (int) ($o['now'] ?? time());
    $today = date('Ymd', $now);
    if (officeAsidesEnded($restore)) {
        return $release();             // ended for this let-go: what stays, stays (its journals kept)
    }
    $click = officeAsidesClick($restore);
    $tries = officeAsidesTries($restore);
    $again = $tries !== null && $tries['ended'] === null && $tries['click'] === ($click['id'] ?? null);      // what stayed at this let-go's first run
    $only = null;
    $expired = false;
    if ($again) {
        $expired = $tries['first'] !== null && $now - $tries['first'] >= LEFTOVER_LETGO_DAYS * 86400;
        $due = array_filter($tries['items'], fn (array $t): bool => $t['day'] !== $today);
        if (!$due && !$expired) {
            return $release();         // tried today already
        }
        $only = $expired ? [] : array_fill_keys(array_keys($due), true);
    }
    $with = ['stop' => fn (): bool => (bool) $hired(), 'record' => $o['record'] ?? fn (array $e): bool => officeLetGoRecord($e), 'only' => $only];
    $none = ['gone' => [], 'left' => [], 'unclear' => [], 'unnamed' => [], 'unknown' => [], 'held' => [], 'backups' => [], 'holds' => [],
             'retry' => [], 'stopped' => false];
    // what he left beside what he brought back (1.99.8): only what his journals name, exactly so — only for a let-go clicked
    // under 1.99.8 or later; an older let-go's are named once and stay (as that version said)
    $a = $click !== null ? officeRemoveAsides($with + ['restore' => $restore] + $o) : $none;
    $older = !$again && $click === null ? array_keys(officeAsidesNamed($restore)) : [];
    // never the shares' tops: he puts nothing there (the flash, libvirt.img, a pool's dataset)
    $r = officeRemoveHidden($with + ['names' => [OFFICE_ASIDE, OFFICE_ASIDE_OLD], 'restore' => $restore, 'tops' => false, 'snaps' => true]
        + officeAsidesHiddenHeld($restore) + $o);
    $names = function (array $l): string {
        return implode(', ', array_slice($l, 0, LEFTOVER_NAMED)) . (count($l) > LEFTOVER_NAMED ? ' … (' . count($l) . ')' : '');
    };
    // what stayed: tried again on another day — at most LEFTOVER_LETGO_TRIES days, never after LEFTOVER_LETGO_DAYS
    $items = $again ? $tries['items'] : [];
    $first = $again ? $tries['first'] : null;
    $next = $kept = [];
    foreach (array_values(array_unique(array_merge($a['retry'], $r['retry']))) as $k) {
        $n = ($items[$k]['n'] ?? 0) + 1;
        $first ??= $now;
        if ($n >= LEFTOVER_LETGO_TRIES) {
            $kept[] = $k;
        } else {
            $next[$k] = ['n' => $n, 'day' => $today];
        }
    }
    foreach ($items as $k => $t) {
        if (!isset($next[$k]) && !in_array($k, $kept, true) && !isset($only[$k])) {
            $next[$k] = $t;            // not due today: as it was
        }
    }
    // a due one this run didn't name again: deleted — or not found today (gone already, its place not there: libvirt.img not
    // mounted, a pool not imported); no more tried either way, said when it wasn't deleted (the third review's F6)
    $tried = array_merge($a['retry'], $r['retry']);
    $base = fn (string $x): string => basename((string) preg_replace('/ \(.*$/s', '', $x));
    $seen = array_flip(array_map($base, array_merge(...array_map(fn (string $k): array => array_merge($r[$k], $a[$k]),
        ['gone', 'left', 'held', 'backups', 'holds', 'unclear', 'unnamed', 'unknown']))));
    $pools = null;
    $dropped = [];
    foreach (array_keys($only ?? []) as $k) {
        $k = (string) $k;
        if (in_array($k, $tried, true) || isset($seen[$base($k)])) {
            continue;
        }
        if (str_starts_with($k, 'pool:')) {
            $pools ??= $o['zpool'] ?? officeZpools();
            if (in_array(substr($k, 5), $pools, true)) {
                continue;               // listed this time: what of his is in it was looked at
            }
        }
        $dropped[] = $k;
    }
    if ($expired || ($first !== null && $now - $first >= LEFTOVER_LETGO_DAYS * 86400)) {
        $kept = array_merge($kept, array_keys($next));
        $next = [];
    }
    $said = ['deleted for good: ' . count($r['gone']) . ($r['gone'] ? ' (' . implode(', ', $r['gone']) . ')' : '')];
    $a['gone'] && $said[] = 'beside what he brought back, deleted for good: ' . count($a['gone']) . ' (' . $names($a['gone']) . ')';
    $held = array_values(array_unique(array_merge($r['held'], $a['held'])));
    $held && $said[] = 'kept, maybe the only copy (its restore or put back did not finish, or its place is empty now): ' . $names($held);
    $backups = array_merge($r['backups'], $a['backups']);
    $backups && $said[] = 'kept: it holds backup snapshots — ' . $names($backups);
    $holds = array_merge($r['holds'], $a['holds']);
    $holds && $said[] = 'kept: a snapshot of it is held (zfs hold) — ' . $names($holds);
    $older && $said[] = 'kept, no let-go of his noted by this version (one of an older version, or the note could not be written): what his journals name '
        . 'beside what he brought back stays: ' . $names($older);
    $r['unclear'] && $said[] = 'kept, maybe not the office\'s own (a copy, a replica): ' . implode(', ', $r['unclear']);
    $a['unclear'] && $said[] = 'kept, not exactly as his journals name them: ' . $names($a['unclear']);
    $unnamed = array_merge($r['unnamed'], $a['unnamed']);
    $unnamed && $said[] = 'kept, no journal of a finished restore of his names them: ' . $names($unnamed);
    $left = array_merge($r['left'], $a['left']);
    $unknown = array_values(array_unique(array_merge($r['unknown'], $a['unknown'])));
    $left && $said[] = 'could not be deleted: ' . $names($left);
    $unknown && $said[] = 'zfs could not say for: ' . implode(', ', $unknown);
    $kept && $said[] = 'kept for good, no more tries: ' . $names($kept);
    $dropped && $said[] = 'no more tries, not found today (gone already, or its place not there — libvirt.img not mounted, a pool not imported): '
        . $names($dropped);
    $changed = $r['gone'] || $a['gone'] || $kept || $held || $backups || $holds || $older || $dropped;
    // what this let-go keeps, by this run and the earlier ones (a retry looks only at what couldn't go): their journals stay
    $keepNames = array_values(array_unique(array_merge($held, $backups, $holds, $again ? $tries['keep'] : [])));
    if ($a['stopped'] || $r['stopped'] || ($o['hired'] ?? 'officeAsidesHired')()) {      // asked again: he may be hired again while it ran
        $said[] = 'his journals kept: hired again meanwhile';
    } elseif ($next) {
        try {
            writeAtomic("$restore/" . LEFTOVER_LETGO_STATE, jsonEncode(['v' => 1, 'click' => $click['id'] ?? null, 'first' => $first, 'items' => $next,
                                                                         'keep' => $keepNames]), 0600, 0, 0);
        } catch (Throwable $e) {
            $said[] = 'what stays not noted: ' . $e->getMessage();
        }
        $said[] = 'his journals kept (they name what is tried again on another day — at most '
            . LEFTOVER_LETGO_TRIES . ' days): ' . $names(array_keys($next));
    } else {
        // the journals naming what stays and those of restores that didn't finish are kept (the reviews' N1, the third
        // review's F2: a later let-go and the remove still know what stays; «Put back» only while all a journal names is
        // there) — and noted, so that nothing is tried again; the others and his records go
        $keep = officeAsidesKeptJournals($restore, $keepNames);
        $spare = $keep ? array_merge($keep, [LEFTOVER_LETGO_CLICK, LEFTOVER_LETGO_STATE]) : [];
        $gone = [];
        foreach (letGoDataPaths('restore', $data) as $p) {
            if ($keep && $p === $restore) {
                foreach (@scandir($restore) ?: [] as $e) {
                    if ($e !== '.' && $e !== '..' && !in_array($e, $spare, true) && letGoRemove("$restore/$e", [$data])) {
                        $gone[] = "restore/$e";
                    }
                }
            } elseif (letGoRemove($p, [$data])) {
                $gone[] = basename($p);
            }
        }
        if ($keep) {
            try {
                writeAtomic("$restore/" . LEFTOVER_LETGO_STATE, jsonEncode(['v' => 1, 'click' => $click['id'] ?? null, 'first' => null, 'items' => [],
                                                                             'keep' => $keepNames, 'ended' => $now, 'kept' => $keep]), 0600, 0, 0);
            } catch (Throwable $e) {
                $said[] = 'what stays not noted: ' . $e->getMessage();
            }
            $said[] = 'his journals of what stays and of restores that did not finish kept (so that a later let-go and the plugin\'s remove still know '
                . 'what stays; «Put back» works only while everything such a journal names is still there): ' . $names($keep)
                . '; his other journals and records deleted (' . ($gone ? implode(', ', $gone) : 'none there') . ')';
        } else {
            $said[] = 'his journals and records deleted (' . ($gone ? implode(', ', $gone) : 'none there') . ')';
        }
        $changed = true;
    }
    if ($changed || empty($o['quiet'])) {
        $log('Let go: restore — his set-aside places ' . implode('; ', $said));
    }
    return $release();
}

/**
 * `php agent.php job remove-leftovers` (the .plg's remove, while the plugin's scripts and the data folder are still there):
 * the leftovers of Jack Streamer's and Ms. Moverelli's shares swept, the office's holds released, the storerooms and
 * set-aside folders deleted. Lines: «removed <why> <path>», «unclear <path>», «hidden <path>» (deleted), «hidden-left
 * <path>», «hidden-unclear <path>» (maybe not the office's: stays), «hold-left <snapshot>» (a hold that couldn't be
 * released), «target <path>» (2.0.0: a backup target's Kopia connection, its kept password or its cache in the Kopia container's
 * folders — deleted, targetKopiaRemoveOffice()), «target-left <path>», «target-unlooked» (targets are set up, Kopia's config folder
 * wasn't found), then «summary removed=<n> unsure=<n> cut=<0|1> moving=<0|1> released=<n> hidden=<n>». $o: each part's (the
 * tests': leftovers, holds, hidden, targets — callables standing in for them).
 */
function officeRemoveLeftoversJob(array $o = []): int
{
    // a move going on (Unraid's own mover: the remove refuses only while one of the office's runs goes): no sweep, said
    $r = ($o['leftovers'] ?? fn () => officeLeftoversMoving() ? ['removed' => [], 'unsure' => 0, 'unclear' => [], 'cut' => false, 'moving' => true]
                                                               : officeRemoveLeftovers(officeLeftoverShares()))();
    $h = ($o['holds'] ?? fn () => officeReleaseHolds())();
    $x = ($o['hidden'] ?? fn () => officeRemoveHidden())();     // after the holds: a held snapshot keeps its dataset
    // 2.0.0: the Kopia connections the office made for its backup targets (config, kept password, cache) - never a disk's data
    $k = ($o['targets'] ?? fn () => targetKopiaRemoveOffice())();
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
    foreach ($k['gone'] as $p) {
        echo "target $p\n";
    }
    foreach ($k['left'] as $p) {
        echo "target-left $p\n";
    }
    if (!$k['looked'] && backupReadTargets()) {
        echo "target-unlooked\n";          // targets are set up and Kopia's config folder couldn't be found (Docker off, no container)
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
