<?php

declare(strict_types=1);

/**
 * What a new ignore rule leaves out, before it is applied (2.0.4). Found by a user playing it through: «*.txt» on a share of
 * documents left out all but one of 2013 files - the setup said nothing, the run warns only when not one file is left. The
 * dialog before Apply asks here for the rules that are new in the draft: how many files and bytes of the share they take, of
 * what went to the targets so far. Counted on the disks, in an own process with a limit (runApart()), nothing woken, nothing
 * read but names and sizes.
 */

/** How long one look counts at most (s); what it saw until then is said as a part */
const BACKUP_IGNORE_SECONDS = 12;
const BACKUP_IGNORE_UNITS   = 60;

/**
 * @param mixed $units list of {kind: share|app|vm, name, add: the new rules, keep: the ones it has already, folder: an app's or VM's folders}
 * @return array{ok: true, units: list<array{key: string, files: int, bytes: int, hit_files: int, hit_bytes: int, part: bool, asleep: list<string>, unread: list<string>}>}
 */
function backupIgnoreLook(mixed $units, ?string $mnt = null): array
{
    $plan = readJson(BACKUP_DATA_DIR . '/state/setup-plan.json');
    $at = array_column(is_array($plan['shares'] ?? null) ? $plan['shares'] : [], 'locations', 'name');
    if (!is_array($units) || !array_is_list($units) || !$units || count($units) > BACKUP_IGNORE_UNITS || !$at) {
        throw new Problem('bad_request');
    }
    $asleep = sleepingDisks();
    $mnt ??= '/mnt';
    $work = [];
    foreach ($units as $u) {
        $kind = is_array($u) ? textField($u, 'kind') : '';
        $name = is_array($u) ? textField($u, 'name') : '';
        if (!is_array($u) || !in_array($kind, ['share', 'app', 'vm'], true)) {
            throw new Problem('bad_request');
        }
        $add = idList($u, 'add');
        $keep = is_array($u['keep'] ?? null) && $u['keep'] ? idList($u, 'keep') : [];
        // the tops the rules are read from: a share's own, an app's and a VM's «/» with <share>/<folder> below it (its Kopia source)
        $tops = [];
        foreach ($kind === 'share' ? [$name] : idList($u, 'folder') as $path) {
            $share = explode('/', $path)[0];
            if (!isset($at[$share]) || preg_match('#(^|/)\.{0,2}(/|$)|[\x00-\x1f]#', $path)) {
                throw new Problem('bad_request');
            }
            foreach (array_filter(array_map('trim', explode(',', (string) $at[$share]))) as $base) {
                if (preg_match('/^[A-Za-z0-9_.-]+$/D', $base)) {
                    $tops[] = [$base, "$mnt/$base/$path", $kind === 'share' ? '' : $path];
                }
            }
        }
        $work[] = ['key' => "$kind|$name", 'tops' => $tops, 'add' => $add, 'keep' => $keep];
    }
    $until = hrtime(true) + BACKUP_IGNORE_SECONDS * 1_000_000_000;
    $count = fn (): array => array_map(fn (array $w): array => backupIgnoreCount($w, $asleep, $until), $work);
    try {
        return ['ok' => true, 'units' => $mnt === '/mnt' ? runApart($count, BACKUP_IGNORE_SECONDS + 8) : $count()];
    } catch (ApartLost $e) {
        logLine('Backup: what the new ignore rules leave out could not be counted: ' . $e->getMessage());
        throw new Problem('ignore_look_failed');
    }
}

/**
 * One unit counted: `files`/`bytes` what goes to the targets with the rules it has (`keep`), `hit_*` what of it the new ones take
 *
 * @param array{key: string, tops: list<array{0: string, 1: string, 2: string}>, add: list<string>, keep: list<string>} $w
 * @param array<string, bool> $asleep
 */
function backupIgnoreCount(array $w, array $asleep, float|int $until): array
{
    $out = ['key' => $w['key'], 'files' => 0, 'bytes' => 0, 'hit_files' => 0, 'hit_bytes' => 0, 'part' => false, 'asleep' => [], 'unread' => []];
    $read = function (array $rules) use (&$out): array {
        $all = [];
        foreach ($rules as $r) {
            $re = backupIgnoreRule($r);
            if ($re === null) {
                $out['unread'][] = $r;
            } elseif ($re !== []) {
                $all[] = $re;
            }
        }
        return $all;
    };
    $keep = $read($w['keep']);
    $add = $read($w['add']);
    $fits = function (array $rules, string $path, bool $dir): bool {
        foreach ($rules as [$re, $only]) {
            if (($dir || !$only) && preg_match($re, $path)) {
                return true;
            }
        }
        return false;
    };
    $seen = 0;
    foreach ($w['tops'] as [$base, $dir, $rel]) {
        if (baseAsleep($base, $asleep)) {
            $out['asleep'][] = $base;
            continue;
        }
        if (!is_dir($dir) || is_link($dir)) {
            continue;
        }
        $stack = [[$dir, $rel, false]];
        // an app's folder can be left out from above («/appdata/», «/appdata/drop/»)
        for ($up = '', $i = 0, $parts = $rel === '' ? [] : explode('/', $rel); $i < count($parts); $i++) {
            $up .= ($up === '' ? '' : '/') . $parts[$i];
            $stack[0][2] = $stack[0][2] || $fits($add, $up, true);
            if ($fits($keep, $up, true)) {
                $stack = [];
                break;
            }
        }
        while ($stack) {
            [$dir, $rel, $hit] = array_pop($stack);
            foreach (@scandir($dir, SCANDIR_SORT_NONE) ?: [] as $name) {
                if ($name === '.' || $name === '..' || $name === '.zfs') {          // .zfs: a look into it mounts every snapshot
                    continue;
                }
                if (++$seen % 256 === 0 && hrtime(true) > $until) {
                    $out['part'] = true;
                    break 3;
                }
                $st = @lstat("$dir/$name");
                if ($st === false) {
                    continue;
                }
                $path = $rel === '' ? $name : "$rel/$name";
                $isDir = ($st['mode'] & 0170000) === 0040000;
                if ($fits($keep, $path, $isDir)) {
                    continue;
                }
                $on = $hit || $fits($add, $path, $isDir);
                if ($isDir) {
                    $stack[] = ["$dir/$name", $path, $on];
                    continue;
                }
                $size = ($st['mode'] & 0170000) === 0100000 ? $st['size'] : 0;
                $out['files']++;
                $out['bytes'] += $size;
                if ($on) {
                    $out['hit_files']++;
                    $out['hit_bytes'] += $size;
                }
            }
        }
    }
    $out['asleep'] = array_values(array_unique($out['asleep']));
    $out['unread'] = array_values(array_unique($out['unread']));
    return $out;
}

/**
 * A Kopia ignore rule as a pattern for a path below the source's top: [regex, folders only]; [] a rule that fits nothing, null one
 * whose reading isn't certain here (a «!…», a backslash, a class of more than letters - the engine's files_rule() refuses the
 * same). As Kopia reads them: a name without a slash at any depth, one with a slash inside or in front from the top, «**» over folders
 *
 * @return array{0: string, 1: bool}|array{}|null
 */
function backupIgnoreRule(string $rule): ?array
{
    $x = (string) preg_replace('/\*{3,}/', '**', $rule);
    if ($x === '' || $x === '/') {
        return [];
    }
    if ($x[0] === '!' || str_contains($x, '\\') || str_contains($x, '//')) {
        return null;
    }
    $only = str_ends_with($x, '/');
    $x = $only ? substr($x, 0, -1) : $x;
    $top = str_contains($x, '/');
    $x = ltrim($x, '/');
    $re = $top ? '' : '(?:.*/)?';
    while (str_starts_with($x, '**/')) {
        $re = '(?:.*/)?';
        $x = substr($x, 3);
    }
    for ($i = 0, $n = strlen($x); $i < $n;) {
        $rest = substr($x, $i);
        if ($rest === '**') {
            $re .= '.*';
            $i += 2;
        } elseif (str_starts_with($rest, '/**/')) {
            $re .= '/(?:.*/)?';
            $i += 4;
        } elseif (str_starts_with($rest, '/**') && strlen($rest) === 3) {
            $re .= '/.*';
            $i += 3;
        } elseif ($rest[0] === '*') {
            $re .= $i === 0 && str_starts_with($rest, '**') ? '.*' : '[^/]*';
            $i += strspn($rest, '*');
        } elseif ($rest[0] === '?') {
            $re .= '(?:[^/\x80-\xff]|[\xc2-\xf4][\x80-\xbf]*)';
            $i++;
        } elseif ($rest[0] === '[') {
            if (!preg_match('/^\[(?:[A-Za-z0-9](?:-[A-Za-z0-9])?|[ _.,=@+~#%])+-?\]/', $rest, $m)) {
                return null;
            }
            $re .= str_replace('#', '\#', $m[0]);
            $i += strlen($m[0]);
        } else {
            $re .= preg_quote($rest[0], '#');
            $i++;
        }
    }
    return ['#^' . $re . '$#sD', $only];
}
