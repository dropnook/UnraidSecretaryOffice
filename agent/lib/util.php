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
    $GLOBALS['desks'][$id] = $definition + ['actions' => [], 'start' => null, 'tick' => null, 'checks' => null, 'fit' => null, 'metrics' => null, 'cron' => null, 'letgo' => null];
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

/*
 * What runAll() keeps of one command's stdout and of its stderr at most (2026-11-19: nothing capped it — a command whose
 * output the server's content decides could take the agent past PHP's 256 MB). Past it the command is stopped, the output
 * cut there and the exit is RUN_CUT_EXIT: never 0, so a cut list is never taken for a whole one. A caller that really
 * needs more says so ($max).
 */
const RUN_OUT_MAX  = 32 << 20;
const RUN_CUT_EXIT = 125;

/**
 * Starts all commands at once (no shell involved) and waits for all of them. $more: asked each time the limit is reached -
 * the seconds to wait on (a disk that still writes: targetDiskMoves()), 0 = now it is over.
 *
 * @param array<int|string, list<string>> $commands
 * @return array<int|string, array{0:int, 1:string, 2:string}>  exit code, stdout, stderr
 */
function runAll(array $commands, int $timeout = 120, int $max = RUN_OUT_MAX, ?callable $more = null): array
{
    runApartBeat($timeout + 15);
    $env = ['PATH' => '/usr/local/sbin:/usr/sbin:/sbin:/usr/local/bin:/usr/bin:/bin', 'LC_ALL' => 'C', 'HOME' => '/root'];
    $running = [];
    $results = [];
    runLeftSweep();
    foreach ($commands as $key => $command) {
        $pipes = [];
        $process = @proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, '/', $env);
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
        $late = hrtime(true) > $deadline;                    // one look a round: what $more was not asked about is never ended in it
        if ($late && $more !== null && ($on = (int) $more()) > 0) {
            $late = false;
            $deadline = hrtime(true) + $on * 1e9;
            runApartBeat($on + 15);
        }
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
            $killed = !$done && !$cut && $late;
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
            if (($killed || ($cut && !$done)) && !runDied($running[$key]['process'])) {
                // killed, and still there: it waits in the kernel where no signal reaches it (a USB bridge that stalls, a dead
                // NFS server). proc_close() would wait with it - for as long as that lasts. Left behind.
                $running[$key][2] .= "\n" . RUN_LEFT_SAID;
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

/** What runAll() adds to the stderr of a command it left behind (its exit: 124, as of any ended by the limit) */
const RUN_LEFT_SAID = 'not ended by SIGKILL - left behind';

/** Was this command left behind - still there, waiting in the kernel? @param array{0:int, 1:string, 2:string} $r one of runAll()'s answers */
function runWasLeft(array $r): bool
{
    return $r[0] === 124 && str_ends_with($r[2], RUN_LEFT_SAID);
}

/** How long a command that got SIGKILL has to be gone before it is left behind (s) - a killed process ends in milliseconds */
const RUN_DIE_WAIT = 2.0;

/**
 * Did the killed command end within RUN_DIE_WAIT? (the monotonic clock; looked at every 20 ms, never a blocking wait)
 *
 * @param resource $process
 */
function runDied($process): bool
{
    $until = hrtime(true) + RUN_DIE_WAIT * 1e9;
    do {
        if (empty(proc_get_status($process)['running'])) {
            return true;
        }
        usleep(20000);
    } while (hrtime(true) < $until);
    return false;
}

/*
 * Work done apart (release 2.0.0, piece 5): PHP's own reads and writes of a disk - a folder listed, a marker read or
 * written, a disk's first bytes - have no limit, and a process that waits in the kernel for a stalled USB bridge can't even
 * be ended by itself. So such work is done in a child (a fork: the same code, the same data), and the one who needs it
 * waits with a limit: it ends the child, and one that SIGKILL does not end is left behind (runApartLeft) like a command.
 * Whoever works longer says so while it works (runApartBeat(): every command of runAll() does, with its own limit).
 * $GLOBALS['runApartClose']: handles the child gives up at once - a lock it would go on holding when left behind.
 */

/** Work done apart was given up at its limit. `pid`: the child left behind - null: it ended */
final class ApartLost extends RuntimeException
{
    public function __construct(public readonly ?int $pid)
    {
        parent::__construct($pid === null ? 'gave no answer' : "no answer within its limit - left behind (process $pid)");
    }
}

/** In work done apart: another $seconds from now are fine. Anywhere else: nothing */
function runApartBeat(int $seconds): void
{
    $h = $GLOBALS['runApartOut'] ?? null;
    if (is_resource($h)) {
        @fwrite($h, 'b' . pack('N', 4) . pack('N', max(1, $seconds)));
    }
}

/**
 * Runs $f apart and answers what it answers (plain values; a Problem it throws is thrown here). Over its limit - $wait
 * seconds, or what it said last (runApartBeat()) -: ended, ApartLost. $each: asked while waiting, with the child's pid.
 * Inside such work already, or on a PHP without pcntl: $f() itself.
 */
function runApart(callable $f, int $wait = 60, ?callable $each = null): mixed
{
    if (isset($GLOBALS['runApartOut']) || !function_exists('pcntl_fork')) {
        return $f();
    }
    runLeftSweep();
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
    $pid = $pair === false ? -1 : pcntl_fork();
    if ($pair === false || $pid === -1) {
        throw new ApartLost(null);
    }
    if ($pid === 0) {
        fclose($pair[0]);
        foreach ($GLOBALS['runApartClose'] ?? [] as $h) {
            is_resource($h) && fclose($h);
        }
        $GLOBALS['runApartOut'] = $pair[1];
        $GLOBALS['runLeft'] = $GLOBALS['runApartLeft'] = [];
        try {
            $r = ['ok' => $f()];
        } catch (Problem $p) {
            $r = ['problem' => [$p->key, $p->params]];
        } catch (Throwable $e) {
            $r = ['error' => $e->getMessage()];
        }
        $r = serialize($r);
        stream_set_blocking($pair[1], true);
        for ($r = 'r' . pack('N', strlen($r)) . $r; $r !== '' && ($n = @fwrite($pair[1], $r)); $r = substr($r, $n)) {
        }
        posix_kill(getmypid(), 9);              // no destructor, no shutdown function, no buffer of the parent's written twice
        exit(1);
    }
    fclose($pair[1]);
    stream_set_blocking($pair[0], false);
    $buf = '';
    $answer = null;
    $deadline = hrtime(true) + $wait * 1e9;
    while ($answer === null && hrtime(true) < $deadline) {
        $read = [$pair[0]];
        $w = $e = null;
        @stream_select($read, $w, $e, 0, 200000);
        $chunk = fread($pair[0], 65536);
        $buf .= (string) $chunk;
        while (strlen($buf) >= 5 && strlen($buf) >= 5 + ($len = unpack('N', substr($buf, 1, 4))[1])) {
            $body = substr($buf, 5, $len);
            if ($buf[0] === 'r') {
                $answer = @unserialize($body, ['allowed_classes' => false]);
                $answer = is_array($answer) ? $answer : [];
                break;
            }
            $deadline = hrtime(true) + unpack('N', $body)[1] * 1e9;
            $buf = substr($buf, 5 + $len);
        }
        if ($answer === null && ($chunk === '' || $chunk === false) && feof($pair[0])) {
            break;                                                  // ended without a word
        }
        $each !== null && $each($pid);
    }
    fclose($pair[0]);
    @posix_kill($pid, 9);
    for ($until = hrtime(true) + RUN_DIE_WAIT * 1e9; pcntl_waitpid($pid, $st, WNOHANG) === 0;) {
        if (hrtime(true) > $until) {
            $GLOBALS['runApartLeft'][] = $pid;
            break;
        }
        usleep(5000);
    }
    if ($answer === null || $answer === []) {
        throw new ApartLost(in_array($pid, $GLOBALS['runApartLeft'] ?? [], true) ? $pid : null);
    }
    if (isset($answer['problem'])) {
        throw new Problem($answer['problem'][0], $answer['problem'][1]);
    }
    if (isset($answer['error'])) {
        throw new RuntimeException($answer['error']);
    }
    return $answer['ok'] ?? null;
}

/** The commands left behind (runAll()) and the work left behind (runApart()): those that ended meanwhile are let go of - a look each, never a wait; at most 64 kept */
function runLeftSweep(): void
{
    foreach ($GLOBALS['runApartLeft'] ?? [] as $i => $pid) {
        if (pcntl_waitpid($pid, $st, WNOHANG) !== 0) {
            unset($GLOBALS['runApartLeft'][$i]);
        }
    }
    foreach ($GLOBALS['runLeft'] ?? [] as $i => $process) {
        if (empty(proc_get_status($process)['running'])) {
            proc_close($process);
            unset($GLOBALS['runLeft'][$i]);
        }
    }
    if (count($GLOBALS['runLeft'] ?? []) > 64) {
        $GLOBALS['runLeft'] = array_slice($GLOBALS['runLeft'], -64);        // PHP lets go of a handle without waiting
    }
}

/** @return array{0:int, 1:string, 2:string} */
function run(array $command, int $timeout = 120, int $max = RUN_OUT_MAX, ?callable $more = null): array
{
    return runAll([$command], $timeout, $max, $more)[0];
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

/**
 * One word for a shell: the same bytes in single quotes. Never escapeshellarg(): under the C locale - the agent's - it drops
 * every byte that isn't ASCII without a word («Büro» becomes «Bro», another share's name). A NUL can't be in a shell's word.
 */
function shellQuote(string $word): string
{
    if (str_contains($word, "\0")) {
        throw new Problem('command_failed', ['detail' => 'a NUL in a command']);
    }
    return "'" . str_replace("'", "'\\''", $word) . "'";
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
