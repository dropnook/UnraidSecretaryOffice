<?php
declare(strict_types=1);

/*
 * Jack Streamer «live», the switch without interruption (round 7, the owner's decision 2026-12-03, «Weg 2»): after a live
 * fetch, the descriptor Unraid's user-share process (shfs of /mnt/user) holds on the array copy is moved INSIDE shfs onto
 * the pool copy. gdb does it — never code of ours: gdb attaches to shfs, calls open/lseek/dup2/close there and detaches.
 * The player notices nothing; it works for every player and for Plex's conversions too. Measured by the coordinator on a
 * real server (2026-12-03): 3000 switches under load with 5 readers checking every byte, 0 errors, ~50 ms stall. The one
 * reported shfs crash of another plugin most likely came from a broken path (a shell-built gdb command, O_CREAT: a path
 * «-» silently made an empty file and the player got 0 bytes) — so here: an argument array (no shell), every byte of the
 * path escaped for gdb's string literal, never O_CREAT, and the checks below first.
 *
 * gdb on demand: the setting `live_switch` («Laufende Wiedergabe in Unraid umstellen (lädt gdb)», off by default; round 8:
 * the one switch — `live_gdb` of round 7 is gone).
 *   the packages  JACK_GDB_PKGS: official Slackware packages, unchanged, pinned by SHA-256 — fetched once onto the flash
 *                 (JACK_GDB_FLASH) from OUR copy (round 8, the owner's decision 2026-12-04): assets of this version's
 *                 USO release on GitHub (jackGdbUrl()), never Slackware's mirror. tools/release.sh attaches them — and
 *                 their sources, JACK_GDB_SOURCES (gdb is GPL-3.0-or-later) — to every release; THIRD-PARTY.md says where
 *                 each comes from. gdb itself and the one library Unraid lacks: libpython3.12 (Slackware's gdb is linked
 *                 with Python; without Python's own library folder gdb runs all the same and says so on stderr). Measured
 *                 on Unraid 7.4.0 (Tower, with a plugin's Python 3.11) and 7.4.1 (test4, no Python): every other library is there.
 *   in RAM        unpacked into JACK_GDB_ROOT — never installpkg: nothing of Unraid's own is replaced, nothing lands in
 *                 /usr/bin — at boot (the .plg's `ramjob jack-gdb`, only with the flash's «on» marker), when switched on
 *                 (the job `jack-gdb`, which fetches first), and before a switch when it isn't there (jackGdbReady()).
 *   off           the RAM copy and the marker go; nothing of it runs. The packages stay on the flash (switched on again,
 *                 nothing is fetched); the plugin's remove takes them too, and so does «Remove gdb from the flash» on his
 *                 page while switched off (round 10, jackGdbRemove()).
 *   the room      before a fetch the flash's free space is looked at (round 10): what is missing plus JACK_GDB_FLASH_SPARE,
 *                 else nothing is fetched and the page says how much is free and how much it needs (why `space`).
 *
 * Unraid 7.3.x: gdb 18.1 needs glibc ≥ 2.42 and GLIBCXX_3.4.31. Unraid 7.3.4 (USOPartner, glibc 2.44) runs this very set,
 * measured 2026-12-04: gdb --version 18.1, 300 switches through a share with 5 readers checking every byte, 0 errors
 * (docs/DEVELOPMENT.md). A version whose glibc is older (not verified which 7.3.x that would be) can't run it — gdb
 * --version fails, the page says so, and nothing is switched (the playback reads the array copy to its end).
 */

const JACK_GDB_RELEASES = 'https://github.com/dropnook/UnraidSecretaryOffice/releases/download/';   // + v<version>/<file>
const JACK_GDB_VERSION = '18.1';
// The packages the plugin fetches — one line each, the shape tools/release.sh reads ('from': where release.sh takes it,
// Slackware's tree; the plugin never goes there). 'into': the folder under the RAM root; 'strip': path parts tar drops;
// 'take': the members — nothing else is unpacked.
const JACK_GDB_PKGS = [
    ['file' => 'gdb-18.1-x86_64-1.txz', 'bytes' => 4897492, 'sha256' => '001b34ee5577980520defd2516f6a3881b748262b43309d4b1737a05053e481f', 'from' => 'https://slackware.uk/cumulative/slackware64-current/slackware64/d/gdb-18.1-x86_64-1.txz',
     'into' => '', 'strip' => 0, 'take' => ['usr/bin/gdb', 'usr/share/gdb']],
    ['file' => 'python3-3.12.16-x86_64-1.txz', 'bytes' => 25967096, 'sha256' => '0edd821a23ad15fb6352b10d4cdb81b699bdd01dd0656f4c91321e0af012c1ba', 'from' => 'https://slackware.uk/cumulative/slackware64-current/slackware64/d/python3-3.12.16-x86_64-1.txz',
     'into' => 'lib', 'strip' => 2, 'take' => ['usr/lib64/libpython3.12.so.1.0']],
];
// Their sources, beside them on every release (never fetched by the plugin): the tarballs and Slackware's build scripts
// as Slackware's source tree has them for exactly these builds (BUILD=1). One line each, the same shape.
const JACK_GDB_SOURCES = [
    ['file' => 'gdb-18.1.tar.xz', 'bytes' => 22158720, 'sha256' => 'cd9fc3fe2b47743840e42c1592d3d87f8302eb18639c0b8b4ba0898002e2348f', 'from' => 'https://slackware.uk/slackware/slackware64-current/source/d/gdb/gdb-18.1.tar.xz'],
    ['file' => 'gdb.SlackBuild', 'bytes' => 4586, 'sha256' => 'c7134e325fc34825d669dcf3849319d674f121ab65a27776071ebe7b4a731d15', 'from' => 'https://slackware.uk/slackware/slackware64-current/source/d/gdb/gdb.SlackBuild'],
    ['file' => 'Python-3.12.16.tar.xz', 'bytes' => 20839652, 'sha256' => 'b5796915dc45ff745cfb4e990a7e7c93d6f546328a102ce31448d69ebc37575c', 'from' => 'https://slackware.uk/slackware/slackware64-current/source/d/python3/Python-3.12.16.tar.xz'],
    ['file' => 'python3.SlackBuild', 'bytes' => 6022, 'sha256' => '2896e8f66b6f0bdfaf0600818736fca9f96e36b965ada55361e4fc44f1d2165f', 'from' => 'https://slackware.uk/slackware/slackware64-current/source/d/python3/python3.SlackBuild'],
];
// the flash's folder and the RAM copy — the tests: their own (OFFICE_GDB_DIR), never the server's
define('JACK_GDB_FLASH', getenv('OFFICE_GDB_DIR') ? getenv('OFFICE_GDB_DIR') . '/flash' : '/boot/config/plugins/unraid-secretary-office/gdb');
define('JACK_GDB_ROOT', getenv('OFFICE_GDB_DIR') ? getenv('OFFICE_GDB_DIR') . '/root' : '/usr/local/lib/unraid-secretary-office/gdb');
const JACK_GDB_ON        = 'on';                 // the marker on the flash: switched on (the boot unpacks only with it)
const JACK_GDB_PINS      = '.pins';              // in the RAM root: the SHA-256s it was unpacked from (an update pinning others unpacks anew)
const JACK_GDB_STATUS    = 'jack-gdb.json';      // RAM: the fetch / unpack — {state: fetching|ready|failed, why, version, pid, time}
const JACK_GDB_TIMEOUT   = 10;                   // s for the whole gdb call
const JACK_GDB_FETCH_MAX = 64 << 20;
const JACK_GDB_FLASH_SPARE = 10 << 20;           // kept free on the flash beyond the packages (round 10): Unraid's own writes there

const JACK_SHFS_EXE      = '/usr/libexec/unraid/shfs';
const JACK_SHFS_MOUNT    = '/mnt/user';          // the user shares' shfs — never /mnt/user0's
// open(2) flags (x86_64): what is taken away from the fd's own flags, and what refuses the switch
const JACK_GDB_O_ACCMODE = 03;
const JACK_GDB_O_CREAT   = 0100;
const JACK_GDB_O_EXCL    = 0200;
const JACK_GDB_O_TRUNC   = 01000;
const JACK_GDB_O_APPEND  = 02000;
const JACK_GDB_O_DIRECTORY = 0200000;
const JACK_GDB_O_NOFOLLOW  = 0400000;
const JACK_GDB_O_PATH      = 010000000;
const JACK_GDB_O_TMPFILE   = 020000000;          // __O_TMPFILE (O_TMPFILE is it with O_DIRECTORY)

// ===================================================================== the pieces, pure

/**
 * A path as gdb's C string literal, byte for byte: «\» and «"» escaped, every byte below 0x20 or from 0x7f on as a
 * three-digit octal escape (gdb reads at most three octal digits: a digit after it stays a digit). The quotes included.
 * A NUL would end the string in shfs — jackGdbPathOk() refuses such a path before it ever comes here.
 */
function jackGdbString(string $path): string
{
    $out = '';
    $n = strlen($path);
    for ($i = 0; $i < $n; $i++) {
        $c = $path[$i];
        $b = ord($c);
        $out .= match (true) {
            $c === '\\'           => '\\\\',
            $c === '"'            => '\\"',
            $b < 0x20 || $b >= 0x7f => sprintf('\\%03o', $b),
            default               => $c,
        };
    }
    return '"' . $out . '"';
}

/** A path gdb may be given: absolute, no NUL, no «.» or «..» part, no empty part («//»), no «/» at the end */
function jackGdbPathOk(string $path): bool
{
    if (!str_starts_with($path, '/') || str_contains($path, "\0") || str_ends_with($path, '/')) {
        return false;
    }
    foreach (array_slice(explode('/', $path), 1) as $part) {
        if ($part === '' || $part === '.' || $part === '..') {
            return false;
        }
    }
    return true;
}

/**
 * The flags for the new open, from the fd's own (/proc/<pid>/fdinfo): read only (its access mode taken away), never
 * O_CREAT, O_EXCL, O_TRUNC or O_APPEND, always O_NOFOLLOW (the pool copy's last part is never followed as a link) — the
 * rest as it was (O_LARGEFILE, O_DIRECT, O_CLOEXEC, O_NOATIME …). An fd that isn't a plain file's (O_PATH, O_DIRECTORY,
 * O_TMPFILE): null — refused.
 */
function jackGdbFlags(int $flags): ?int
{
    if ($flags < 0 || ($flags & (JACK_GDB_O_PATH | JACK_GDB_O_DIRECTORY | JACK_GDB_O_TMPFILE)) !== 0) {
        return null;
    }
    return ($flags & ~(JACK_GDB_O_ACCMODE | JACK_GDB_O_CREAT | JACK_GDB_O_EXCL | JACK_GDB_O_TRUNC | JACK_GDB_O_APPEND)) | JACK_GDB_O_NOFOLLOW;
}

/** /proc/<pid>/fdinfo/<fd> as the kernel writes it: {pos, flags (octal there)} — null unless both are in it */
function jackGdbFdinfo(string $text): ?array
{
    if (!preg_match('/^pos:\s+(\d{1,19})$/m', $text, $p) || !preg_match('/^flags:\s+([0-7]{1,12})$/m', $text, $f)) {
        return null;
    }
    return ['pos' => (int) $p[1], 'flags' => (int) octdec($f[1])];
}

/**
 * Every fd of shfs on the array copy, pure. $fds: [{fd, link, nlink, size, pos, flags}] (nlink null: unknown). The link of
 * a file still there is the path; of one already deleted (the fetch moved it — a move unlinks the array copy) the path
 * with « (deleted)» — and then nlink 0: a file still there that only HAS « (deleted)» at the end of its name is not taken
 * for it. @return list<array>
 */
function jackGdbFind(array $fds, string $onArray): array
{
    return array_values(array_filter($fds, fn (array $f): bool => is_int($f['nlink'] ?? null)
        && (($f['link'] === $onArray && $f['nlink'] > 0) || ($f['link'] === "$onArray (deleted)" && $f['nlink'] === 0))));
}

/**
 * Why one fd may not be moved to the pool copy — or null. The pool copy: a path gdb may be given (jackGdbPathOk()), under
 * the pool's mount, no link in any of its parts (realpath gives it back unchanged), a regular file (lstat: never
 * followed), exactly as large as the open array file (fstat through /proc); the fd's flags usable (jackGdbFlags()).
 * $look: lstat (path → ?{mode, size}), real (path → string|false).
 */
function jackGdbRefuse(array $fd, string $pool, string $poolRoot, array $look): ?string
{
    $poolRoot = rtrim($poolRoot, '/');
    if (!jackGdbPathOk($pool) || $poolRoot === '' || !jackGdbPathOk($poolRoot) || !str_starts_with($pool, "$poolRoot/")) {
        return 'path';
    }
    $st = ($look['lstat'])($pool);
    if (!is_array($st)) {
        return 'pool_missing';
    }
    if (($st['mode'] & 0170000) === 0120000 || ($look['real'])($pool) !== $pool) {
        return 'pool_link';
    }
    if (($st['mode'] & 0170000) !== 0100000) {
        return 'pool_not_file';
    }
    if (!is_int($fd['size'] ?? null) || $st['size'] !== $fd['size']) {
        return 'size';
    }
    if (!is_int($fd['flags'] ?? null) || jackGdbFlags($fd['flags']) === null || !is_int($fd['pos'] ?? null) || $fd['pos'] < 0) {
        return 'flags';
    }
    return null;
}

/**
 * gdb's command line — an argument array for proc_open(), never a shell: batch, no init files, nothing auto-loaded, no
 * debuginfod (no network); shfs's own root as sysroot (gdb uses Unraid's libc of shfs), its program, attach; then per fd
 * the new open of the pool copy with the fd's flags (jackGdbFlags()), the same position, dup2 onto the fd, the new one
 * closed — each step only when the one before worked (gdb evaluates «&&» and «?:» lazily: a failed open dup2s nothing),
 * printed so the answer can be read (jackGdbAnswer()); detach. $moves: [{fd, pos, flags (already the new ones), path}].
 *
 * @return list<string>
 */
function jackGdbArgs(string $root, int $pid, array $moves): array
{
    $a = ["$root/usr/bin/gdb", '-batch', '-nx', '-q', "--data-directory=$root/usr/share/gdb",
          '-iex', 'set auto-load off', '-iex', 'set debuginfod enabled off', '-iex', 'set confirm off', '-iex', 'set width 0',
          '-ex', "set sysroot /proc/$pid/root", '-ex', "file /proc/$pid/exe", '-ex', "attach $pid"];
    foreach ($moves as $m) {
        $fd = (int) $m['fd'];
        $pos = (int) $m['pos'];
        array_push($a, '-ex', 'set $n = (int)open(' . jackGdbString((string) $m['path']) . ', ' . (int) $m['flags'] . ')', '-ex', 'p $n',
            '-ex', "p \$n >= 0 && (long)lseek(\$n, $pos, 0) == $pos ? (int)dup2(\$n, $fd) : -2", '-ex', 'p $n >= 0 ? (int)close($n) : -3');
    }
    array_push($a, '-ex', 'detach');
    return $a;
}

/**
 * gdb's answer, pure: its printed values in order («$1 = 22»), three per fd (the new fd, dup2's answer, close's answer).
 * @return list<array{open: int, dup: int, close: int}>  (fewer than asked: gdb stopped before)
 */
function jackGdbAnswer(string $out): array
{
    preg_match_all('/^\$\d+ = (-?\d+)$/m', $out, $m);
    $v = array_map('intval', $m[1]);
    $res = [];
    for ($i = 0; $i + 2 < count($v); $i += 3) {
        $res[] = ['open' => $v[$i], 'dup' => $v[$i + 1], 'close' => $v[$i + 2]];
    }
    return $res;
}

// ===================================================================== the switch

/**
 * Move every fd of shfs (/mnt/user) on the array copy to the pool copy, with gdb. $h: jackGdbHost() (the tests: their own).
 * Answer {result, why?, fds?, moved?, ms?, shfs?}:
 *   nothing    no fd of shfs is on the array copy — nothing to do
 *   refused    why: no_shfs, gdb_missing, gdb_runs_not (gdb doesn't run on this Unraid), path, pool_missing, pool_link, pool_not_file, size, flags — nothing was done
 *   switched   every fd now on the pool copy, shfs alive; ms: how long gdb ran (attached for at most that long)
 *   failed     why: timeout (gdb ended after JACK_GDB_TIMEOUT s), gdb (open/dup2 said no, or gdb said nothing), not_moved
 *              (an fd's link isn't the pool copy afterwards), shfs_gone, mount_gone (/mnt/user doesn't answer); moved: how many are on the pool copy now; shfs:
 *              alive | continued (it was left stopped and got SIGCONT) | gone
 */
function jackGdbSwitch(string $onArray, string $onPool, string $poolRoot, array $h): array
{
    $pid = ($h['shfs'])();
    if ($pid === null) {
        return ['result' => 'refused', 'why' => 'no_shfs'];
    }
    $found = jackGdbFind(($h['fds'])($pid, [$onArray, "$onArray (deleted)"]), $onArray);
    if (!$found) {
        return ['result' => 'nothing'];
    }
    $moves = [];
    foreach ($found as $f) {
        $why = jackGdbRefuse($f, $onPool, $poolRoot, $h);
        if ($why !== null) {
            return ['result' => 'refused', 'why' => $why, 'fds' => count($found)];
        }
        $moves[] = ['fd' => $f['fd'], 'pos' => $f['pos'], 'flags' => jackGdbFlags($f['flags']), 'path' => $onPool];
    }
    $missing = ($h['ready'])();
    if ($missing !== null) {
        return ['result' => 'refused', 'why' => $missing === 'gdb_runs_not' ? 'gdb_runs_not' : 'gdb_missing', 'fds' => count($found)];
    }
    [, $out, , $ms, $timedOut] = ($h['exec'])(jackGdbArgs($h['root'], $pid, $moves), JACK_GDB_TIMEOUT);
    // shfs as it is now: gone, or left stopped (gdb ended while attached — the kernel detaches, a stop may remain): SIGCONT
    $state = ($h['state'])($pid);
    $shfs = 'alive';
    if ($state === null || in_array($state, ['Z', 'X'], true)) {
        $shfs = 'gone';
    } elseif ($state === 'T' || $state === 't') {
        ($h['cont'])($pid);
        $shfs = 'continued';
    }
    $moved = 0;
    foreach ($moves as $m) {
        $moved += ($h['link'])($pid, $m['fd']) === $onPool ? 1 : 0;
    }
    $answer = jackGdbAnswer((string) $out);
    $said = count($answer) === count($moves) && !array_filter($answer, fn (array $a, int $i): bool => $a['open'] < 0 || $a['dup'] !== $moves[$i]['fd'] || $a['close'] !== 0, ARRAY_FILTER_USE_BOTH);
    $base = ['fds' => count($moves), 'moved' => $moved, 'ms' => (int) $ms, 'shfs' => $shfs];
    if ($shfs === 'gone') {
        return ['result' => 'failed', 'why' => 'shfs_gone'] + $base;
    }
    if (!($h['mount'])()) {
        return ['result' => 'failed', 'why' => 'mount_gone'] + $base;       // shfs there, but /mnt/user doesn't answer
    }
    if ($moved === count($moves) && $said && !$timedOut && $shfs === 'alive') {
        return ['result' => 'switched', 'fds' => count($moves), 'ms' => (int) $ms];
    }
    return ['result' => 'failed', 'why' => $timedOut ? 'timeout' : ($said ? 'not_moved' : 'gdb')] + $base;
}

// ===================================================================== the host

/** Runs gdb (an argument array, never a shell) with its library in RAM: [exit, stdout, stderr, ms, timed out]. SIGTERM after $timeout s, SIGKILL 2 s later */
function jackGdbExec(array $argv, int $timeout, string $root = JACK_GDB_ROOT): array
{
    $env = ['PATH' => '/usr/sbin:/usr/bin:/sbin:/bin', 'HOME' => '/root', 'LANG' => 'C', 'LC_ALL' => 'C', 'LD_LIBRARY_PATH' => "$root/lib",
            'PYTHONNOUSERSITE' => '1'];
    $t0 = hrtime(true);
    $pipes = [];
    $p = @proc_open($argv, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, '/', $env);
    if (!is_resource($p)) {
        return [127, '', 'could not start ' . ($argv[0] ?? '?'), 0, false];
    }
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    $buf = [1 => '', 2 => ''];
    $exit = -1;
    $timedOut = false;
    $termAt = null;
    while (true) {
        $read = array_values(array_filter([$pipes[1], $pipes[2]], fn ($s) => !feof($s)));
        if ($read) {
            $w = $e = null;
            @stream_select($read, $w, $e, 0, 20000);
        }
        foreach ([1, 2] as $i) {
            $chunk = !feof($pipes[$i]) ? fread($pipes[$i], 65536) : false;
            if (is_string($chunk) && strlen($buf[$i]) < (1 << 20)) {
                $buf[$i] .= $chunk;
            }
        }
        $st = proc_get_status($p);
        if (!$st['running']) {
            $exit = $st['exitcode'];
            break;
        }
        $now = hrtime(true);
        if ($termAt === null && $now - $t0 > $timeout * 1e9) {
            $timedOut = true;
            $termAt = $now;
            proc_terminate($p, 15);
        } elseif ($termAt !== null && $now - $termAt > 2e9) {
            proc_terminate($p, 9);
        }
        if (!$read) {
            usleep(10000);
        }
    }
    foreach ([1, 2] as $i) {
        $rest = stream_get_contents($pipes[$i]);
        $buf[$i] .= is_string($rest) ? substr($rest, 0, 1 << 20) : '';
        fclose($pipes[$i]);
    }
    proc_close($p);
    return [$exit, $buf[1], $buf[2], (int) round((hrtime(true) - $t0) / 1e6), $timedOut];
}

/** The process state letter of a pid (/proc/<pid>/stat after its last «)»): null when gone */
function jackGdbState(int $pid, string $proc = '/proc'): ?string
{
    $st = @file_get_contents("$proc/$pid/stat", false, null, 0, 1024);
    return is_string($st) && ($r = strrpos($st, ')')) !== false ? (substr(ltrim(substr($st, $r + 1)), 0, 1) ?: null) : null;
}

/**
 * shfs of the user shares: the process whose program is Unraid's shfs and whose mount point is /mnt/user — exactly one,
 * else null. shfs forks short-lived children of itself now and then (seen on Tower under load, 2026-12-03: the same program
 * and command line, its parent shfs): a candidate whose parent is a candidate too is such a child, never the one.
 */
function jackGdbShfs(string $proc = '/proc', string $exe = JACK_SHFS_EXE, string $mount = JACK_SHFS_MOUNT): ?int
{
    $found = [];
    foreach (glob("$proc/[0-9]*/cmdline", GLOB_NOSORT) ?: [] as $c) {
        $d = dirname($c);
        if (@readlink("$d/exe") !== $exe) {
            continue;
        }
        $argv = explode("\0", (string) @file_get_contents($c, false, null, 0, 4096));
        if (($argv[1] ?? '') === $mount) {
            $st = (string) @file_get_contents("$d/stat", false, null, 0, 1024);
            $rest = preg_split('/\s+/', trim(substr($st, (int) strrpos($st, ')') + 1))) ?: [];
            $found[(int) basename($d)] = (int) ($rest[1] ?? 0);
        }
    }
    $own = array_keys(array_filter($found, fn (int $ppid): bool => !isset($found[$ppid])));
    return count($own) === 1 ? $own[0] : null;
}

/**
 * shfs's open files with what the checks need: [{fd, link, nlink, size, pos, flags}] — stat() through /proc follows to
 * the open file, also a deleted one (an fstat: the inode in memory, no disk asked). $want: only these links are looked
 * at closer (the array copy, with and without « (deleted)»); null: every absolute one.
 */
function jackGdbFds(int $pid, string $proc = '/proc', ?array $want = null): array
{
    $out = [];
    foreach (@scandir("$proc/$pid/fd") ?: [] as $n) {
        if (!ctype_digit($n)) {
            continue;
        }
        $link = @readlink("$proc/$pid/fd/$n");
        if (!is_string($link) || !str_starts_with($link, '/') || ($want !== null && !in_array($link, $want, true))) {
            continue;
        }
        clearstatcache();
        $st = @stat("$proc/$pid/fd/$n");
        $info = jackGdbFdinfo((string) @file_get_contents("$proc/$pid/fdinfo/$n", false, null, 0, 4096));
        $out[] = ['fd' => (int) $n, 'link' => $link, 'nlink' => is_array($st) ? (int) $st['nlink'] : null, 'size' => is_array($st) ? (int) $st['size'] : null,
                  'pos' => $info['pos'] ?? null, 'flags' => $info['flags'] ?? null];
    }
    return $out;
}

/** The host's side for jackGdbSwitch(); $o (the tests): proc, root, ready, exec, cont, mount */
function jackGdbHost(array $o = []): array
{
    $proc = $o['proc'] ?? '/proc';
    $root = $o['root'] ?? JACK_GDB_ROOT;
    return [
        'root'  => $root,
        'shfs'  => $o['shfs'] ?? fn (): ?int => jackGdbShfs($proc),
        'fds'   => $o['fds'] ?? fn (int $pid, ?array $want = null): array => jackGdbFds($pid, $proc, $want),
        'lstat' => function (string $path): ?array {
            clearstatcache();
            $st = @lstat($path);
            return is_array($st) ? ['mode' => (int) $st['mode'], 'size' => (int) $st['size']] : null;
        },
        'real'  => fn (string $path): string|false => realpath($path),
        'ready' => $o['ready'] ?? fn (): ?string => jackGdbReady(),
        'exec'  => $o['exec'] ?? fn (array $argv, int $timeout): array => jackGdbExec($argv, $timeout, $root),
        'state' => fn (int $pid): ?string => jackGdbState($pid, $proc),
        'cont'  => $o['cont'] ?? fn (int $pid): bool => posix_kill($pid, 18),        // SIGCONT (the constant needs pcntl)
        'link'  => fn (int $pid, int $fd): ?string => is_string($l = @readlink("$proc/$pid/fd/$fd")) ? $l : null,
        // /mnt/user still answers: a stat of the mount point itself (shfs's own root — no share folder, no disk); a dead
        // FUSE mount says «Transport endpoint is not connected»
        'mount' => $o['mount'] ?? function (): bool {
            clearstatcache(true, JACK_SHFS_MOUNT);
            return @stat(JACK_SHFS_MOUNT) !== false;
        },
    ];
}

// ===================================================================== gdb on demand: fetched, unpacked, looked at

/**
 * Where the packages are fetched: this version's USO release (its assets, tools/release.sh) — `OFFICE_GDB_URL` instead
 * (the tests' stand-in, a local HTTP server, until a release has them). Always ending in «/».
 */
function jackGdbUrl(): string
{
    $over = getenv('OFFICE_GDB_URL');
    return is_string($over) && $over !== '' ? rtrim($over, '/') . '/' : JACK_GDB_RELEASES . 'v' . AGENT_VERSION . '/';
}

/** The pins as one line (written into the RAM root: what it was unpacked from); $pkgs: JACK_GDB_PKGS (the tests: their own) */
function jackGdbPins(?array $pkgs = null): string
{
    return implode(' ', array_column($pkgs ?? JACK_GDB_PKGS, 'sha256'));
}

/** A package on the flash as pinned: a plain file, its size and its SHA-256 */
function jackGdbPkgOk(string $file, array $p): bool
{
    clearstatcache(true, $file);
    return is_file($file) && !is_link($file) && filesize($file) === $p['bytes'] && hash_file('sha256', $file) === $p['sha256'];
}

/** Are all pinned packages on the flash? */
function jackGdbOnFlash(string $flash = JACK_GDB_FLASH, ?array $pkgs = null): bool
{
    foreach ($pkgs ?? JACK_GDB_PKGS as $p) {
        if (!jackGdbPkgOk("$flash/{$p['file']}", $p)) {
            return false;
        }
    }
    return true;
}

/**
 * The pinned packages onto the flash — those not there yet (or not as pinned). First the room (round 10): the flash's free
 * space at least what is missing plus JACK_GDB_FLASH_SPARE, else nothing is fetched (why `space`, $room {free, need} in
 * bytes; a free space that can't be read is not a refusal — the download itself then says it). Each to «.part» beside it
 * on the flash first, its size and SHA-256 checked, then renamed into place; a wrong one is removed, never used. null:
 * all there; else why: space | download | checksum | flash. $get (the tests): (url, file) → bool; $pkgs: JACK_GDB_PKGS
 * (the tests: their own); $free (the tests): (folder) → bytes free | false.
 */
function jackGdbFetch(string $flash = JACK_GDB_FLASH, ?callable $get = null, ?array $pkgs = null, ?callable $free = null, ?array &$room = null): ?string
{
    $get ??= function (string $url, string $to): bool {
        // https only (GitHub hands the asset on to its storage: a redirect, https too) — plain http only for the tests' stand-in
        $proto = str_starts_with($url, 'https://') ? '=https' : '=http,https';
        [$exit] = hostNet(['curl', '-fsSL', '--proto', $proto, '--proto-redir', '=https', '--max-redirs', '5', '--max-filesize', (string) JACK_GDB_FETCH_MAX,
            '--retry', '2', '--connect-timeout', '20', '-o', $to, $url], 900);
        return $exit === 0;
    };
    if (is_link($flash) || (!is_dir($flash) && !@mkdir($flash, 0700, true))) {
        return 'flash';
    }
    $missing = array_values(array_filter($pkgs ?? JACK_GDB_PKGS, fn (array $p): bool => !jackGdbPkgOk("$flash/{$p['file']}", $p)));
    foreach ($missing as $p) {
        @unlink("$flash/{$p['file']}.part");            // an earlier one cut off: its room counts as free
    }
    if ($missing) {
        $need = array_sum(array_column($missing, 'bytes')) + JACK_GDB_FLASH_SPARE;
        $have = ($free ?? fn (string $d) => @disk_free_space($d))($flash);
        if (is_int($have) || is_float($have)) {
            if ($have < $need) {
                $room = ['free' => (int) $have, 'need' => $need];
                logLine('Jack Streamer: gdb — not fetched: too little room on the flash (free ' . round($have / 1048576) . ' MB, needs ' . round($need / 1048576) . ' MB)');
                return 'space';
            }
        }
    }
    foreach ($missing as $p) {
        $file = "$flash/{$p['file']}";
        $part = "$file.part";
        @unlink($part);
        if (!$get(jackGdbUrl() . $p['file'], $part) || !is_file($part) || is_link($part)) {
            @unlink($part);
            return 'download';
        }
        if (filesize($part) !== $p['bytes'] || hash_file('sha256', $part) !== $p['sha256']) {
            @unlink($part);
            logLine("Jack Streamer: gdb — {$p['file']} as fetched is not the pinned one (SHA-256): removed, not used");
            return 'checksum';
        }
        if (!@rename($part, $file)) {
            @unlink($part);
            return 'flash';
        }
    }
    return null;
}

/** A folder of ours removed (never through a link: rm -rf on the path itself, which it doesn't follow) */
function jackGdbRm(string $dir, ?callable $run = null): void
{
    if (is_link($dir)) {
        @unlink($dir);
    } elseif (file_exists($dir)) {
        ($run ?? 'run')(['rm', '-rf', '--', $dir], 60);
    }
}

/** gdb's version when it runs from this root (`gdb --version`), else null */
function jackGdbVersion(string $root = JACK_GDB_ROOT, ?callable $exec = null): ?string
{
    $bin = "$root/usr/bin/gdb";
    if (!is_file($bin) || is_link($bin)) {
        return null;
    }
    [$exit, $out] = ($exec ?? fn (array $argv, int $t): array => jackGdbExec($argv, $t, $root))([$bin, '--version'], JACK_GDB_TIMEOUT);
    return $exit === 0 && preg_match('/^GNU gdb .*?(\d+\.\d+(?:\.\d+)?)\s*$/m', (string) $out, $m) ? $m[1] : null;
}

/**
 * The packages from the flash into RAM: unpacked beside (<root>.new-<pid>), only the members named, gdb --version tried
 * there — then the old one aside, the new one in, the old one gone. null: done; else why: packages (not on the flash as
 * pinned) | unpack | runs (unpacked, but gdb doesn't run here: an Unraid whose glibc is older than gdb 18.1 needs).
 * $o: flash, root, run, exec, pkgs.
 */
function jackGdbInstall(array $o = []): ?string
{
    $flash = $o['flash'] ?? JACK_GDB_FLASH;
    $root = $o['root'] ?? JACK_GDB_ROOT;
    $run = $o['run'] ?? 'run';
    $pkgs = $o['pkgs'] ?? JACK_GDB_PKGS;
    if (!jackGdbOnFlash($flash, $pkgs)) {
        return 'packages';
    }
    $parent = dirname($root);
    if (is_link($parent) || (!is_dir($parent) && !@mkdir($parent, 0755, true))) {
        return 'unpack';
    }
    $new = "$root.new-" . getmypid();
    jackGdbRm($new, $run);
    if (!@mkdir("$new/lib", 0755, true)) {
        return 'unpack';
    }
    foreach ($pkgs as $p) {
        $cmd = ['tar', '-xJf', "$flash/{$p['file']}", '-C', $p['into'] === '' ? $new : "$new/{$p['into']}", '--no-same-owner'];
        if ($p['strip'] > 0) {
            $cmd[] = "--strip-components={$p['strip']}";
        }
        if ($run(array_merge($cmd, ['--'], $p['take']), 300)[0] !== 0) {
            jackGdbRm($new, $run);
            return 'unpack';
        }
    }
    $version = jackGdbVersion($new, isset($o['exec']) ? $o['exec'] : fn (array $argv, int $t): array => jackGdbExec($argv, $t, $new));
    if ($version === null) {
        jackGdbRm($new, $run);
        return 'runs';
    }
    @file_put_contents("$new/" . JACK_GDB_PINS, jackGdbPins($pkgs) . "\n");
    $old = "$root.old-" . getmypid();
    if (file_exists($root) || is_link($root)) {
        if (!@rename($root, $old)) {
            jackGdbRm($new, $run);
            return 'unpack';
        }
    }
    if (!@rename($new, $root)) {
        jackGdbRm($new, $run);
        return 'unpack';
    }
    jackGdbRm($old, $run);
    // gdb inside it now runs from its final place (the library path is the root's)
    return null;
}

/** Is the RAM copy the one of the pins of this version? */
function jackGdbPinned(string $root = JACK_GDB_ROOT, ?array $pkgs = null): bool
{
    return trim((string) @file_get_contents("$root/" . JACK_GDB_PINS, false, null, 0, 1024)) === jackGdbPins($pkgs);
}

/**
 * Before a switch (the brief: before each use): gdb --version runs from the RAM copy of these pins — else unpacked from
 * the flash once more (a reboot whose boot step failed, an office update that pins others) and tried again. null: it
 * runs; gdb_runs_not: unpacked, but gdb doesn't run on this Unraid (its glibc too old for gdb 18.1); else
 * gdb_missing. Either way nothing is switched: the playback reads the array copy to its end.
 */
function jackGdbReady(array $o = []): ?string
{
    $root = $o['root'] ?? JACK_GDB_ROOT;
    $exec = $o['exec'] ?? fn (array $argv, int $t): array => jackGdbExec($argv, $t, $root);
    if (jackGdbPinned($root, $o['pkgs'] ?? null) && jackGdbVersion($root, $exec) !== null) {
        return null;
    }
    $why = jackGdbInstall($o);
    if ($why === 'runs') {
        return 'gdb_runs_not';
    }
    return $why === null && jackGdbVersion($root, $exec) !== null ? null : 'gdb_missing';
}

/** The fetch / unpack as the page sees it (RAM): {state: fetching|ready|failed, why?, version?, pid?, time} */
function jackGdbStatusWrite(array $s, string $runDir = RUN_DIR): void
{
    @mkdir($runDir, 0700, true);
    writeAtomic("$runDir/" . JACK_GDB_STATUS, jsonEncode($s + ['time' => time()]), 0600, 0, 0);
}

/**
 * Switched on or off (his save, jackSave()): on — the marker on the flash, and unless gdb is ready in RAM and no fetch is
 * at work, the job `jack-gdb` (atd: fetch what is missing, unpack, try); off — the marker and the RAM copy go, the
 * packages stay on the flash. $o (the tests): flash, root, run_dir, launch (callable job args), alive (pid → bool).
 */
function jackGdbApply(bool $on, array $o = []): void
{
    $flash = $o['flash'] ?? JACK_GDB_FLASH;
    $root = $o['root'] ?? JACK_GDB_ROOT;
    $runDir = $o['run_dir'] ?? RUN_DIR;
    if (!$on) {
        @unlink("$flash/" . JACK_GDB_ON);
        $had = file_exists($root);
        jackGdbRm($root, $o['run'] ?? null);
        @unlink("$runDir/" . JACK_GDB_STATUS);
        if ($had) {
            logLine('Jack Streamer: gdb — switched off: its copy in RAM removed (the packages stay on the flash)');
        }
        return;
    }
    if (is_link($flash) || (!is_dir($flash) && !@mkdir($flash, 0700, true)) || @file_put_contents("$flash/" . JACK_GDB_ON, "on\n") === false) {
        jackGdbStatusWrite(['state' => 'failed', 'why' => 'flash'], $runDir);
        return;
    }
    $st = jackGdbStatus($runDir, $root, $o['alive'] ?? null);
    if ($st['state'] === 'fetching' || ($st['state'] === 'ready' && jackGdbPinned($root))) {
        return;
    }
    try {
        ($o['launch'] ?? fn (array $args) => hostLaunch('jack-gdb', $args))([PHP_BINARY, OFFICE_DIR . '/agent/agent.php', 'job', 'jack-gdb']);
        jackGdbStatusWrite(['state' => 'fetching'], $runDir);
    } catch (Throwable $e) {
        jackGdbStatusWrite(['state' => 'failed', 'why' => 'start'], $runDir);
        logLine('Jack Streamer: gdb — its fetch could not be started: ' . $e->getMessage());
    }
}

/**
 * The job `jack-gdb` (atd, on switch-on): what is missing fetched onto the flash, unpacked into RAM, tried. Switched off
 * meanwhile (the marker gone): the RAM copy goes again. $o: flash, root, run_dir, get, run, exec.
 */
function jackGdbJob(array $o = []): int
{
    $flash = $o['flash'] ?? JACK_GDB_FLASH;
    $runDir = $o['run_dir'] ?? RUN_DIR;
    jackGdbStatusWrite(['state' => 'fetching', 'pid' => getmypid()], $runDir);
    $room = null;
    $why = jackGdbFetch($flash, $o['get'] ?? null, $o['pkgs'] ?? null, $o['free'] ?? null, $room) ?? jackGdbInstall($o);
    if (!is_file("$flash/" . JACK_GDB_ON)) {
        jackGdbRm($o['root'] ?? JACK_GDB_ROOT, $o['run'] ?? null);
        @unlink("$runDir/" . JACK_GDB_STATUS);
        return 0;
    }
    $version = $why === null ? jackGdbVersion($o['root'] ?? JACK_GDB_ROOT, $o['exec'] ?? null) : null;
    jackGdbStatusWrite($version !== null ? ['state' => 'ready', 'version' => $version] : ['state' => 'failed', 'why' => $why ?? 'runs'] + ($why === 'space' ? (array) $room : []), $runDir);
    logLine('Jack Streamer: gdb — ' . ($version !== null ? "gdb $version ready in RAM (from the flash)" : 'not ready: ' . ($why ?? 'runs')));
    return $version !== null ? 0 : 1;
}

/** The RAM job `jack-gdb` (the .plg at boot, no data folder, no network): unpacked from the flash, only with the marker */
function jackGdbBootJob(array $o = []): int
{
    $flash = $o['flash'] ?? JACK_GDB_FLASH;
    if (!is_file("$flash/" . JACK_GDB_ON)) {
        return 0;
    }
    $why = jackGdbInstall($o);
    $version = $why === null ? jackGdbVersion($o['root'] ?? JACK_GDB_ROOT, $o['exec'] ?? null) : null;
    jackGdbStatusWrite($version !== null ? ['state' => 'ready', 'version' => $version] : ['state' => 'failed', 'why' => $why ?? 'runs'], $o['run_dir'] ?? RUN_DIR);
    logLine('Jack Streamer: gdb at boot — ' . ($version !== null ? "gdb $version ready in RAM" : 'not ready: ' . ($why ?? 'runs')));
    return 0;
}

/**
 * For his page: {state: off|fetching|ready|failed, why?, version?, flash (the packages are on the flash), bytes (theirs)}.
 * Cheap: the RAM status and a look whether the program is there — gdb itself is run only before a switch.
 */
function jackGdbStatus(string $runDir = RUN_DIR, string $root = JACK_GDB_ROOT, ?callable $alive = null): array
{
    $s = readJson("$runDir/" . JACK_GDB_STATUS) ?? [];
    $state = in_array($s['state'] ?? null, ['fetching', 'ready', 'failed'], true) ? $s['state'] : 'off';
    $pid = is_int($s['pid'] ?? null) ? $s['pid'] : 0;
    if ($state === 'fetching' && $pid > 0 && !($alive ?? fn (int $p): bool => posix_kill($p, 0))($pid)) {
        $state = 'failed';
        $s['why'] = 'ended';
    }
    if ($state === 'ready' && !is_file("$root/usr/bin/gdb")) {
        $state = 'off';
    }
    if ($state === 'off' && is_file("$root/usr/bin/gdb") && jackGdbPinned($root)) {
        $state = 'ready';            // unpacked at boot before any status of this agent (or the status gone): there
    }
    $why = is_string($s['why'] ?? null) ? $s['why'] : 'runs';
    return ['state' => $state] + ($state === 'failed' ? ['why' => $why] : [])
        + ($state === 'failed' && $why === 'space' && is_int($s['free'] ?? null) && is_int($s['need'] ?? null) ? ['free' => $s['free'], 'need' => $s['need']] : [])
        + ($state === 'ready' && is_string($s['version'] ?? null) ? ['version' => $s['version']] : ($state === 'ready' ? ['version' => JACK_GDB_VERSION] : []));
}

/**
 * The status with what stays on the flash (his page; the flash only looked at by size, never hashed here): flash — all
 * packages there; flash_bytes — what of ours lies there now (a package, a «.part»: «Remove gdb from the flash» offered)
 */
function jackGdbPage(string $flash = JACK_GDB_FLASH): array
{
    $bytes = 0;
    $there = true;
    $on = 0;
    foreach (JACK_GDB_PKGS as $p) {
        $f = "$flash/{$p['file']}";
        $there = $there && is_file($f) && @filesize($f) === $p['bytes'];
        $bytes += $p['bytes'];
        foreach ([$f, "$f.part"] as $x) {
            $on += is_file($x) && !is_link($x) ? (int) @filesize($x) : 0;
        }
    }
    return jackGdbStatus() + ['flash' => $there, 'flash_bytes' => $on, 'bytes' => $bytes, 'gdb' => JACK_GDB_VERSION];
}

/**
 * «Remove gdb from the flash» (round 10, jack.gdb_remove): only while the switch is off (his saved setting; refused
 * otherwise — jack_gdb_on). Our pinned packages (and a «.part» left over) out of the flash's folder, a stale «on» marker
 * with them, the folder itself when nothing else is in it; the RAM copy and its status if still there. Never through a
 * link. One log line. $o (the tests): flash, root, run_dir, run, pkgs, on (the switch as saved).
 */
function jackGdbRemove(array $o = []): array
{
    if ($o['on'] ?? jackLiveSettings(jackReadSettings())['switch']) {
        throw new Problem('jack_gdb_on');
    }
    $flash = $o['flash'] ?? JACK_GDB_FLASH;
    $root = $o['root'] ?? JACK_GDB_ROOT;
    $runDir = $o['run_dir'] ?? RUN_DIR;
    $files = 0;
    $bytes = 0;
    if (is_dir($flash) && !is_link($flash)) {
        foreach ($o['pkgs'] ?? JACK_GDB_PKGS as $p) {
            foreach (["$flash/{$p['file']}", "$flash/{$p['file']}.part"] as $f) {
                clearstatcache(true, $f);
                $size = is_file($f) && !is_link($f) ? (int) @filesize($f) : 0;
                if ((is_file($f) || is_link($f)) && @unlink($f)) {
                    $files++;
                    $bytes += $size;
                }
            }
        }
        @unlink("$flash/" . JACK_GDB_ON);
        if (array_diff(scandir($flash) ?: ['?'], ['.', '..']) === []) {
            @rmdir($flash);
        }
    }
    $had = file_exists($root) || is_link($root);
    jackGdbRm($root, $o['run'] ?? null);
    @unlink("$runDir/" . JACK_GDB_STATUS);
    logLine("Jack Streamer: gdb — removed from the flash on the user's click (files: $files, " . round($bytes / 1048576) . ' MB'
        . ($had ? '; its RAM copy too)' : ')') . (file_exists($flash) ? '; the folder kept: something else is in it' : ''));
    return ['ok' => true, 'removed' => $files];
}
