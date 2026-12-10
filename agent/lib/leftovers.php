<?php
declare(strict_types=1);

/*
 * What an interrupted move of the office's can leave in a share — swept by the .plg's remove (2026-12-10, the owner: «nothing
 * of USO behind»; the files the office moved may stay where they are, a copy or a duplicate of ours may not). Run as
 * `php agent.php job remove-leftovers` while the plugin's scripts and the data folder are still there (the shares come from
 * Jack Streamer's and Ms. Moverelli's settings), after `agent.sh release` (nothing of the office runs any more; the remove
 * refuses while one of their runs goes).
 *
 * What a run that was killed (SIGKILL, a power cut) can leave, and what goes (only a plain file, not changed for
 * LEFTOVER_QUIET s — nobody is writing it):
 *   gather       `.uso-gather-copy` in a folder on an array disk: the gather's copy before it is sure — its original is
 *                deleted only after the copy got its real name, so it is still there (gather/README.md)
 *   partial      `<name>.partial`: Unraid's move binary's (Ms. Moverelli's runs, Jack Streamer's way back) and Smart Mover's
 *                own copy before its rename — only while `<name>` is still a file on another disk or pool of the share
 *                (Smart Mover's office_partial_leftovers(), the same rule)
 *   rsync        `.<name>.XXXXXX` on Jack Streamer's pool: rsync's temporary file of a fill — only while `<name>` is still
 *                on an array disk (its source)
 *   duplicate    a file on Jack Streamer's pool that is also on an array disk under the same path, same size and same mtime
 *                (rsync -a keeps it): a fill killed after the copy and before the source went — the pool's copy goes, the
 *                array's original stays (what his own dropCopy() does)
 * Never a sleeping disk or pool woken: those are left out and named (`asleep`); what could only be decided with one of them
 * awake is counted (`unsure`). Mounts are not crossed, links never followed, `.zfs`, the storerooms and the restore asides
 * never entered. At most LEFTOVER_BUDGET s (`cut`).
 */

const LEFTOVER_GATHER  = '.uso-gather-copy';
const LEFTOVER_QUIET   = 600;
const LEFTOVER_BUDGET  = 120;
const LEFTOVER_SKIP_TOP = ['user', 'user0', 'addons', 'disks', 'remotes', 'rootshare'];   // under /mnt: no disk or pool of its own
const LEFTOVER_SKIP_DIR = '/^(?:\.zfs|[._]UnraidSecretaryOffice-(?:trash|restore).*)$/D';

/**
 * A share's places on the disks and pools: base => path, awake and asleep apart (never looked into while asleep)
 *
 * @param array<string, bool> $asleep  sleepingDisks()
 * @return array{awake: array<string, string>, asleep: list<string>}
 */
function officeLeftoverRoots(string $mnt, string $share, array $asleep): array
{
    $out = ['awake' => [], 'asleep' => []];
    foreach (glob(rtrim($mnt, '/') . '/*', GLOB_ONLYDIR) ?: [] as $base) {
        $name = basename($base);
        $path = "$base/$share";
        if (in_array($name, LEFTOVER_SKIP_TOP, true) || is_link($base)) {
            continue;
        }
        if (baseAsleep($name, $asleep)) {
            $out['asleep'][] = $name;      // not even looked whether the share is there: that would wake it
            continue;
        }
        if (is_dir($path) && !is_link($path)) {
            $out['awake'][$name] = $path;
        }
    }
    return $out;
}

/**
 * The sweep. $shares: share => Jack Streamer's pool for it ('' when not his: only `gather` and `partial` there). $o: mnt,
 * asleep, now, budget (the tests'). {removed: [{path, why}], unsure: n, asleep: [bases], cut: bool}
 *
 * @param array<string, string> $shares
 */
function officeRemoveLeftovers(array $shares, array $o = []): array
{
    $mnt = rtrim((string) ($o['mnt'] ?? '/mnt'), '/');
    $asleep = $o['asleep'] ?? sleepingDisks();
    $now = (int) ($o['now'] ?? time());
    $until = hrtime(true) + (int) ($o['budget'] ?? LEFTOVER_BUDGET) * 1_000_000_000;
    $out = ['removed' => [], 'unsure' => 0, 'asleep' => [], 'cut' => false];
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
        $roots = officeLeftoverRoots($mnt, $share, $asleep);
        $out['asleep'] = array_values(array_unique([...$out['asleep'], ...$roots['asleep']]));
        $arrayAsleep = (bool) preg_grep('/^disk\d+$/D', $roots['asleep']);
        $arrays = array_filter($roots['awake'], fn ($b) => (bool) preg_match('/^disk\d+$/D', (string) $b), ARRAY_FILTER_USE_KEY);
        foreach ($roots['awake'] as $base => $root) {
            $mine = $jackPool !== '' && $base === $jackPool;
            $dirs = new RecursiveCallbackFilterIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
                fn (SplFileInfo $f) => !($f->isDir() && !$f->isLink() && preg_match(LEFTOVER_SKIP_DIR, $f->getFilename())));
            $dev = @stat($root)['dev'] ?? null;
            // the same path as a plain file on another disk or pool of the share (awake ones only)
            $elsewhere = function (string $rel, array $in) use ($plain, $base): ?array {
                foreach ($in as $b => $r) {
                    if ($b !== $base && ($s = $plain("$r/$rel")) !== null) {
                        return $s;
                    }
                }
                return null;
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
                    if ($name === LEFTOVER_GATHER) {
                        $why = 'gather';
                    } elseif (str_ends_with($name, '.partial') && strlen($name) > 8) {
                        if ($elsewhere(substr($rel, 0, -8), $roots['awake']) !== null) {
                            $why = 'partial';
                        } elseif ($roots['asleep']) {
                            $out['unsure']++;
                        }
                    } elseif ($mine && preg_match('/^\.(.+)\.[A-Za-z0-9]{6}$/sD', $name, $m)) {
                        $src = (dirname($rel) === '.' ? '' : dirname($rel) . '/') . $m[1];
                        if ($elsewhere($src, $arrays) !== null) {
                            $why = 'rsync';
                        } elseif ($arrayAsleep) {
                            $out['unsure']++;
                        }
                    } elseif ($mine && $st['nlink'] === 1) {
                        $twin = $elsewhere($rel, $arrays);
                        if ($twin !== null && $twin['size'] === $st['size'] && $twin['mtime'] === $st['mtime']) {
                            $why = 'duplicate';
                        }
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
 * `php agent.php job remove-leftovers` (the .plg's remove): the shares from Jack Streamer's settings (his pool) and Ms.
 * Moverelli's (the shares she moves), swept; a line a leftover removed («removed <why> <path>»), then «summary removed=<n>
 * unsure=<n> cut=<0|1> asleep=<bases>». Nothing set up: only the summary.
 */
function officeRemoveLeftoversJob(): int
{
    $shares = [];
    try {
        if (function_exists('jackReadSettings') && ($s = jackReadSettings()) !== null) {
            $pool = basename(rtrim((string) ($s['cache_path'] ?? ''), '/'));
            foreach (jackMappedShares($s) as $share) {
                $shares[$share] = $pool;
            }
        }
    } catch (Throwable $e) {
        fwrite(STDERR, 'Jack Streamer\'s settings: ' . $e->getMessage() . "\n");
    }
    try {
        if (defined('MOVERELLI_DATA') && ($set = moverelliSettings(MOVERELLI_DATA)) !== null) {
            foreach (moverelliShares($set, moverelliHost()['shares_dir']) as $row) {
                if ($row['mode'] !== 'none') {
                    $shares[$row['share']] ??= '';
                }
            }
        }
    } catch (Throwable $e) {
        fwrite(STDERR, 'Ms. Moverelli\'s settings: ' . $e->getMessage() . "\n");
    }
    $r = officeRemoveLeftovers($shares);
    foreach ($r['removed'] as $x) {
        echo "removed {$x['why']} {$x['path']}\n";
    }
    echo 'summary removed=' . count($r['removed']) . " unsure={$r['unsure']} cut=" . (int) $r['cut'] . ' asleep=' . implode(',', $r['asleep']) . "\n";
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
