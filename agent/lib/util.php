<?php
declare(strict_types=1);

/*
 * Shared helpers for the agent and all desks: running commands without a
 * shell, writing files atomically, logging, reading Unraid's config format.
 */

/**
 * An expected failure that the web UI shows to the user. $key is looked up in
 * the language files (errors.<key>), $params fill its {placeholders}.
 */
final class Problem extends RuntimeException
{
    public function __construct(public readonly string $key, public readonly array $params = [])
    {
        parent::__construct($key . ($params ? ' ' . json_encode($params, JSON_UNESCAPED_SLASHES) : ''));
    }

    public function toArray(): array
    {
        return ['key' => $this->key, 'params' => $this->params];
    }
}

// ===================================================================== desks

/**
 * A desk registers what it can do:
 *   actions  name => fn(array $request): array   reachable as "<desk>.<name>"
 *   start    fn(): void                           once, when the agent is ready
 *   tick     fn(): void                           every loop (~150 ms), keep it cheap
 *   checks   fn(): list<array>                    what it needs from the server, see
 *                                                 finding() in lib/house.php — the
 *                                                 caretaker collects them
 *   metrics  fn(): list<array>                    its numbers for Prometheus, once a
 *                                                 minute from the agent's loop (from state
 *                                                 files only) — see lib/metrics.php
 *   ram_jobs name => fn(array $args): int         jobs that run WITHOUT the data folder, whatever the
 *                                                 array does (`php agent.php ramjob <name>`,
 *                                                 lib/ramjob.php): RAM and flash only
 *   night    fn(): bool                           what it does while the array isn't started, from the night
 *                                                 shift's loop (every second: keep it cheap, pace itself) —
 *                                                 RAM and flash only, NEVER anything under /mnt; true:
 *                                                 «keep the night shift on for me»
 *   cron     fn(): array<string, list<string>>    the cron files it writes itself into the
 *                                                 plugin's flash folder (beside the schedules'
 *                                                 file), each with exactly its job lines: the
 *                                                 night watchman knows them as the office's own
 */
function desk(string $id, array $definition): void
{
    $GLOBALS['desks'][$id] = $definition + ['actions' => [], 'start' => null, 'tick' => null, 'checks' => null, 'fit' => null, 'metrics' => null, 'cron' => null];
}

function desks(): array
{
    return $GLOBALS['desks'] ?? [];
}

/** State file of a desk in the data folder: data/<desk>.json */
function deskFile(string $desk): string
{
    return DATA_DIR . "/$desk.json";
}

/**
 * A path in the data folder as the user set it (DATA_DIR_USER, usually /mnt/user/…) — the same whether the agent
 * reaches the folder on its pool (DATA_DIR, an exclusive share) or through shfs: for names made from a path that
 * must not change with that (the night watchman's locks and counters in RAM) and for what the user reads.
 */
function dataPathUser(string $path): string
{
    return DATA_DIR !== DATA_DIR_USER && under($path, DATA_DIR) ? DATA_DIR_USER . substr($path, strlen(DATA_DIR)) : $path;
}

function readJson(string $file): ?array
{
    $data = json_decode((string) @file_get_contents($file), true);
    return is_array($data) ? $data : null;
}

// ===================================================================== request fields

function textField(array $request, string $field): string
{
    $value = $request[$field] ?? null;
    if (!is_string($value) || $value === '' || strlen($value) > 1000) {
        throw new Problem('missing_field', ['field' => $field]);
    }
    return $value;
}

/**
 * An optional text of a request: absent or null → $default, a string (≤ 1000 bytes) as it is — anything else (an array,
 * a number) is refused (bad_request), never cast: `(string)` of an array is «Array» and a warning (QA 2026-10-08,
 * findings 6 and 14).
 */
function optText(array $request, string $field, string $default = ''): string
{
    $value = $request[$field] ?? null;
    if ($value === null) {
        return $default;
    }
    if (!is_string($value) || strlen($value) > 1000) {
        throw new Problem('bad_request');
    }
    return $value;
}

/**
 * A switch a setting is set by (`enabled`, `recursive` …): true or false, said — a missing key or anything else is
 * refused (bad_request), never read as «off» (QA 2026-10-08, finding 5).
 */
function boolField(array $request, string $field): bool
{
    $value = $request[$field] ?? null;
    if (!is_bool($value)) {
        throw new Problem('bad_request');
    }
    return $value;
}

/**
 * An optional switch of a request (`wake`, `force`, `volumes` …): absent or null → $default, true or false as said —
 * anything else (the string "false", 1, an array) is refused (bad_request), never read as on or off (review 1.81.0 N9:
 * `!empty($r['wake'])` would wake disks on "false", `!empty($r['volumes'])` purge volumes).
 */
function optBool(array $request, string $field, bool $default = false): bool
{
    $value = $request[$field] ?? null;
    if ($value === null) {
        return $default;
    }
    if (!is_bool($value)) {
        throw new Problem('bad_request');
    }
    return $value;
}

/**
 * An optional whole number of a request (`lines`, `offset`): absent or null → $default, an int ≥ $min as it is — a
 * string, a float or an array is refused (bad_request), never cast (review 1.81.0 N9: `(int) ($r['lines'] ?? 500)`).
 */
function optInt(array $request, string $field, ?int $default, int $min = 0): ?int
{
    $value = $request[$field] ?? null;
    if ($value === null) {
        return $default;
    }
    if (!is_int($value) || $value < $min) {
        throw new Problem('bad_request');
    }
    return $value;
}

/**
 * A schedule from a request (`cron`): a cron line, or «off» said explicitly — null, false or "" (QA 2026-10-08,
 * finding 5: `{}` or `{"cron":[1]}` switched the nightly backup off). A missing key or anything else: bad_request.
 * The line itself is checked where it is set (officeJobSetSchedule(): bad_cron).
 */
function cronField(array $request, string $field = 'cron'): ?string
{
    if (!array_key_exists($field, $request)) {
        throw new Problem('bad_request');
    }
    $value = $request[$field];
    if ($value === null || $value === false || (is_string($value) && trim($value) === '')) {
        return null;
    }
    if (!is_string($value) || strlen($value) > 200) {
        throw new Problem('bad_request');
    }
    return trim($value);
}

/** @return list<string> */
function idList(array $request, string $field): array
{
    $value = $request[$field] ?? null;
    if (!is_array($value) || !$value || count($value) > 10000) {
        throw new Problem('no_selection');
    }
    $ids = [];
    foreach ($value as $id) {
        if (!is_string($id) || $id === '' || strlen($id) > 1000) {
            throw new Problem('invalid_selection');
        }
        $ids[$id] = true;
    }
    return array_keys($ids);
}

// ===================================================================== commands

function bin(string $name): ?string
{
    static $cache = [];
    if (!array_key_exists($name, $cache)) {
        $cache[$name] = null;
        foreach (['/usr/local/sbin', '/usr/sbin', '/sbin', '/usr/local/bin', '/usr/bin', '/bin'] as $dir) {
            if (is_executable("$dir/$name")) {
                $cache[$name] = "$dir/$name";
                break;
            }
        }
    }
    return $cache[$name];
}

// ===================================================================== the fence: pools the office ignores

/*
 * «Pools the office ignores» (2.0.0, the USB disk as a backup target in unencrypted mode): ONE rule, the engine's
 * ub_pools_ignored (backup/lib/common.sh) word for word -
 *   - every pool named uso-<8 hex> (a USB target's pool, whether targets.ini names it or not: a disk of another server's
 *     office, one taken out of the list, one whose run was interrupted) and
 *   - the pools Mr. Restori imported read-only to restore from (one name a line in RUN_DIR/pools-ignored, written by
 *     whoever imports, taken out after the export).
 * No desk lists, measures, snapshots, prunes or watches such a pool: it is a backup target, not the server's storage, and
 * its disk may be pulled at any moment. A pulled disk leaves the pool imported with nothing behind it - whatever then
 * needs a transaction on it (zfs snapshot/destroy/set, zpool clear/export, sync) waits in the kernel, uninterruptible, until
 * the disk is back (measured on Unraid 7.4.1 / OpenZFS 2.4.4, docs/DEVELOPMENT.md «The fence»). So the fence is not a filter
 * over what ZFS answers:
 *   - a zfs/zpool command that names such a pool is not started (officeZfsFenced(): it fails at once),
 *   - a listing without a name (zfs list, zfs get, zpool list|status|get|iostat) is started with the names of the other
 *     pools - ZFS is never asked about the fenced one,
 *   - and what was killed at its limit but cannot die is left behind, never waited for (runAll()).
 * Every command the agent starts goes through officeZfsFenced(): run()/runAll() do it themselves, each proc_open() of a
 * command that is not a constant names it (testZfsFence counts them). A server without such a pool: nothing changes, the
 * command is started exactly as written. The one way through is officePoolOpen() - the USB target's own steps and the
 * read-only import, in a job of their own, never in the agent's round.
 */
const OFFICE_POOL_USB = '/^uso-[0-9a-f]{8}$/D';

/** Where the kernel lists the imported pools - a folder each, read without asking ZFS anything (tests: OFFICE_ZFS_KSTAT) */
function officeZfsKstat(): string
{
    $dir = getenv('OFFICE_ZFS_KSTAT');
    return rtrim(is_string($dir) && $dir !== '' ? $dir : '/proc/spl/kstat/zfs', '/');
}

/** @return list<string> the pools imported right now, by name - from the kernel's list, never a zpool call */
function officePoolsImported(): array
{
    $dir = officeZfsKstat();
    $pools = [];
    foreach (@scandir($dir) ?: [] as $name) {
        if ($name !== '.' && $name !== '..' && is_dir("$dir/$name")) {
            $pools[] = (string) $name;
        }
    }
    sort($pools, SORT_STRING);          // one order on both sides (the engine: LC_ALL=C)
    return $pools;
}

/** Is this a pool the office ignores (by its name alone, imported or not)? $listed: the read-only imports' names */
function officePoolIgnored(string $pool, ?array $listed = null): bool
{
    return preg_match(OFFICE_POOL_USB, $pool) === 1 || in_array($pool, $listed ?? officePoolsListed(), true);
}

/** @return list<string> Mr. Restori's read-only imports: RUN_DIR/pools-ignored, one pool name a line (a small file in RAM) */
function officePoolsListed(): array
{
    $run = defined('RUN_DIR') ? RUN_DIR : (function_exists('officeRunDir') ? officeRunDir() : null);
    $text = $run !== null ? @file_get_contents("$run/pools-ignored", false, null, 0, 65536) : false;
    $names = [];
    foreach (is_string($text) ? explode("\n", $text) : [] as $line) {
        if (preg_match('/^[A-Za-z][A-Za-z0-9_.:-]{0,254}$/D', $line = trim($line))) {
            $names[] = $line;
        }
    }
    return $names;
}

/** @return list<string> the imported pools the office ignores - empty on every server without a USB target's pool */
function officePoolsIgnored(?array $imported = null): array
{
    $imported ??= officePoolsImported();
    if (!$imported) {
        return [];
    }
    $listed = officePoolsListed();
    return array_values(array_filter($imported, fn ($p) => officePoolIgnored((string) $p, $listed)));
}

/**
 * The fence through, for $work alone: the USB target's own steps on its pool and Mr. Restori's read-only import - in a
 * job of their own (hostLaunch()), never in the agent's round, every command with a limit. testZfsFence knows who calls it.
 */
function officePoolOpen(string $pool, callable $work): mixed
{
    $before = $GLOBALS['officePoolOpen'] ?? [];
    $GLOBALS['officePoolOpen'] = $before + [$pool => true];
    try {
        return $work();
    } finally {
        $GLOBALS['officePoolOpen'] = $before;
    }
}

/**
 * Where the names of a listing without a name go: the index in $args (after the subcommand) to put the pools in, null
 * when the command is no such listing or names something already. $recursive: -r is needed with the names (zfs list/get
 * of everything = each pool with all below it; with -d or -r given, as written).
 */
function officeZfsNameless(string $tool, array $args, ?bool &$recursive = null): ?int
{
    $recursive = false;
    $forms = ['zfs' => ['list' => ['osStd', 0], 'get' => ['ostd', 1]],
              'zpool' => ['list' => ['oT', 0], 'status' => ['cT', 0], 'get' => ['o', 1], 'iostat' => ['T', 0]]];
    $sub = (string) ($args[0] ?? '');
    if (!isset($forms[$tool][$sub])) {
        return null;
    }
    [$valued, $skip] = $forms[$tool][$sub];
    $deep = false;
    $count = count($args);
    for ($i = 1; $i < $count; $i++) {
        $arg = (string) $args[$i];
        if ($arg !== '' && $arg[0] === '-' && strlen($arg) > 1) {
            for ($c = 1, $len = strlen($arg); $c < $len; $c++) {
                $deep = $deep || $arg[$c] === 'r' || $arg[$c] === 'd';
                if (str_contains($valued, $arg[$c])) {
                    $i += $c === $len - 1 ? 1 : 0;         // its value: the rest of this word, else the next one
                    break;
                }
            }
            continue;
        }
        if ($skip > 0) {
            $skip--;                                        // zfs get / zpool get: the properties come first
            continue;
        }
        if ($tool === 'zpool' && ctype_digit($arg)) {
            $recursive = false;
            return $i;                                      // zpool list 5: an interval - the names go before it
        }
        return null;                                        // a name: nothing to add
    }
    $recursive = $tool === 'zfs' && !$deep;
    return $count;
}

/**
 * A command as the agent may start it. Anything but zfs/zpool, and everything on a server without a pool the office
 * ignores: as it is. With such a pool imported: a command naming it becomes one that fails at once (never started on a
 * pool that may hang), a listing without a name gets the other pools' names (none: it answers nothing, exit 0).
 *
 * @param list<string> $command
 * @return list<string>
 */
function officeZfsFenced(array $command): array
{
    $tool = basename((string) ($command[0] ?? ''));
    if ($tool !== 'zfs' && $tool !== 'zpool') {
        return $command;
    }
    $imported = officePoolsImported();
    $ignored = officePoolsIgnored($imported);
    if (!$ignored) {
        return $command;
    }
    $open = $GLOBALS['officePoolOpen'] ?? [];
    $args = array_slice($command, 1);
    foreach ($args as $arg) {
        $pool = (string) preg_replace('~[/@#].*$~s', '', (string) $arg);
        if (in_array($pool, $ignored, true) && !isset($open[$pool])) {
            return [bin('false') ?? 'false'];
        }
    }
    $at = officeZfsNameless($tool, $args, $recursive);
    if ($at === null) {
        return $command;
    }
    $known = array_values(array_diff($imported, array_diff($ignored, array_keys($open))));
    if (!$known) {
        return [bin('true') ?? 'true'];
    }
    array_splice($args, $at, 0, $known);
    if ($recursive) {
        array_splice($args, 1, 0, ['-r']);                  // right after the subcommand: an option, before any operand
    }
    return array_merge([$command[0]], $args);
}

/*
 * What runAll() keeps of one command's stdout and of its stderr at most (2026-11-19: nothing capped it — a command whose
 * output the server's content decides could take the agent past PHP's 256 MB). Past it the command is stopped, the output
 * cut there and the exit is RUN_CUT_EXIT: never 0, so a cut list is never taken for a whole one. A caller that really
 * needs more says so ($max).
 */
const RUN_OUT_MAX  = 32 << 20;
const RUN_CUT_EXIT = 125;

/**
 * Starts all commands at once (no shell involved) and waits for all of them.
 *
 * @param array<int|string, list<string>> $commands
 * @return array<int|string, array{0:int, 1:string, 2:string}>  exit code, stdout, stderr
 */
function runAll(array $commands, int $timeout = 120, int $max = RUN_OUT_MAX): array
{
    $env = ['PATH' => '/usr/local/sbin:/usr/sbin:/sbin:/usr/local/bin:/usr/bin:/bin', 'LC_ALL' => 'C', 'HOME' => '/root'];
    $running = [];
    $results = [];
    runLeftSweep();
    foreach ($commands as $key => $command) {
        $pipes = [];
        $process = @proc_open(officeZfsFenced($command), [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, '/', $env);
        if (!is_resource($process)) {
            $results[$key] = [127, '', 'could not start ' . ($command[0] ?? '?')];
            continue;
        }
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $running[$key] = ['process' => $process, 'pipes' => $pipes, 1 => '', 2 => ''];
    }

    // the monotonic clock: a clock step (NTP at boot, a scenario's clock put back) never ends a command early or late —
    // the wall clock once killed the Night Watchman's Kopia count mid-list when the clock came back 40 days (1.81.0)
    $deadline = hrtime(true) + $timeout * 1e9;
    while ($running) {
        $read = [];
        foreach ($running as $r) {
            foreach ([1, 2] as $fd) {
                if (!feof($r['pipes'][$fd])) {
                    $read[] = $r['pipes'][$fd];
                }
            }
        }
        unset($r);              // else it holds the last command's buffers: every append below copied them whole (quadratic)
        if ($read) {
            $w = $e = null;
            @stream_select($read, $w, $e, 0, 200000);
        }
        foreach (array_keys($running) as $key) {
            foreach ([1, 2] as $fd) {
                if (!feof($running[$key]['pipes'][$fd])) {
                    $chunk = fread($running[$key]['pipes'][$fd], 65536);
                    if ($chunk !== false) {
                        $running[$key][$fd] .= $chunk;
                    }
                }
            }
            $cut = strlen($running[$key][1]) > $max || strlen($running[$key][2]) > $max;
            $done = feof($running[$key]['pipes'][1]) && feof($running[$key]['pipes'][2]);
            $killed = !$done && !$cut && hrtime(true) > $deadline;
            if (!$done && !$killed && !$cut) {
                continue;
            }
            if ($killed || ($cut && !$done)) {
                proc_terminate($running[$key]['process'], 9);
            }
            if ($killed) {
                $running[$key][2] .= "\naborted after {$timeout} s";
            }
            if ($cut) {
                $running[$key][1] = substr($running[$key][1], 0, $max);
                $running[$key][2] = substr($running[$key][2], 0, $max) . sprintf("\noutput cut at %d MB", intdiv($max, 1 << 20));
            }
            fclose($running[$key]['pipes'][1]);
            fclose($running[$key]['pipes'][2]);
            if (($killed || $cut) && !runDied($running[$key]['process'])) {
                // killed, and still there: it waits in the kernel where no signal reaches it (a pool whose disk was
                // pulled, a dead NFS server). proc_close() would wait with it - for as long as that lasts. Left behind.
                $running[$key][2] .= "\nnot ended by SIGKILL - left behind";
                $GLOBALS['runLeft'][] = $running[$key]['process'];
                $code = 124;
            } else {
                $code = proc_close($running[$key]['process']);
            }
            $results[$key] = [$cut ? RUN_CUT_EXIT : ($killed ? 124 : $code), $running[$key][1], $running[$key][2]];
            unset($running[$key]);
        }
    }
    return $results;
}

/** How long a command that got SIGKILL has to be gone before it is left behind (s) - a killed process ends in milliseconds */
const RUN_DIE_WAIT = 2.0;

/** Did the killed command end within RUN_DIE_WAIT? (the monotonic clock; looked at every 20 ms, never a blocking wait) */
function runDied($process): bool
{
    $until = hrtime(true) + RUN_DIE_WAIT * 1e9;
    do {
        $st = @proc_get_status($process);
        if (!is_array($st) || empty($st['running'])) {
            return true;
        }
        usleep(20000);
    } while (hrtime(true) < $until);
    return false;
}

/** The commands left behind (runAll()): those that ended meanwhile are let go of - a look each, never a wait; at most 64 kept */
function runLeftSweep(): void
{
    foreach ($GLOBALS['runLeft'] ?? [] as $i => $process) {
        $st = @proc_get_status($process);
        if (!is_array($st) || empty($st['running'])) {
            @proc_close($process);
            unset($GLOBALS['runLeft'][$i]);
        }
    }
    if (count($GLOBALS['runLeft'] ?? []) > 64) {
        $GLOBALS['runLeft'] = array_slice($GLOBALS['runLeft'], -64);        // PHP lets go of a handle without waiting
    }
}

/** @return array{0:int, 1:string, 2:string} */
function run(array $command, int $timeout = 120, int $max = RUN_OUT_MAX): array
{
    return runAll([$command], $timeout, $max)[0];
}

/** @return list<list<string>> tab-separated lines */
function rows(string $text): array
{
    $rows = [];
    foreach (explode("\n", $text) as $line) {
        if ($line !== '') {
            $rows[] = explode("\t", $line);
        }
    }
    return $rows;
}

function num(string $value): int
{
    return ctype_digit($value) ? (int) $value : 0;
}

function hostname(): string
{
    return trim((string) @file_get_contents('/proc/sys/kernel/hostname')) ?: (gethostname() ?: 'Unraid');
}

function under(string $path, string $root): bool
{
    $root = rtrim($root, '/');
    return $path === $root || str_starts_with($path, "$root/");
}

const OFFICE_SHARES_INI = '/var/local/emhttp/shares.ini';      // emhttpd's user shares (RAM): the ones that exist
const OFFICE_VAR_INI    = '/var/local/emhttp/var.ini';

/** Can Unraid tell which user shares exist? Only while the array runs (stopped: no shares.ini to trust, no /mnt/user) */
function officeSharesKnown(string $var = OFFICE_VAR_INI): bool
{
    return (readCfg($var)['fsState'] ?? '') === 'Started';
}

/**
 * Does this user share exist? (2026-10-12, helmi1987's finding: a share removed by hand leaves its
 * /boot/config/shares/<name>.cfg behind — a stale .cfg is no share.) shares.ini first (emhttpd's list, RAM), else
 * /mnt/user/<name> is a folder (or Unraid's link of an exclusive share) — only through the FUSE path, never /mnt/disk*.
 * While Unraid can't tell (the array isn't started) true: a share is never called gone on a stopped array.
 */
function officeShareExists(string $name, string $ini = OFFICE_SHARES_INI, string $mnt = '/mnt', string $var = OFFICE_VAR_INI): bool
{
    if ($name === '' || $name === '.' || $name === '..' || str_contains($name, '/') || str_contains($name, "\0")) {
        return false;
    }
    if (!officeSharesKnown($var) || array_key_exists($name, readCfg($ini, true))) {
        return true;
    }
    return is_dir("$mnt/user/$name");
}

/*
 * The office's hidden places (issue #7): Ms. Dustdevil's storeroom and Mr. Restori's set-aside folder start with «.»
 * (hidden in shares, on SMB and NFS). Before, they started with «_»: the old names are read everywhere for good
 * (listing, sizes, put back, empty, excludes) and never written; Ms. Dustdevil moves an old folder over once per place
 * (clTrashMigrate()). Datasets she put away are named <storeroom>-<stamp>-<name> — with either name.
 */
const OFFICE_STOREROOM     = '.UnraidSecretaryOffice-trash';
const OFFICE_STOREROOM_OLD = '_UnraidSecretaryOffice-trash';
const OFFICE_ASIDE         = '.UnraidSecretaryOffice-restore';
const OFFICE_ASIDE_OLD     = '_UnraidSecretaryOffice-restore';

/** A storeroom's name, or a dataset put away next to one (<storeroom>-<stamp>-<name>) — new or old name */
function storeroomName(string $name): bool
{
    return str_starts_with($name, OFFICE_STOREROOM) || str_starts_with($name, OFFICE_STOREROOM_OLD);
}

/** Does a path or dataset name lie in (or name) a storeroom — a part of it starting with either name? */
function storeroomIn(string $path): bool
{
    return (bool) preg_match('#(?:^|/)[._]UnraidSecretaryOffice-trash#', $path);
}

/**
 * Where a path an older record names lies now: under its old name (storeroom or set-aside folder) only while it is
 * still there (its move failed or isn't done yet); else under the new name — where it was moved, and where to write
 * (never under the old name again). Paths without an old name as they are.
 */
function officeHiddenNow(string $path): string
{
    if (!preg_match('#^(.*?/)(' . preg_quote(OFFICE_STOREROOM_OLD, '#') . '|' . preg_quote(OFFICE_ASIDE_OLD, '#') . ')(?=/|$)(.*)$#sD', $path, $m)) {
        return $path;
    }
    clearstatcache(true, $path);
    if (file_exists($path) || is_link($path)) {
        return $path;
    }
    return $m[1] . ($m[2] === OFFICE_STOREROOM_OLD ? OFFICE_STOREROOM : OFFICE_ASIDE) . $m[3];
}

// ===================================================================== files

function jsonEncode(array $data): string
{
    return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
}

/**
 * Writes via tmp + rename so the web UI never reads half a file. The tmp is a
 * new file of our own (writeNewFile()): a file or link somebody put in the
 * folder beforehand is never written through, rename() replaces a link at
 * $path instead of following it.
 */
function writeAtomic(string $path, string $content, int $mode = 0644, int $uid = FILE_UID, int $gid = FILE_GID): void
{
    $tmp = writeNewFile(dirname($path) . '/.' . basename($path), $content, $mode);
    if ($tmp === null) {
        throw new RuntimeException("cannot write $path");
    }
    @lchown($tmp, $uid);
    @lchgrp($tmp, $gid);
    if (!@rename($tmp, $path)) {
        @unlink($tmp);
        throw new RuntimeException("cannot replace $path");
    }
}

/**
 * Creates "<prefix>.<random>.tmp" exclusively (fopen 'x': fails on anything
 * already there, a link included) with $mode from the start (umask, so no
 * chmod that could follow a link swapped in later), and writes $content.
 * @return string|null the new file, or null
 */
function writeNewFile(string $prefix, string $content, int $mode = 0644): ?string
{
    $old = umask(0777 & ~$mode);
    try {
        for ($i = 0, $f = false; $i < 3 && !$f; $i++) {
            $tmp = $prefix . '.' . bin2hex(random_bytes(6)) . '.tmp';
            $f = @fopen($tmp, 'x');
        }
    } finally {
        umask($old);
    }
    if (!$f) {
        return null;
    }
    $ok = @fwrite($f, $content) === strlen($content);
    $ok = fclose($f) && $ok;
    if ($ok && ($mode & ~0666)) {
        $ok = @chmod($tmp, $mode);      // execute bits (scripts): a new file never gets them from fopen
    }
    if (!$ok) {
        @unlink($tmp);
        return null;
    }
    return $tmp;
}

function logLine(string $text): void
{
    // a job without the data folder (`agent.php ramjob`, lib/ramjob.php): its own log in RAM, which the agent takes into this one
    if (defined('RAM_JOB') && RAM_JOB !== '') {
        ramLogLine($text);
        return;
    }
    // the night shift (the array isn't started) never looks under /mnt, not even for «is the data folder there?»: what a
    // desk has to say meanwhile waits in RAM like a RAM job's lines, the agent takes it into this log when it is back
    if (defined('NIGHT_MODE') && NIGHT_MODE && function_exists('ramLogLine')) {
        ramLogLine($text, 'night');
        return;
    }
    logAppend(date('Y-m-d H:i:s') . '  ' . str_replace(["\r", "\n"], ['', ' | '], trim($text)) . "\n");
}

/** Whole lines into the agent's log as they stand: logLine()'s, and a RAM job's with the times they were written at (ramLogFold()) */
function logAppend(string $lines): void
{
    if (!is_dir(DATA_DIR)) {
        return;
    }
    clearstatcache(true, AGENT_LOG);
    if (is_link(AGENT_LOG)) {
        @unlink(AGENT_LOG);             // appending would write through it into another file
    }
    if (@filesize(AGENT_LOG) > LOG_MAX) {
        @rename(AGENT_LOG, AGENT_LOG . '.1');
    }
    $new = !file_exists(AGENT_LOG);
    @file_put_contents(AGENT_LOG, $lines, FILE_APPEND);
    if ($new) {
        @lchown(AGENT_LOG, FILE_UID);
        @lchgrp(AGENT_LOG, FILE_GID);
    }
}

/**
 * Unraid's config files: key="value" lines, optionally in [sections] or
 * ["quoted sections"]. parse_ini_file() would turn "yes" into "1", so no.
 *
 * @return array<string, string>|array<string, array<string, string>>
 */
function readCfg(string $file, bool $sections = false): array
{
    $result = [];
    $section = null;
    foreach (@file($file, FILE_IGNORE_NEW_LINES) ?: [] as $i => $line) {
        $line = trim($i === 0 && str_starts_with($line, "\xEF\xBB\xBF") ? substr($line, 3) : $line);   // a byte order mark an editor put in front
        if ($line === '' || $line[0] === '#' || $line[0] === ';') {
            continue;
        }
        if ($sections && preg_match('/^\[\s*"?(.*?)"?\s*\]$/', $line, $m)) {
            $section = $m[1];
            $result[$section] ??= [];
            continue;
        }
        if (!preg_match('/^([A-Za-z0-9_.\-]+)\s*=\s*(.*)$/', $line, $m)) {
            continue;
        }
        $value = $m[2];
        if (strlen($value) >= 2 && $value[0] === '"' && str_ends_with($value, '"')) {
            $value = substr($value, 1, -1);
        }
        if ($sections && $section !== null) {
            $result[$section][$m[1]] = $value;
        } elseif (!$sections) {
            $result[$m[1]] = $value;
        }
    }
    return $result;
}
