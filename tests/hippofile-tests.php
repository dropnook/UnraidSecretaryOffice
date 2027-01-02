<?php
declare(strict_types=1);

/*
 * Dr. Hippocrash's examination, his disk file, SMART values and self-tests (agent/desks/hippocrash-exam.php, -file.php, -smart.php) — on made-up disks: files of 64 MiB whose tables
 * are built here byte by byte, a made-up /sys/class/block, and a stand-in for whatever he asks a disk ($GLOBALS['hippoAsk']), noted. No real disk is asked anything, and nothing of this
 * goes to a flash drive. What smartctl says of self-tests is written after its own JSON (smartmontools 7.4), not recorded from a disk. The same with real file systems on loop devices
 * and in a virtual Unraid: the lab (docs/DEVELOPMENT.md, «hippocrash»).
 */

$GLOBALS['hippoFlashFile'] = '/nonexistent/hippocrash-file.json';           // never the flash of the server the tests run on

const HIPPO_T_SIZE = 64 << 20;
/** The three questions the sheet has for blockdev, answered for a file */
const HIPPO_T_BLOCKDEV = 'case "$#$1" in 2--getsize64) stat -L -c %s "$2";; 2--getss) echo 512;; 2--flushbufs) [ -e "$2" ];; *) exit 1;; esac';

/** A GPT as a tool writes one: [the first MiB, the last MiB]. $parts: [[first sector, last sector], …] */
function hippoMakeGpt(array $parts, int $size = HIPPO_T_SIZE, int $sector = 512, string $id = 'one'): array
{
    $n = intdiv($size, $sector);
    $list = intdiv(16384, $sector);
    $entries = '';
    foreach ($parts as $i => $part) {                       // [first, last, name]
        [$first, $last] = $part;
        $entries .= md5('linux', true) . md5("$id part $i", true) . pack('PP', $first, $last) . str_repeat("\0", 8) . str_pad(implode("\0", str_split($part[2] ?? "\0")), 72, "\0");
    }
    $entries = str_pad($entries, 16384, "\0");
    $head = function (int $self, int $other, int $at) use ($n, $list, $entries, $id, $sector): string {
        $h = 'EFI PART' . pack('VVVV', 0x10000, 92, 0, 0) . pack('PPPP', $self, $other, 2 + $list, $n - 2 - $list) . md5("disk $id", true) . pack('P', $at) . pack('VVV', 128, 128, crc32($entries));
        return str_pad(substr_replace($h, pack('V', crc32($h)), 16, 4), $sector, "\0");
    };
    $mbr = str_repeat("\0", 446) . pack('CCCCCCCCVV', 0, 0, 2, 0, 0xEE, 255, 255, 255, 1, $n - 1) . str_repeat("\0", 48) . "\x55\xaa";
    return [str_pad(str_pad($mbr, $sector, "\0") . $head(1, $n - 1, 2) . $entries, HIPPO_MIB, "\0"), str_pad($entries . $head($n - 1, 1, $n - 1 - $list), HIPPO_MIB, "\0", STR_PAD_LEFT)];
}

/** An MBR as Unraid lays one: [the first MiB, the last MiB] */
function hippoMakeMbr(int $first, int $count, string $id = 'abcd'): array
{
    return [str_pad(str_repeat("\0", 440) . $id . "\0\0" . pack('CCCCCCCCVV', 0, 0, 0, 0, 0x83, 0, 0, 0, $first, $count) . str_repeat("\0", 48) . "\x55\xaa", HIPPO_MIB, "\0"), str_repeat("\0", HIPPO_MIB)];
}

/** A LUKS2 header of 1 MiB, both copies with their checksum; a key slot in 32 KiB … 64 KiB, a deleted one's rest behind it */
function hippoMakeLuks2(string $uuid, string $slot = 'k', int $seq = 3): string
{
    $json = (string) json_encode(['keyslots' => ['0' => ['area' => ['type' => 'raw', 'offset' => '32768', 'size' => '32768']]], 'config' => ['json_size' => '12288', 'keyslots_size' => (string) (HIPPO_MIB - 32768)]]);
    $half = function (string $magic, int $at) use ($uuid, $json, $seq): string {
        $h = str_pad(str_pad($magic . pack('n', 2) . pack('J', 16384) . pack('J', $seq), 72, "\0") . str_pad('sha256', 32, "\0") . str_repeat('s', 64) . str_pad($uuid, 40, "\0"), 256, "\0") . pack('J', $at);
        $h = str_pad($h, 4096, "\0") . str_pad($json, 16384 - 4096, "\0");
        return substr_replace($h, str_pad(hash('sha256', $h, true), 64, "\0"), 448, 64);
    };
    return str_pad($half("LUKS\xba\xbe", 0) . $half("SKUL\xba\xbe", 16384) . str_repeat($slot, 32768) . str_repeat('OLD KEY ', 4096), HIPPO_MIB, "\0");
}

/** A LUKS1 header: one slot in use, one deleted (its rest is still there) */
function hippoMakeLuks1(string $uuid): string
{
    $h = str_pad("LUKS\xba\xbe" . pack('n', 1), 108, "\0") . pack('N', 32);
    $h = str_pad($h, 168, "\0") . str_pad($uuid, 40, "\0");
    for ($i = 0; $i < 8; $i++) {
        $h .= pack('NN', $i === 0 ? 0x00AC71F3 : 0x0000DEAD, 1000) . str_repeat("\1", 32) . pack('NN', 8 + 256 * $i, 4000);
    }
    return str_pad(str_pad($h, 4096, "\0") . str_repeat('k', 128000), 8 * 512 + 256 * 512, "\0") . str_repeat('OLD KEY ', 16000) . str_repeat("\0", 2 * HIPPO_MIB);
}

/**
 * What the real tools write where blkid knows a file system by it, made in the lab with made-up uuids (mkfs.xfs, mkfs.btrfs, mkfs.ext4; Unraid 7.4.0, 2026-12-28), gzip and base64: [where it stands, its bytes,
 * its signature's place and length, uuid]. ZFS (four labels, here the first one): written by hand, for a real label names the server it was made on; its uuid is the pool's guid. blkid looks for ZFS only
 * where there are 64 MiB or more
 */
function hippoMade(string $fs, bool $again = false): array
{
    [$x, $b, $e] = ['H4sIAAAAAAACA4twC3ZiYBBgAAPGCQzoYBUQMDA6MDRAVUBJdqg0VJihEUo3QdSkgNgsECEHhi1bmRiYGBg4kM3l4eRk5mdgkGSAKYIAW4j5/ncY8AMOND7QTsYuCAYDoNEMr0EMn9zn8Qi3jAJ0AABQxdL9AAIAAA==',
        'H4sIAAAAAAACA4t/KriJAQ9YBQQMTA4MDRAuEwMDI5jBCJWPd/IISguO9+WA67gMkXIIYMRhpCSYbGACU2xQQbhiAZBeKAayG4EUB5oB3FA6kRlJkBHdAoYGVriBMIwXaLk03Tp93+fVjp0W7HZWG8QwvT4KRjSAJrEnDAywtN2AljIgwkoofEZw0mMC0ogkCtGPnuAQ8hewytPDglEwCkbBKBgFo2AUoIIDkFqTFa2WhfMbLqLx0dWjyR9A48Narg5M6C1a0oADxF42nO68hCpPrjsbKHQnA8Qd7Ljc6XARVX7A3Anp0sC7IdCuDZx/4BIqH92d0PjgoLk7R8EoIBEAAGgAragAEAAA',
        'H4sIAAAAAAACA/uQzMDAMIGRgUGEgWF9AiPDEyAfyEMABQjewA7hKnUYZTMw/P8f/J4RrA7ChwCYPm4ox0aAgcFJiYEhm4WBYRUQMDA7MDRAlDAz0AYwogtwILH3NPX+8q1yvjlv9aMrO1u5wxmBqnkYEP7i+szIwIKsGeh+xgOkWO/AgBp0CpgOAgIWoKAtI8OwAsr6xKl74//PEJnPwzAKBgr0KXYtBwDBl13TAAQAAA=='];
    $raw = fn (string $s): string => (string) gzdecode((string) base64_decode($s));
    if ($fs === 'zfs') {
        $guid = $again ? 1111111111111111112 : 1111111111111111111;
        $word = fn (string $s): string => pack('N', strlen($s)) . str_pad($s, (strlen($s) + 3) & ~3, "\0");
        $pair = function (string $name, int $type, string $value) use ($word): string {
            $p = $word($name) . pack('NN', $type, 1) . $value;
            $long = fn (int $n): int => ($n + 7) & ~7;                 // … and as long as it is in memory: zdb compares
            return pack('NN', strlen($p) + 8, $long(17 + strlen($name)) + $long([8 => 8, 9 => unpack('N', $value)[1] + 1, 19 => 24][$type])) . $p;
        };
        $tree = pack('NN', 0, 1) . $pair('asize', 8, pack('J', 32 << 20)) . pack('NN', 0, 0);
        $list = "\1\1\0\0" . pack('NN', 0, 1) . $pair('version', 8, pack('J', 5000)) . $pair('name', 9, $word('oak')) . $pair('state', 8, pack('J', 0)) . $pair('txg', 8, pack('J', 4))
            . $pair('pool_guid', 8, pack('J', $guid)) . $pair('guid', 8, pack('J', 7)) . $pair('vdev_tree', 19, $tree) . pack('NN', 0, 0);
        return [16384, $list, 16384, 16, (string) $guid];
    }
    $luks = $again ? 'bbbbbbbb-0004-4000-8000-000000000004' : 'aaaaaaaa-0004-4000-8000-000000000004';
    return match ($fs) {
        // (its second allocation group is made to begin 512 KiB in, with the superblock it has there too: hippoSecond() and the sheet ask for it)
        'xfs'   => [0, str_pad($sb = hippoLong('xfs', substr_replace($raw($x), pack('N', 128), 84, 4), 32 << 20), 128 * 4096, "\0") . $sb, 0, 4, 'aaaaaaaa-0001-4000-8000-000000000001'],
        'btrfs' => [65536, hippoLong('btrfs', $raw($b), 32 << 20), 65600, 8, 'aaaaaaaa-0002-4000-8000-000000000002'],
        'ext4'  => [1024, $raw($e), 1080, 2, 'aaaaaaaa-0003-4000-8000-000000000003'],
        'luks2' => [0, hippoMakeLuks2($luks), 0, 6, $luks],
    };
}

/**
 * A folder with the commands the sheet's blocks find in a test, and no other: the real ones as links, stand-ins for those that need a real disk or Unraid's driver ($made: others than here). In $tmp:
 * `way` — how the driver writes parity (mdcmd sets it, and says it to `log`, dmesg's, unless there is a file `quiet`) · `md-asked` — what mdcmd was asked, and `way` whenever cryptsetup writes ·
 * `asked` — cryptsetup's own words when it is to write a header; it does, into $tmp only — with a file `fail` there it says no. $restore: how it writes, else the file is copied as it is
 */
function hippoCommands(string $dir, string $tmp, array $made = [], string $restore = 'dd if="$4" of="$2" conv=notrunc status=none'): void
{
    mkdir($dir, 0700);
    [$t, $ask] = [escapeshellarg($tmp), 'at() { dd if="$1" bs=1 skip=$2 count=$3 status=none; }; case "$1" in luksUUID) at "$2" 168 36;; isLuks) [ "$(at "$2" 0 4)" = LUKS ];; '
        . 'luksDump) echo "UUID: $(at "$2" 168 36)"; echo Digests:; at "$2" 40 32 | tr "\\000" . | sed "s/^/ Digest: /";; *) exit 1;; esac'];
    $made += ['blockdev' => HIPPO_T_BLOCKDEV, 'cryptsetup' => $ask,
              'mdcmd' => "cd $t || exit 1; echo \"\$*\" >> md-asked; case \"\$1 \$2\" in 'dump ') [ -e quiet ] || echo \"[   12.345678] md_write_method=\$(<way)\" >> log;; 'set md_write_method') echo \"\${3:-0}\" > way;; *) exit 1;; esac",
              'dmesg' => "cd $t && [ -e log ] && echo \"\$(<log)\""];
    $made['cryptsetup'] = "if [ \"\$1\" = luksHeaderRestore ]; then echo \"\$@\" >> $t/asked; echo \"cryptsetup \$(<$t/way)\" >> $t/md-asked; [ ! -e $t/fail ] || exit 1; case \"\$2\" in $t/*) $restore; exit;; esac; exit 1; fi; "
        . $made['cryptsetup'];
    foreach (['base64', 'blkid', 'cmp', 'date', 'dd', 'grep', 'gunzip', 'gzip', 'head', 'md5sum', 'od', 'rm', 'sed', 'sfdisk', 'sort', 'stat', 'tail', 'tr', 'truncate', 'wc', 'wipefs', 'zcat', 'zdb'] as $cmd) {
        isset($made[$cmd]) || symlink((string) bin($cmd), "$dir/$cmd");
    }
    foreach ($made as $cmd => $does) {
        file_put_contents("$dir/$cmd", "#!/bin/bash\n$does\n");
        chmod("$dir/$cmd", 0700);
    }
    file_put_contents("$tmp/way", "0\n");
    file_put_contents("$tmp/log", "[    1.000000] md_write_method=1\n");              // from long ago: the last one holds
}

/** The second sign of a file system hippoMade() made, where it has one that isn't among those bytes: [[offset, bytes], …] from the partition's beginning on. $psize: how long that is */
function hippoFarSign(string $fs, string $bytes, int $psize): array
{
    if ($fs === 'btrfs' && $psize > (64 << 20) + 4096) {
        $sb = substr_replace(substr($bytes, 0, 4096), pack('P', 64 << 20), 0x30, 8);
        return [[64 << 20, substr_replace($sb, strrev(hash('crc32c', substr($sb, 32, 4064), true)), 0, 4)]];
    }
    return $fs === 'zfs' ? [[intdiv($psize, 262144) * 262144 - 524288 + 16384, $bytes]] : [];
}

/** A superblock that says the file system is this long, with its checksum right: what it says after somebody made it bigger (xfs_growfs, btrfs filesystem resize, resize2fs) */
function hippoLong(string $fs, string $sb, int $bytes): string
{
    if ($fs === 'xfs') {
        $blocks = intdiv($bytes, unpack('N', substr($sb, 4, 4))[1]);
        $sb = substr_replace(substr_replace($sb, pack('J', $blocks), 8, 8), pack('N', (int) ceil($blocks / unpack('N', substr($sb, 84, 4))[1])), 88, 4);
        $sb = substr_replace($sb, "\0\0\0\0", 224, 4);
        return substr_replace($sb, strrev(hash('crc32c', substr($sb, 0, unpack('n', substr($sb, 102, 2))[1]), true)), 224, 4);
    }
    if ($fs === 'ext4') {
        $sb = substr_replace($sb, pack('V', intdiv($bytes, 1024 << unpack('V', substr($sb, 24, 4))[1])), 4, 4);
        return substr_replace($sb, pack('V', ~unpack('N', hash('crc32c', substr($sb, 0, 1020), true))[1]), 1020, 4);
    }
    $sb = substr_replace($sb, pack('P', $bytes), 0x70, 8);
    return substr_replace($sb, strrev(hash('crc32c', substr($sb, 32, 4064), true)), 0, 4);
}

/** A block with the question as it was until 2.1.1: blkid alone, and its 2 was «nothing there» */
function hippoAskedOnce(string $block): string
{
    return (string) preg_replace(['/^ *rm -f \$GOOD-now; truncate .*?^ *done\n/ms', '/\[ "\$\(\n *\{ wipefs .*?\n *\)" = 0 \]/s', '/^ *(?:case \$\{P%|\[ \$P = |for L in ).*?(?=^ *done \))/ms'], ['', 'true', ''], $block);
}

/** A made-up disk or partition as a file: zeros, and [offset, bytes] on them. Its checksum */
function hippoPut(string $file, int $size, array $what): string
{
    @unlink($file);
    $h = fopen($file, 'c+');
    ftruncate($h, $size);
    foreach ($what as [$at, $bytes]) {
        fseek($h, $at);
        fwrite($h, $bytes);
    }
    fclose($h);
    return (string) hash_file('xxh3', $file);
}

/** The sheet's blocks for the bench's disks, pasted into a shell of their own; $room stands for /tmp and /boot. Its words: OK, STOP */
function hippoRunBlocks(HippoBench $b, string $cmds, string $room, array $blocks): string
{
    exec('rm -rf ' . escapeshellarg($room));
    mkdir("$room/tmp", 0700, true);
    mkdir("$room/boot", 0700, true);
    $text = strtr(implode("\n", $blocks), ["{$b->tmp}/" => "{$b->tmp}/", '/dev/disk/by-id/' => "{$b->tmp}/dev/by-id-", '/dev/null' => "$room/null", '/tmp/' => "$room/tmp/", '/boot/' => "$room/boot/", 'conv=fdatasync' => 'conv=fdatasync,notrunc']);
    if (preg_match('#/dev/|/proc/|/mnt/|/boot\b|of=/|(?<![\w$/])/tmp/#', str_replace(["$room/", "{$b->tmp}/"], '', $text))) {
        return 'refused';
    }
    return implode(' ', array_intersect(hippoPaste($text, $b->tmp, $cmds), ['OK', 'STOP']));
}

/**
 * The words that start a shell which never outlives the test. Nothing but its three first descriptors comes along: an inherited one kept the lock the whole run stands under (flock), and the terminal's other end, so its hangup never
 * came either. A session of its own ($tty: with the terminal), a time limit, and whoever started it gone — killed too — it goes as well: an interactive bash takes no notice of a TERM, so for that one it is KILL
 */
function hippoShellAlone(array $shell, int $seconds, bool $tty = false): array
{
    return ['/bin/bash', '-c', 'for F in /proc/$$/fd/*; do F=${F##*/}; [ "$F" -le 2 ] || eval "exec $F>&-"; done; exec "$@"', 'alone', '/usr/bin/setpriv', '--pdeathsig', 'KILL', '/usr/bin/setsid', ...($tty ? ['-c'] : []), '-w',
            '/usr/bin/timeout', '--foreground', '-k', '1', (string) $seconds, '/usr/bin/setpriv', '--pdeathsig', 'KILL', ...$shell];
}

/** The file that stands for /dev/null in a made-up place: a block reads from it, so it has to be there */
function hippoNull(string $text): void
{
    preg_match_all('#<(/\S+/null)\b#', $text, $m);
    array_map('touch', array_diff(array_unique($m[1]), ['/dev/null']));
}

/** Blocks as a terminal takes what is pasted: after a line that makes no sense the shell reads on (a script would end there). Its words, line by line. No terminal is needed, none is touched */
function hippoPaste(string $text, string $tmp, string $cmds): array
{
    file_put_contents("$tmp/x.sh", str_replace('iflag=direct,', 'iflag=', $text) . "\n");           // past the cache: not every file system lets a file be read so
    hippoNull($text);
    $shell = ['/usr/bin/env', '-i', "PATH=$cmds", "HOME=$cmds", '/bin/bash', '--noprofile', '--norc', '--noediting', '+o', 'history', '-i'];
    $p = proc_open(hippoShellAlone($shell, 120), [['file', "$tmp/x.sh", 'r'], ['pipe', 'w'], ['file', '/dev/null', 'w']], $io, $tmp);
    if (!is_resource($p)) {
        return [];
    }
    $out = (string) stream_get_contents($io[1]);
    fclose($io[1]);
    proc_close($p);
    return $out === '' ? [] : array_map('rtrim', explode("\n", rtrim($out)));
}

/**
 * The same through a terminal of its own (pty), with bash's own line editor, as Unraid's terminal has it: each block pasted, and only when it has said its word the next. $end: how the lines end, $marked:
 * the terminal says where the paste begins and ends (bracketed paste). [what each said, whether bash asked for such marks, what bash itself complained of] — '' for a block that said nothing in 20 s
 */
function hippoPasteTty(array $blocks, string $tmp, string $cmds, string $end, bool $marked): array
{
    hippoNull(implode("\n", $blocks));
    $p = proc_open(hippoShellAlone(['/usr/bin/env', '-i', "PATH=$cmds", "HOME=$cmds", 'TERM=xterm', 'PS1=ready> ', '/bin/bash', '--noprofile', '--norc', '+o', 'history', '-i'], 300, true), [['pty'], ['pty'], ['pty']], $io, $tmp);
    if (!is_resource($p)) {
        return [[], false, []];
    }
    stream_set_blocking($io[0], false);
    $all = '';
    $talk = function (string $say, string $until) use ($io, &$all): string {
        [$heard, $stop] = ['', microtime(true) + 20];
        while (microtime(true) < $stop) {
            [$r, $w, $e] = [[$io[0]], $say === '' ? [] : [$io[0]], null];
            if (!@stream_select($r, $w, $e, 0, 200000)) {
                continue;
            }
            if ($w) {
                $say = substr($say, max(0, (int) @fwrite($io[0], substr($say, 0, 512))));
            }
            $got = $r ? (string) @fread($io[0], 65536) : '';
            $heard .= $got;
            $all .= $got;
            if ($say === '' && preg_match($until, $heard, $m, 0)) {
                return $m[1];
            }
        }
        return '';
    };
    $talk('', '/(ready> )/');
    $says = [];
    foreach ($blocks as $text) {
        $text = str_replace("\n", $end, str_replace('iflag=direct,', 'iflag=', $text));
        $says[] = $talk($marked ? "\e[200~$text\e[201~\r" : $text . $end, '/(?:^|[\r\n])(OK|STOP)\r?\n(?s:.*)ready> /');
    }
    proc_terminate($p, 9);
    array_map('fclose', array_filter($io, 'is_resource'));
    proc_close($p);
    preg_match_all('/bash: [^\r\n]*/', $all, $odd);
    return [$says, str_contains($all, "\e[?2004h"), $odd[0]];
}

/** The tests' own shells: none is left behind and none holds anything of the run's, however that ends — one did, and kept the whole test server waiting for its lock */
function testHippoShellAlone(): void
{
    $tmp = hardeningTmp('hippo-alone');
    // as deaf as an interactive bash; it says who it is and what it holds, and would end by itself
    $deaf = 'trap "" TERM HUP; ls /proc/$$/fd > ' . escapeshellarg("$tmp/fds") . '; echo $$ > ' . escapeshellarg("$tmp/pid.new") . '; mv ' . escapeshellarg("$tmp/pid.new") . ' ' . escapeshellarg("$tmp/pid") . '; for I in {1..150}; do sleep 0.2; done';
    $there = fn (int $pid): bool => $pid > 0 && str_contains((string) @file_get_contents("/proc/$pid/cmdline"), $tmp);
    $wait = function (callable $done, float $s): bool { for ($end = microtime(true) + $s; microtime(true) < $end && !$done(); usleep(50000)); return $done(); };
    $lock = fopen("$tmp/lock", 'c');
    foreach (['whoever started it is killed' => [60, true], 'its own first process is killed, as proc_terminate() does it' => [60, true], 'it takes too long' => [1, false]] as $what => [$limit, $kill]) {
        foreach ([false, true] as $tty) {
            array_map('unlink', glob("$tmp/{pid,fds}", GLOB_BRACE) ?: []);
            // a process between, as the test's worker is, with an open file as the run's lock is one
            $io = [];
            $p = proc_open(['/bin/bash', '-c', 'exec 7<' . escapeshellarg("$tmp/lock") . '; "$@" <&0 & echo $! > ' . escapeshellarg("$tmp/first") . '; wait', 'worker', ...hippoShellAlone(['/bin/bash', '-c', $deaf], $limit, $tty)], $tty ? [['pty'], ['pty'], ['pty']] : [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $io, $tmp);
            $came = $wait(fn (): bool => is_file("$tmp/pid"), 10);
            $pid = (int) @file_get_contents("$tmp/pid");
            $was = $there($pid);
            $kill && is_resource($p) && (str_starts_with($what, 'its own') ? posix_kill((int) file_get_contents("$tmp/first"), 9) : proc_terminate($p, 9));
            $gone = $wait(fn (): bool => !$there($pid), 8);
            $gone || !$there($pid) || posix_kill($pid, 9);
            same("hippo alone: $what" . ($tty ? ', in a terminal' : '') . ': the shell is gone, and it held nothing of the run\'s', [true, true, true, []], [$came, $was, $gone, array_values(array_filter(file("$tmp/fds", FILE_IGNORE_NEW_LINES) ?: ['none'], fn (string $f): bool => !in_array($f, ['0', '1', '2', '255'], true)))]);
            array_map('fclose', array_filter($io, 'is_resource'));
            is_resource($p) && proc_close($p);
        }
    }
    fclose($lock);
    $src = (string) file_get_contents(__FILE__);
    same('hippo alone: no interactive shell is started any other way in here', substr_count($src, "'history', " . "'-i']"), substr_count($src, 'hippoShellAlone(' . '$shell') + substr_count($src, 'hippoShellAlone(' . "['/usr/bin/env'"));
    hardeningRm($tmp);
}

/** Made-up disks and the server around them; whatever is asked is noted in $asked */
final class HippoBench
{
    public HippoLab $lab;
    public array $asked = [];
    public array $at = [];                      // a device's name => [its file, where it begins there]
    public array $marks = [];                   // device => [[offset, length, uuid, type], …]
    public array $say = [];                     // device => [question => [exit, answer]]
    public array $open = [];                    // what each question is told besides: called before the answer
    private array $kept = [];

    public function __construct(public string $tmp)
    {
        $this->lab = new HippoLab("$tmp/lab");
        foreach (['dev', 'flash', 'config', 'byid'] as $d) {
            @mkdir("$tmp/$d", 0700, true);
        }
        $names = ['hippoPaths', 'hippoFile', 'hippoFlashFile', 'hippoHeadsDir', 'hippoTestsFile', 'hippoMapFile', 'hippoRamFile', 'hippoAsk', 'hippoBoot', 'hippoByIdDir', 'hippoSettings', 'hippoTruth', 'hippoAppShares', 'hippoCron',
                  'hippoLook', 'hippoExam', 'hippoTest', 'hippoNext', 'hippoDone', 'hippoDueNext', 'hippoTestNext', 'hippoTrouble', 'hippoLast', 'agentStaffFile', 'hippoOpPause'];
        foreach ($names as $k) {
            $this->kept[$k] = $GLOBALS[$k] ?? null;
        }
        $GLOBALS['hippoPaths'] = $this->paths();
        [$GLOBALS['hippoFile'], $GLOBALS['hippoFlashFile'], $GLOBALS['hippoHeadsDir'], $GLOBALS['hippoTestsFile'], $GLOBALS['hippoMapFile'], $GLOBALS['hippoRamFile']] =
            ["$tmp/file.json", "$tmp/flash/file.json", "$tmp/heads", "$tmp/tests.json", "$tmp/map.json", "$tmp/ram.json"];
        [$GLOBALS['hippoBoot'], $GLOBALS['hippoByIdDir'], $GLOBALS['hippoSettings'], $GLOBALS['hippoTruth'], $GLOBALS['hippoAppShares'], $GLOBALS['hippoCron']] = ['boot-1', "$tmp/byid", [], null, [], "$tmp/office.cron"];
        foreach (['hippoLook', 'hippoExam', 'hippoTest', 'hippoNext', 'hippoDone', 'hippoTrouble', 'hippoLast'] as $k) {
            $GLOBALS[$k] = null;
        }
        $GLOBALS['hippoDueNext'] = $GLOBALS['hippoTestNext'] = 0;
        $GLOBALS['hippoOpPause'] = 1000;                                                       // he looks twice where the first look says no (hippoExamProof())
        file_put_contents("$tmp/staff.json", '{"hired":{"hippocrash":1,"backup":1}}');         // Mr. Backupsy too: let go, his settings count no more (hippoSavedAll())
        $GLOBALS['agentStaffFile'] = "$tmp/staff.json";
        $GLOBALS['hippoAsk'] = fn (string $what, string $dev, array $with, array $words): array => $this->ask($what, $dev, $with, $words);
    }

    public function close(): void
    {
        foreach ($this->kept as $k => $v) {
            $GLOBALS[$k] = $v;
        }
        foreach ([hippoExamLock(), hippoExamSaid(), hippoWhyFile(), hippoDueFile(), hippoTesting(), RUN_DIR . '/hippocrash-file.lock', RUN_DIR . '/hippocrash-tests.lock'] as $f) {
            @unlink($f);
        }
        exec('rm -rf ' . escapeshellarg(RUN_DIR . '/' . HIPPO_SMART_OWN));
        hardeningRm($this->tmp);
    }

    public function paths(): array
    {
        return ['config' => "{$this->tmp}/config", 'dynamix' => "{$this->tmp}/dynamix.cfg", 'jobs' => [], 'mover' => false, 'backup_next' => time() + 86400, 'syslog' => "{$this->tmp}/syslog", 'kstat' => "{$this->tmp}/kstat"] + $this->lab->paths();
    }

    /** A disk: its table's two ends ([start, end]), its partitions as the kernel knows them [[number, first byte, bytes], …], at $dev (nvme0n1: nvme0n1p1) */
    public function disk(string $dev, array $ends, array $parts, string $byid = '', int $size = HIPPO_T_SIZE, int $sector = 512): void
    {
        $f = "{$this->tmp}/dev/$dev";
        $h = fopen($f, 'w');
        ftruncate($h, $size);
        fwrite($h, $ends[0]);
        fseek($h, $size - HIPPO_MIB);
        fwrite($h, $ends[1]);
        fclose($h);
        $this->at[$dev] = [$f, 0];
        $this->kernel($dev, $parts, $size, $sector);
        if ($byid !== '') {
            @unlink("{$this->tmp}/byid/$byid");            // PHP makes a link through one that is there already: outside this folder, in the end in the server's own /
            symlink("../../$dev", "{$this->tmp}/byid/$byid");
        }
    }

    /** What the kernel knows of a disk (RAM) */
    public function kernel(string $dev, array $parts, int $size = HIPPO_T_SIZE, int $sector = 512): void
    {
        $dir = "{$this->tmp}/lab/block/$dev";
        is_dir($dir) && exec('rm -rf ' . escapeshellarg($dir));
        @mkdir("$dir/queue", 0700, true);
        file_put_contents("$dir/size", (string) intdiv($size, 512));
        file_put_contents("$dir/queue/logical_block_size", (string) $sector);
        foreach ($parts as [$n, $first, $bytes]) {
            $p = $dev . (ctype_digit(substr($dev, -1)) ? 'p' : '') . $n;
            @mkdir("$dir/$p", 0700, true);
            foreach (['partition' => $n, 'start' => intdiv($first, 512), 'size' => intdiv($bytes, 512)] as $k => $v) {
                file_put_contents("$dir/$p/$k", (string) $v);
            }
            $this->at[$p] = ["{$this->tmp}/dev/$dev", $first];
        }
    }

    /** The array's own device of disk N, over the partition that begins at $first of $dev */
    public function md(int $n, string $dev, int $first, int $bytes): void
    {
        @mkdir("{$this->tmp}/lab/block/md{$n}p1", 0700, true);
        file_put_contents("{$this->tmp}/lab/block/md{$n}p1/size", (string) intdiv($bytes, 512));
        $this->at["md{$n}p1"] = ["{$this->tmp}/dev/$dev", $first];
    }

    public function write(string $dev, int $at, string $bytes): void
    {
        [$f, $from] = $this->at[$dev];
        $h = fopen($f, 'r+');
        fseek($h, $from + $at);
        fwrite($h, $bytes);
        fclose($h);
    }

    /** disks.ini and var.ini as they are from now on */
    public function ini(array $disks, array $var = []): void
    {
        file_put_contents("{$this->tmp}/lab/disks.ini", diskstateIniText($disks));
        $var += ['fsState' => 'Started', 'mdState' => 'STARTED', 'startMode' => 'Normal'];
        file_put_contents("{$this->tmp}/lab/var.ini", implode('', array_map(fn ($k, $v) => "$k=\"$v\"\n", array_keys($var), $var)));
    }

    /** What wipefs finds on a device: a LUKS header by its own uuid, and nothing else then; else the marks set for it, where there is more than zeros */
    private function found(string $dev, callable $read): array
    {
        $luks = array_filter([0 => "LUKS\xba\xbe", 16384 => "SKUL\xba\xbe"], fn (string $magic, int $at): bool => $read($at, 6)[1] === $magic, ARRAY_FILTER_USE_BOTH);
        return $luks ? array_map(fn (int $at): array => [$at, 6, rtrim($read($at + 168, 40)[1], "\0")], array_keys($luks))
            : array_values(array_filter($this->marks[$dev] ?? [], fn (array $m): bool => trim($read($m[0], $m[1])[1], "\0") !== ''));
    }

    public function ask(string $what, string $dev, array $with, array $words): array
    {
        $this->asked[] = "$what $dev";
        isset($this->open["$what $dev"]) && $this->open["$what $dev"]();
        if (isset($this->say[$dev][$what])) {
            return $this->say[$dev][$what];
        }
        [$f, $from] = $this->at[$dev] ?? ['', 0];
        $read = fn (int $at, int $n): array => $f === '' ? [1, ''] : [0, (string) file_get_contents($f, false, null, $from + $at, $n)];
        return match ($what) {
            'start' => $read(0, (int) ($with['n'] ?? 1) * HIPPO_MIB),
            'spot'  => (int) $with['n'] % 4096 === 0 ? $read((int) $with['at'], (int) $with['n']) : [1, ''],              // past the cache a disk of 4096-byte sectors gives no less
            'table' => [0, "label: made up\ndevice: /dev/$dev\n"],
            'marks' => [0, (string) json_encode(['signatures' => array_map(fn (array $m): array => ['offset' => sprintf('0x%x', $m[0]), 'length' => (string) $m[1], 'type' => $m[3] ?? 'x', 'uuid' => $m[2]], $this->found($dev, $read))])],
            default => [0, ''],
        };
    }

    /** The examination, run through here: its exit code; what was asked stands in $asked */
    public function exam(array $args = [], array $patients = [], ?callable $hired = null, ?callable $folders = null): int
    {
        $this->asked = [];
        return hippoExamJob($args, $this->paths(), fn (): array => ['patients' => $patients], $hired ?? fn (): bool => true, $folders ?? function (): void { $this->asked[] = 'folders'; });
    }

    public function entry(string $id): ?array
    {
        return hippoFile()['disks'][$id] ?? null;
    }
}

/** A small server: a parity disk, an array disk with an MBR of Unraid's, a ZFS pool of two — one of them with its table 4 MiB in */
function hippoBenchServer(HippoBench $b, array $over = []): array
{
    $part = [[1, 64 * 512, HIPPO_T_SIZE - 64 * 512]];
    $far = [[1, 2048 * 512, HIPPO_T_SIZE - 4096 * 512]];
    $b->disk('sdb', hippoMakeMbr(64, 131008, 'par0'), $part, 'ata-MODEL_SERIAL-parity');
    $b->disk('sdc', hippoMakeMbr(64, 131008, 'dat1'), $part, 'ata-MODEL_SERIAL-disk1');
    $b->md(1, 'sdc', 64 * 512, HIPPO_T_SIZE - 64 * 512);
    $b->disk('sdh', hippoMakeGpt([[2048, 129023]], id: 'tank'), $far, 'ata-MODEL_SERIAL-tank');
    $b->disk('sdi', hippoMakeGpt([[2048, 129023]], id: 'tank2'), $far, 'ata-MODEL_SERIAL-tank2');
    $b->write('md1p1', 0, 'XFSB');
    $b->marks['md1p1'] = [[0, 4, '11111111-2222-3333-4444-555555555555']];
    foreach (['sdh1', 'sdi1'] as $p) {
        $b->write($p, 126976, "\x0c\xb1\xba\0\0\0\0\0");
        $b->marks[$p] = [[126976, 8, '7777777777777777777']];
    }
    $d = fn (string $n, string $dev, string $type, array $more = []): array => $more + ['name' => $n, 'device' => $dev, 'id' => "MODEL_SERIAL-$n", 'idSb' => "MODEL_SERIAL-$n", 'deviceSb' => "{$dev}1", 'size' => '65536', 'rotational' => '1',
        'spundown' => '0', 'status' => 'DISK_OK', 'numErrors' => '0', 'type' => $type, 'transport' => 'ata'];
    return array_replace_recursive(['parity' => $d('parity', 'sdb', 'Parity'), 'disk1' => $d('disk1', 'sdc', 'Data', ['fsType' => 'xfs', 'fsStatus' => 'Mounted']),
        'tank' => $d('tank', 'sdh', 'Cache', ['fsType' => 'zfs', 'fsStatus' => 'Mounted', 'uuid' => '7777777777777777777']), 'tank2' => $d('tank2', 'sdi', 'Cache')], $over);
}

/** A partition table from its raw bytes: what a kernel would take, nothing else — and the same bytes again out of the file */
function testHippoTable(): void
{
    [$a, $z] = hippoMakeGpt([[2048, 129023]]);
    $t = hippoTable($a, $z, HIPPO_T_SIZE, 512);
    same('hippo table: a GPT: its partition in bytes, its list whole, its copy at the end', ['gpt', [[1, 1048576, 65011712]], true, HIPPO_T_SIZE - 33 * 512], [$t['label'] ?? null, $t['parts'] ?? null, ($t['keep'] ?? 0) >= 34 * 512, $t['tail'] ?? null]);
    foreach (['its header' => 512 + 40, 'its list' => 1024 + 33, 'the mark at the end of the first sector' => 510] as $what => $at) {
        same("hippo table: a GPT with one byte wrong in $what is none: no kernel would find the partition by it", null, hippoTable(substr_replace($a, chr(ord($a[$at]) ^ 1), $at, 1), $z, HIPPO_T_SIZE, 512));
    }
    $x = hippoTable($a, substr_replace($z, 'x', -20, 1) . '', HIPPO_T_SIZE, 512);
    $y = hippoTable($a, substr_replace($z, 'x', -512 + 24, 1), HIPPO_T_SIZE, 512);
    same('hippo table: its copy at the end broken: the table holds, the copy isn\'t kept', [$t['key'], null], [$y['key'] ?? null, $y['tail'] ?? null]);
    same('hippo table: … a byte behind the header there is nobody\'s', $t['tail'], $x['tail'] ?? null);
    [$b, $zb] = hippoMakeGpt([[2048, 129023]], id: 'two');
    same('hippo table: another disk\'s table with the partition at the same place is another one', false, $t['key'] === (hippoTable($b, $zb, HIPPO_T_SIZE, 512)['key'] ?? null));
    [$c, $zc] = hippoMakeGpt([[256, 16127]], sector: 4096);
    same('hippo table: sectors of 4096: counted in those', [[1, 1048576, 65011712]], hippoTable($c, $zc, HIPPO_T_SIZE, 4096)['parts'] ?? null);
    [$d, $zd] = hippoMakeGpt([[2048, 200000]]);
    same('hippo table: a partition that reaches beyond the disk: none', null, hippoTable($d, $zd, HIPPO_T_SIZE, 512));

    [$m, $e] = hippoMakeMbr(64, 131008);
    $u = hippoTable($m, $e, HIPPO_T_SIZE, 512);
    same('hippo table: Unraid\'s MBR: the 32 KiB before the partition, nothing at the end', ['mbr', [[1, 32768, 67076096]], 32768, null], $u === null ? null : [$u['label'], $u['parts'], $u['keep'], $u['tail']]);
    same('hippo table: … other boot code in front of it: the same table', $u['key'], hippoTable(substr_replace($m, 'boot code', 0, 9), $e, HIPPO_T_SIZE, 512)['key'] ?? null);
    same('hippo table: an empty one, zeros, too little read, too small a disk: none', [null, null, null, null], [hippoTable(hippoMakeMbr(0, 0)[0], $e, HIPPO_T_SIZE, 512), hippoTable(str_repeat("\0", HIPPO_MIB), $e, HIPPO_T_SIZE, 512),
        hippoTable(substr($m, 0, 4096), $e, HIPPO_T_SIZE, 512), hippoTable($m, $e, HIPPO_MIB, 512)]);

    $k = hippoTableKeep($t, $a, $z, HIPPO_T_SIZE, 'words', 5);
    same('hippo table: kept and unpacked again: both ends byte for byte', [substr($a, 0, $t['keep']), substr($z, -33 * 512)], hippoTableRaw($k, HIPPO_T_SIZE));
    same('hippo table: a copy that isn\'t whole is none', [null, null], [hippoTableRaw(['raw' => substr($k['raw'], 0, -40)] + $k, HIPPO_T_SIZE), hippoTableRaw(['keep' => $k['keep'] + 512] + $k, HIPPO_T_SIZE)]);
}

/** The kernel's partitions as hippoKernel() tells them: of an entry's table those that begin at these bytes, and any other one as it comes */
function hippoTestKernel(array $e, array $starts): array
{
    $out = [];
    foreach ($starts as $i => $start) {
        $p = array_values(array_filter($e['table']['parts'] ?? [], fn (array $p): bool => $p[1] === $start))[0] ?? [10 + $i, $start, 4096];
        $out[$p[0]] = ['start' => $start, 'size' => $p[2]];
    }
    return $out;
}

/** An accident never takes the good copy with it — and what the user did on purpose isn't one */
function testHippoFileKeeps(): void
{
    $day = 86400;
    $now = 1800000000;
    $far = 2048 * 512;
    [$a, $z] = hippoMakeGpt([[2048, 129023]]);
    $r = fn (?array $ends, array $more = []): array => $more + ['name' => 'tank', 'place' => 'pool', 'pool' => 'tank', 'id' => 'S', 'byid' => 'ata-S', 'size' => HIPPO_T_SIZE, 'sector' => 512, 'fs' => 'zfs', 'luks' => false, 'md' => null,
        'part' => 1, 'psize' => 1, 'uuid' => '77', 'marks' => [[0, 'aa']], 'table' => $ends === null ? null : hippoTable($ends[0], $ends[1], HIPPO_T_SIZE, 512), 'start' => $ends[0] ?? '', 'end' => $ends[1] ?? '', 'text' => 't',
        'used' => $far, 'mounted' => true, 'boot' => 'boot-1'];
    $good = hippoFileTake(null, $r([$a, $z]), $now);
    same('hippo file: the first examination: the table is the good one', [true, null, null, []], [is_array($good['table']), $good['new'], $good['gone'], $good['was']]);
    $e = hippoFileTake($good, $r([$a, $z]), $now + $day);
    same('hippo file: … the same again: known since then, last seen now', [$now, $now + $day, []], [$e['table']['t'], $e['table']['last'], $e['was']]);

    $gone = hippoFileTake($e, $r(null, ['uuid' => '', 'marks' => []]), $now + 2 * $day);
    same('hippo file: the table is gone: the good copy stays, with its mark and since when', [$good['table']['raw'], [[0, 'aa']], '77', $now + 2 * $day, 'boot-1'], [$gone['table']['raw'], $gone['marks'], $gone['uuid'], $gone['gone']['t'], $gone['gone']['boot']]);
    $late = hippoFileTake($gone, $r(null), $now + 90 * $day);
    same('hippo file: … three months and many examinations later still, since the first', [$good['table']['raw'], $now + 2 * $day], [$late['table']['raw'], $late['gone']['t']]);
    same('hippo file: … written back: as before', [$good['table']['key'], null], (fn ($x) => [$x['table']['key'], $x['gone']])(hippoFileTake($gone, $r([$a, $z]), $now + 3 * $day)));

    // a foreign tool put a new one over it, while the server still runs from the old partition
    $strange = hippoMakeGpt([[34, 129023]], id: 'foreign');
    $x = hippoFileTake($e, $r($strange), $now + 2 * $day);
    same('hippo file: a new table without the partition the server works with: gone, not «another one»', [$good['table']['key'], true, null], [$x['table']['key'], is_array($x['gone']), $x['new']]);
    $other = hippoMakeGpt([[2048, 129023]], id: 'other');
    $x = hippoFileTake($e, $r($other, ['leads' => 'else']), $now + 2 * $day);
    same('hippo file: another table, nobody knows whose: the good one stays, the other beside it', [$good['table']['key'], $now + 2 * $day, null], [$x['table']['key'], $x['new']['t'], $x['gone']]);
    // a third one
    $third = fn (bool $up): array => hippoFileTake($x, $r(hippoMakeGpt([[8192, 129023]], id: 'third'), ['used' => null, 'uuid' => '', 'marks' => [], 'leads' => 'else', 'mounted' => $up]), $now + 3 * $day);
    $shut = $third(false);
    same('hippo file: … a third table the disk can\'t be mounted with: it takes nobody\'s place, and the page goes on saying that something is other than it was', [$good['table']['key'], $x['new']['key'], [], 'changed'],
        [$shut['table']['key'], $shut['new']['key'], array_column($shut['was'], 'key'), hippoFileStands($shut, null, '', $now + 90 * $day)]);
    same('hippo file: … the server works with the third: the second stays kept behind it', [$good['table']['key'], true, [$x['new']['key']]], (fn (array $y): array => [$y['table']['key'], $y['new']['key'] !== $x['new']['key'], array_column($y['was'], 'key')])($third(true)));
    same('hippo file: … «That was me»: it holds, the one before it stays kept', [$x['new']['key'], [$good['table']['key']], null], (fn ($m) => [$m['table']['key'], array_column($m['was'], 'key'), $m['new']])(hippoFileMine($x)));
    $y = hippoFileTake($x, $r($other, ['leads' => 'else']), $now + 31 * $day);
    same('hippo file: … nothing said for less than a month: as it was; for longer: it holds, the good one still kept behind it', [$good['table']['key'], $x['new']['key'], [$good['table']['key']]],
        [$y['table']['key'], ($z = hippoFileTake($y, $r($other, ['leads' => 'else']), $now + 33 * $day))['table']['key'], array_column($z['was'], 'key')]);
    // no table ever read, the server ran from its fourth partition: known where that is, whatever the kernel finds later
    $four = hippoFileTake(null, $r(null, ['part' => 4, 'psize' => 5000]), $now);
    $lies = fn (array $more): array => (fn (array $x): array => [$x['part'], $x['psize'], $x['uuid'], $x['marks'], $x['fs']])(hippoFileTake($four, $more + $r(null, ['mounted' => false, 'used' => null, 'boot' => 'boot-2']), $now + $day));
    same('hippo file: no table from the first look on: where the data lay stays, no partition known any more, another one, or the same with nothing left in it', array_fill(0, 3, [4, 5000, '77', [[0, 'aa']], 'zfs']),
        [$lies(['part' => 0, 'psize' => 0, 'uuid' => '', 'marks' => null, 'fs' => '']), $lies(['part' => 1, 'psize' => 700, 'uuid' => '88', 'marks' => [[9, 'bb']], 'fs' => 'xfs']), $lies(['part' => 4, 'psize' => 5000, 'uuid' => '', 'marks' => [], 'fs' => ''])]);
    // where its data lay: what the kernel makes of a foreign table, or of none, is not it
    $d = fn (?array $ends, array $more): array => $r($ends, $more + ['name' => 'disk1', 'place' => 'data', 'pool' => null, 'part' => 1]);
    $data = hippoFileTake(null, $d(hippoMakeGpt([[2048, 129023]]), ['md' => 'md1p1', 'psize' => 65011712]), $now);
    $lay = fn (array $x): array => [$x['md'], $x['part'], $x['psize']];
    same('hippo file: … where its data lay stays with it: the table gone, another one there, no device any more', [['md1p1', 1, 65011712], ['md1p1', 1, 65011712]],
        [$lay(hippoFileTake($data, $d(null, ['md' => null, 'psize' => 0]), $now + $day)), $lay(hippoFileTake($data, $d($other, ['md' => 'md1p1', 'part' => 2, 'psize' => 1000]), $now + $day))]);
    same('hippo file: … on purpose: where it lies now', ['md1p1', 1, 70000000], $lay(hippoFileTake($data, $d($other, ['md' => 'md1p1', 'psize' => 70000000, 'uuid' => '88', 'named' => '88']), $now + $day)));
    // the good one and HIPPO_WAS before it, none twice
    $m = $good;
    foreach (['b', 'c', 'd', 'e', 'f', 'g', 'h', 'f'] as $i => $id) {
        $m = hippoFileMine(hippoFileTake($m, $r(hippoMakeGpt([[2048, 129023]], id: $id)), $now + $i * $day));
    }
    same('hippo file: the good table and the last five before it, none twice', [5, 6], [count($m['was']), count(array_unique([$m['table']['key'], ...array_column($m['was'], 'key')]))]);

    // on purpose
    $meant = fn (array $ends, array $more, ?array $was = null): string => hippoTableIs($was ?? $e, hippoTable($ends[0], $ends[1], HIPPO_T_SIZE, 512), $r($ends, $more));
    same('hippo file: meant: a new file system mounted from it, another place in Unraid, the partition grown under the same file system', ['meant', 'meant', 'meant'],
        [$meant($other, ['uuid' => '88', 'named' => '88']), $meant($other, ['place' => 'data', 'pool' => null]), $meant(hippoMakeGpt([[2048, 129500]], id: 'other'), [])]);
    same('hippo file: … not meant: the same with nothing mounted; the partition smaller than it was', ['changed', 'changed'], [$meant($other, ['uuid' => '88', 'named' => '88', 'mounted' => false]), $meant(hippoMakeGpt([[2048, 90000]], id: 'other'), [])]);
    same('hippo file: … nor: the pool is mounted, but Unraid names another file system for it (this disk is not part of it); at another place that isn\'t mounted; in another pool that runs without it', ['changed', 'changed', 'changed'],
        [$meant($other, ['uuid' => '88', 'named' => '77']), $meant($other, ['place' => 'data', 'pool' => null, 'mounted' => false]), $meant($other, ['pool' => 'other', 'uuid' => '88', 'named' => '99'])]);
    same('hippo file: a disk that never had a table and nothing runs from: nothing to say', 'none', hippoTableIs(null, null, ['used' => null] + $r(null)));
    // a half broken copy never takes a whole one's place
    $half = hippoFileTake($e, $r([$a, str_repeat("\0", HIPPO_MIB)]), $now + 2 * $day);
    same('hippo file: the second half on the disk broken: the copy in the file stays whole', $good['table']['raw'], $half['table']['raw']);
}

/**
 * The one rule of the disk file: what is good is replaced only by something whole that surely belongs there, or on the user's word — for the file system's mark, for all that goes with a table, for a
 * disk nobody can tell for sure; and what the data folder lost comes back from the flash
 */
function testHippoFileRule(): void
{
    $day = 86400;
    $now = 1800000000;
    [$a, $z] = hippoMakeGpt([[2048, 129023]]);
    $r = fn (array $more = [], ?array $ends = null): array => $more + ['name' => 'tank', 'place' => 'pool', 'pool' => 'tank', 'mates' => 1, 'id' => 'S', 'byid' => 'ata-S', 'size' => HIPPO_T_SIZE, 'sector' => 512, 'fs' => 'zfs', 'luks' => false, 'md' => null,
        'part' => 1, 'psize' => 65011712, 'uuid' => '77', 'named' => '77', 'marks' => [[1000, 'aa'], [2000, 'aa']], 'table' => hippoTable(($ends ?? [$a, $z])[0], ($ends ?? [$a, $z])[1], HIPPO_T_SIZE, 512), 'start' => ($ends ?? [$a, $z])[0], 'end' => ($ends ?? [$a, $z])[1],
        'text' => 't', 'used' => 1048576, 'mounted' => true, 'boot' => 'boot-1'];
    $good = hippoFileTake(null, $r(), $now);
    $has = fn (array $e): array => [$e['uuid'], count($e['marks']), $e['fs'], $e['mark'] === null ? null : $e['mark']['uuid']];
    same('hippo rule: the first mark', ['77', 2, 'zfs', null], $has($good));
    same('hippo rule: the same file system with one of its marks gone; with none: the good ones stay, and it is said', [['77', 2, 'zfs', '77'], 'mark', ['77', 2, 'zfs', ''], 'mark'],
        (function () use ($good, $r, $has, $now, $day): array {
            $x = hippoFileTake($good, $r(['marks' => [[2000, 'aa']]]), $now + $day);
            $y = hippoFileTake($good, $r(['marks' => [], 'uuid' => '']), $now + $day);
            return [$has($x), hippoFileStands($x, hippoTestKernel($x, [1048576]), 'boot-1', $now + $day), $has($y), hippoFileStands($y, hippoTestKernel($y, [1048576]), 'boot-1', $now + $day)];
        })());
    $strange = ['uuid' => '88', 'fs' => 'xfs', 'marks' => [[0, 'bb']]];
    $x = hippoFileTake($good, $r($strange), $now + $day);
    same('hippo rule: another file system\'s mark while Unraid still names the old one: beside it, not in its place — a year later too, and since the first day', [['77', 2, 'zfs', '88'], ['77', 2, 'zfs', '88'], $now + $day],
        [$has($x), $has($y = hippoFileTake($x, $r(['boot' => 'boot-2'] + $strange), $now + 365 * $day)), $y['mark']['t']]);
    same('hippo rule: … Unraid works with that one: it holds; … the good one is back: as if nothing had been', [['88', 1, 'xfs', null], ['77', 2, 'zfs', null]], [$has(hippoFileTake($x, $r(['named' => '88'] + $strange), $now + 2 * $day)), $has(hippoFileTake($x, $r(), $now + 2 * $day))]);
    same('hippo rule: … «That was me»: it holds', ['88', 1, 'xfs', null], $has(hippoFileMine($x)));
    same('hippo rule: the disk doesn\'t answer for its marks: nothing is said, nothing given up', [['77', 2, 'zfs', null], 'ok'], [$has($q = hippoFileTake($good, $r(['marks' => null, 'uuid' => '']), $now + $day)), hippoFileStands($q, hippoTestKernel($q, [1048576]), 'boot-1', $now + $day)]);
    // an array disk: Unraid names no uuid, and «mounted» may still be the file system from before
    $disk = ['name' => 'disk1', 'place' => 'data', 'pool' => null, 'md' => 'md1p1', 'named' => ''];
    $data = hippoFileTake(null, $r($disk), $now);
    $x = hippoFileTake($data, $r($strange + $disk), $now + $day);
    same('hippo rule: an array disk formatted while it is mounted: beside it — the server was started since and mounted it: it holds; started, not mounted: still not', [['77', 2, 'zfs', '88'], ['88', 1, 'xfs', null], ['77', 2, 'zfs', '88']],
        [$has($x), $has(hippoFileTake($x, $r(['boot' => 'boot-2'] + $strange + $disk), $now + 2 * $day)), $has(hippoFileTake($x, $r(['boot' => 'boot-2', 'mounted' => false] + $strange + $disk), $now + 2 * $day))]);

    // with a table goes what belongs to it
    $other = hippoMakeGpt([[2048, 100000]], id: 'other');
    $x = hippoFileTake($good, $r(['psize' => 50000000, 'byid' => 'usb-S', 'size' => HIPPO_T_SIZE - 4096, 'sector' => 4096] + $strange, $other), $now + $day);
    same('hippo rule: another table: the size of the partition, the marks, the disk\'s name and size stay those of the good one', [65011712, '77', 2, 'ata-S', HIPPO_T_SIZE, 512], [$x['psize'], $x['uuid'], count($x['marks']), $x['byid'], $x['size'], $x['sector']]);
    $m = hippoFileMine($x);
    same('hippo rule: … «That was me»: all of the new one\'s, none of the old one\'s; that stays kept with what belonged to it', [[50000000, '88', 1], ['77', 2, 65011712], false], [[$m['psize'], $m['uuid'], count($m['marks'])], [$m['was'][0]['with']['uuid'], count($m['was'][0]['with']['marks']), $m['was'][0]['with']['psize']], isset($m['table']['with'])]);
    $l = hippoFileTake($x, $r(['psize' => 50000000] + $strange, $other), $now + 33 * $day);
    same('hippo rule: … nobody said anything for a month: the same', [50000000, '88', '77'], [$l['psize'], $l['uuid'], $l['was'][0]['with']['uuid'] ?? null]);
    $w = hippoFileTake($x, $r(['psize' => 50000000, 'named' => '88', 'boot' => 'boot-2'] + $strange, $other), $now + 2 * $day);
    same('hippo rule: … Unraid works with it: it holds, and here too the one before stays kept with what belonged to it', [50000000, '88', null, ['77', 2, 65011712]],
        [$w['psize'], $w['uuid'], $w['new'], [$w['was'][0]['with']['uuid'] ?? null, count($w['was'][0]['with']['marks'] ?? []), $w['was'][0]['with']['psize'] ?? null]]);
    same('hippo rule: written back, the kernel hasn\'t read it yet: the partition is as big as it was', 65011712, hippoFileTake($good, $r(['psize' => 0]), $now + $day)['psize']);
    $n = hippoFileTake(null, $r(['table' => null]), $now);
    same('hippo rule: no table at the very first look, the server still runs: where it began and how long it is, for whoever has to look for it', ['gone', 1048576, 65011712, null], [hippoFileStands($n, hippoTestKernel($n, [1048576]), 'boot-1', $now), $n['gone']['at'], $n['psize'], $n['table']]);

    // whose entry is over
    $old = ['seen' => $now - HIPPO_FILE_END - 5];
    same('hippo rule: an entry is over: not seen for so long and gone from the server — not one that is still there, one nobody knows the day of, one from a clock that ran ahead', ['A'],
        hippoFileOver(['A' => $old, 'B' => $old, 'C' => ['name' => 'x'], 'D' => ['seen' => $now + 900 * $day], 'E' => ['seen' => $now - 5]], ['B'], $now));

    // the device behind a letter is the disk with this serial, or it isn't touched
    $tmp = hardeningTmp('hippo-byid');
    foreach (['ata-WDC_X1_ABCD1234' => 'sda', 'wwn-0x5000' => 'sda', 'ata-OTHER_9' => 'sdb', 'scsi-35000c500a1b2c3d4' => 'sdc', 'scsi-SSEAGATE_ST8_ZA1' => 'sdc', 'ata-WDC_X1_ABCD12345' => 'sdd'] as $n => $dev) {
        symlink("../../$dev", "$tmp/$n");
    }
    same('hippo rule: by its serial; another disk\'s name is none; SAS: by its world wide name; a serial that only begins alike is none; no serial: none', ['ata-WDC_X1_ABCD1234', '', 'scsi-35000c500a1b2c3d4', '', ''],
        [hippoById('sda', 'WDC_X1_ABCD1234', $tmp), hippoById('sdb', 'WDC_X1_ABCD1234', $tmp), hippoById('sdc', 'ST8_ZA1XXXXX_35000c500a1b2c3d4', $tmp), hippoById('sdd', 'MODEL_ABCD1234', $tmp), hippoById('sdb', '', $tmp)]);
    hardeningRm($tmp);
    $b = new HippoBench(hardeningTmp('hippo-rule'));
    try {
        $ini = hippoBenchServer($b);
        $b->ini($ini);
        $b->exam();
        $was = $b->entry('MODEL_SERIAL-tank');
        // two disks with one serial, as many a USB enclosure says it, and one without any
        $b->ini(array_replace_recursive($ini, ['tank2' => ['id' => 'MODEL_SERIAL-tank', 'idSb' => 'MODEL_SERIAL-tank'], 'parity' => ['id' => '', 'idSb' => '']]));
        $b->exam();
        same('hippo rule: the same serial twice, or none: read none of them, named, and the entry as it was', [[], ['parity', 'tank', 'tank2'], 'partly', $was],
            [preg_grep('/ sd[bhi]1?$/', $b->asked), (function (array $l): array { sort($l); return $l; })(hippoFile()['last']['unsure']), hippoFile()['last']['how'], $b->entry('MODEL_SERIAL-tank')]);
        $twin = readCfg("{$b->tmp}/lab/disks.ini", true);
        same('hippo rule: … and the page has no file for them', ['none', 'none', 'ok'], array_map(fn (string $n): string => hippoFileNow(hippoFile(), $twin, time(), "{$b->tmp}/lab/block")[$n]['state'], ['tank', 'tank2', 'disk1']));
        $b->ini($ini);
        unlink("{$b->tmp}/byid/ata-MODEL_SERIAL-tank");
        symlink('../../sdh', "{$b->tmp}/byid/ata-ANOTHER_DISK");
        $b->exam();
        same('hippo rule: no name with this serial leads to the device: not read, and said', [[], ['tank']], [preg_grep('/ sdh1?$/', $b->asked), hippoFile()['last']['unsure']]);

        // what the data folder lost: from the flash
        $f = readJson("{$b->tmp}/file.json");
        unset($f['disks']['MODEL_SERIAL-disk1']['table']['key']);
        file_put_contents("{$b->tmp}/file.json", jsonEncode($f));
        same('hippo rule: one entry broken in the data folder: that one from the flash, the others stay', [true, null, true], [is_string($b->entry('MODEL_SERIAL-disk1')['table']['key'] ?? null), $b->entry('MODEL_SERIAL-tank2')['flash'] ?? null, $b->entry('MODEL_SERIAL-disk1')['flash'] ?? null]);
        file_put_contents("{$b->tmp}/file.json", '{"v":1,"wake":true,"heads":false,"disks":{}}');
        same('hippo rule: the disk file begun anew, before any examination: what the flash has', [4, true], [count(hippoFile()['disks']), hippoFile()['wake']]);
        $page = hippoFilePage(hippoFile(), hippoFileNow(hippoFile(), $ini, time(), "{$b->tmp}/lab/block"), [], [])['disks'][1];
        same('hippo rule: … on the page as of the day of that copy, not as examined now', $b->entry('MODEL_SERIAL-disk1')['table']['t'], $page['at']);
        $b->exam();
        same('hippo rule: … examined: an entry like any other', null, $b->entry('MODEL_SERIAL-disk1')['flash'] ?? null);
    } finally {
        $b->close();
    }
}

/** What the second reviewer built to see good things lost: each on made-up disks, as an examination goes. «P1» …: his numbers (P8 and P9 need a real disk) */
function testHippoReview210(): void
{
    $u = '12345678-1234-1234-1234-123456789abc';
    $d1 = 'MODEL_SERIAL-disk1';
    $lab = function (callable $do, array $over = []): void {
        $b = new HippoBench(hardeningTmp('hippo-review'));
        try {
            $ini = hippoBenchServer($b, $over);
            $b->ini($ini);
            $do($b, $ini);
        } finally {
            $b->close();
        }
    };
    $luks = ['disk1' => ['fsType' => 'luks:xfs']];
    $holder = fn (HippoBench $b): string => "{$b->tmp}/lab/block/md1p1/holders/dm-0/dm";
    $headed = function (HippoBench $b) use ($u, $d1, $holder): string {      // disk1 encrypted and open, its header kept
        $b->write('md1p1', 0, hippoMakeLuks2($u));
        @mkdir($holder($b), 0700, true);
        file_put_contents($holder($b) . '/uuid', 'CRYPT-LUKS2-' . str_replace('-', '', $u) . "-md1p1\n");
        hippoSetHeads(true);
        $b->exam();
        return hippoHeadFile($d1);
    };

    $lab(function (HippoBench $b, array $ini) use ($d1): void {
        $b->exam();
        unlink("{$b->tmp}/file.json");
        $b->ini(array_replace_recursive($ini, ['disk1' => ['spundown' => '1']]));
        $b->exam();
        same('P1: only the flash left, disk1 asleep: its table stays, in both places', [true, true],
            [is_array($b->entry($d1)['table'] ?? null), isset(readJson("{$b->tmp}/flash/file.json")['disks'][$d1])]);
    });
    $lab(function (HippoBench $b, array $ini) use ($headed, $d1): void {
        $f = $headed($b);
        file_put_contents("{$b->tmp}/file.json", '{broken');
        $b->ini(array_replace_recursive($ini, ['disk1' => ['spundown' => '1']]));
        $b->exam();
        same('P2: the disk file broken: the header stays, it is its disk\'s again, and the switch is still on', [true, true, true], [is_file($f), is_array($b->entry($d1)['head'] ?? null), hippoFile()['heads']]);
        unlink("{$b->tmp}/file.json");
        unlink("{$b->tmp}/flash/file.json");
        $b->exam();
        same('P2: … not on the flash either: it stays all the same', true, is_file($f));
    }, $luks);
    $lab(function (HippoBench $b, array $ini) use ($headed, $d1): void {
        // the data folder came back from a backup made before the pool's disk was there; that one sleeps, or its table is gone by now
        $tank = 'MODEL_SERIAL-tank';
        $f = $headed($b);
        $flash = fn (): array => readJson("{$b->tmp}/flash/file.json")['disks'] ?? [];
        $old = readJson("{$b->tmp}/file.json");
        unset($old['disks'][$tank]);
        $old = ['heads' => false, 'at' => 1000] + $old;
        $back = fn () => file_put_contents("{$b->tmp}/file.json", jsonEncode($old));
        $key = $flash()[$tank]['table']['key'] ?? null;
        $back();
        same('P1b: a disk only the flash knows: the page doesn\'t ask the flash for it', [false, true], [isset(hippoFile()['disks'][$tank]), is_string($key)]);
        hippoSetSchedule(null, false, "{$b->tmp}/office.cron", false);
        same('P1b: … whatever writes the file takes it along: it is in both places, and the rest of the file is the data folder\'s own', [$key, $key, 1000, false],
            [$b->entry($tank)['table']['key'] ?? null, $flash()[$tank]['table']['key'] ?? null, hippoFile()['at'], hippoFile()['heads']]);
        $back();
        $b->ini(array_replace_recursive($ini, ['tank' => ['spundown' => '1']]));
        $b->exam();
        same('P1b: … examined while it sleeps: in both places still', [$key, $key], [$b->entry($tank)['table']['key'] ?? null, $flash()[$tank]['table']['key'] ?? null]);
        $back();
        $b->ini($ini);
        $b->write('sdh', 0, str_repeat("\0", 32768));
        $b->exam();
        same('P1b: … its table gone from the disk: said, and the good one is in both places', [$key, true, $key], [$b->entry($tank)['table']['key'] ?? null, is_array($b->entry($tank)['gone'] ?? null), $flash()[$tank]['table']['key'] ?? null]);
    }, $luks);
    $lab(function (HippoBench $b) use ($headed, $d1): void {
        $f = $headed($b);
        $good = md5((string) file_get_contents($f));
        $b->write('md1p1', 40000, str_repeat("\0", 8192));
        $b->exam();
        same('P3: a key slot destroyed: the good header stays, and it is said', [$good, true], [md5((string) file_get_contents($f)), is_array($b->entry($d1)['torn'] ?? null)]);
    }, $luks);
    $lab(function (HippoBench $b, array $ini): void {
        $b->exam();
        $moved = $ini;
        unset($moved['disk1']);
        $moved['disk3'] = ['name' => 'disk3'] + $ini['disk1'];
        $page = fn (array $ini): string => (string) json_encode(hippoFilePage(hippoFile(), hippoFileNow(hippoFile(), $ini, time(), "{$b->tmp}/lab/block"), [], [])['disks'], JSON_UNESCAPED_SLASHES);
        same('P4: the disk moved to disk3: no block names disk1\'s device', [true, false], [str_contains($page($ini), 'N=1 &&'), str_contains($page($moved), 'N=1 &&')]);
    });
    $lab(function (HippoBench $b, array $ini) use ($headed, $holder, $d1): void {
        $headed($b);
        $b->write('md1p1', 0, str_repeat("\0", 40960));
        $b->exam();
        unlink($holder($b) . '/uuid');
        $b->write('md1p1', 0, 'XFSB');
        $b->ini(array_replace_recursive($ini, ['disk1' => ['fsType' => 'xfs', 'fsStatus' => 'Unmountable: wrong or no file system']]));
        $b->exam();
        same('P5: something without encryption on it, and nothing mounted: still broken, the good header stays', [true, true], [is_array($b->entry($d1)['torn'] ?? null), is_array($b->entry($d1)['head'] ?? null)]);
        $b->ini(array_replace_recursive($ini, ['disk1' => ['fsType' => 'xfs']]));
        $b->exam();
        same('P5: formatted anew without encryption: over, and no header block; the old header is put aside', [null, [], true], [$b->entry($d1)['torn'] ?? null, hippoSheetHead($b->entry($d1)), is_file(hippoHeadFile($d1, true))]);
    }, $luks);
    $lab(function (HippoBench $b): void {
        $b->marks['sdh1'] = array_map(fn (int $at): array => [$at, 8, '7777777777777777777'], [126976, 389120, 500000, 600000]);
        array_map(fn (array $m) => $b->write('sdh1', $m[0], "\x0c\xb1\xba\0\0\0\0\0"), $b->marks['sdh1']);
        $b->exam();
        $b->marks['sdh1'] = array_slice($b->marks['sdh1'], 2);
        $b->exam();
        same('P6: two of four marks gone: all four stay in the file', 4, count($b->entry('MODEL_SERIAL-tank')['marks']));
    });
    $lab(function (HippoBench $b): void {
        $id = 'MODEL_SERIAL-tank';
        $b->exam();
        $size = $b->entry($id)['psize'];
        $b->write('sdh', 0, str_repeat("\0", 17408));
        $b->kernel('sdh', []);
        $b->exam();
        $b->exam();
        same('P10a: the table gone, examined twice: the size stays', $size, $b->entry($id)['psize']);
        $b->write('sdh', 0, hippoMakeGpt([[2048, 129023]], id: 'tank')[0]);
        $b->exam();
        same('P10: written back, the kernel doesn\'t know it yet: the size stays, the mark\'s blocks too', [$size, true], [$b->entry($id)['psize'], hippoSheetMarks($b->entry($id)) !== []]);
        same('P10: … its mark couldn\'t be read: nobody says it is missing', null, $b->entry($id)['mark']);
        $b->write('sdh1', 126976, str_repeat("\0", 8));
        $b->kernel('sdh', [[1, 2048 * 512, HIPPO_T_SIZE - 4096 * 512]]);
        $b->exam();
        same('P10: … the kernel knows the partition again, and there is none: it is', [], $b->entry($id)['mark']['marks'] ?? null);
    });
    $lab(function (HippoBench $b, array $ini): void {
        $id = 'MODEL_SERIAL-tank';
        $b->exam();
        $b->write('sdh', 0, hippoMakeGpt([[2048, 129023]], id: 'other')[0]);
        $b->write('sdh', HIPPO_T_SIZE - HIPPO_MIB, hippoMakeGpt([[2048, 129023]], id: 'other')[1]);
        $b->write('sdh1', 0, 'XFSB');
        $b->marks['sdh1'] = [[0, 4, '88']];
        $b->ini(array_replace_recursive($ini, ['tank' => ['fsStatus' => 'Unmountable: wrong or no file system']]));
        $b->exam();
        same('P11: another table with another file system: the sheet still has the good one\'s mark', true, str_contains((string) json_encode(hippoSheetMarks($b->entry($id))), '126976'));
        hippoFileChange(fn (array $f): array => ['disks' => [$id => hippoFileMine($f['disks'][$id])] + $f['disks']] + $f);
        same('P11: … «That was me»: the sheet doesn\'t offer the old file system\'s mark', false, str_contains((string) json_encode(hippoSheetMarks($b->entry($id))), '126976'));
    });
}

/** How a table stands between two examinations: from the kernel's memory, without a disk being asked — and does what is on it still run */
function testHippoFileStands(): void
{
    $now = 1800000000;
    $e = ['table' => ['parts' => [[1, 32768, 100]], 'key' => 'k'], 'new' => null, 'gone' => null];
    $k = fn (array $e, array $starts): array => hippoTestKernel($e, $starts);
    $gone = ['gone' => ['t' => $now - 100, 'boot' => 'boot-1']] + $e;
    same('hippo stands: never examined; fine; the kernel finds no partition on it: gone, examined or not; the disk isn\'t there: as last seen', ['none', 'ok', 'gone', 'ok'],
        [hippoFileStands(['table' => null], $k(['table' => null], [32768]), 'boot-1', $now), hippoFileStands($e, $k($e, [32768]), 'boot-1', $now), hippoFileStands($e, $k($e, []), 'boot-1', $now), hippoFileStands($e, null, 'boot-1', $now)]);
    same('hippo stands: found gone: gone, though the kernel remembers it; … restarted and there again: fine; restarted, another partition: gone', ['gone', 'ok', 'gone'],
        [hippoFileStands($gone, $k($gone, [32768]), 'boot-1', $now), hippoFileStands($gone, $k($gone, [32768]), 'boot-2', $now), hippoFileStands($gone, $k($gone, [1048576]), 'boot-2', $now)]);
    $new = ['new' => ['t' => $now - 5 * 86400, 'leads' => 'else']] + $e;
    same('hippo stands: another one: said — for HIPPO_SPLIT days', ['changed', 'ok'], [hippoFileStands($new, $k($new, [32768]), 'b', $now), hippoFileStands($new, $k($new, [32768]), 'b', $now + 40 * 86400)]);
    // several partitions: only the one the data lies in says that it is back
    $four = ['table' => ['parts' => [[1, 32768, 100], [4, 900000, 100]], 'key' => 'k'], 'part' => 4] + $gone;
    same('hippo stands: found gone, restarted, and only what lies beside the data is there again: still gone; its own partition too: fine; nobody knows which is its own: all of them', ['gone', 'ok', 'gone'],
        [hippoFileStands($four, $k($four, [32768]), 'boot-2', $now), hippoFileStands($four, $k($four, [32768, 900000]), 'boot-2', $now), hippoFileStands(['part' => 0] + $four, $k(['part' => 0] + $four, [32768]), 'boot-2', $now)]);
    // proven on 7.4.1: an array disk goes on through md though the kernel's partition is gone, a pool's disk only from the kernel's memory
    $runs = fn (string $type, string $fs, array $starts): bool => hippoStillRuns($e, ['type' => $type, 'fsStatus' => $fs], $starts);
    same('hippo stands: does it still run: an array disk that is mounted, also without the kernel\'s partition; not mounted: no', [true, false], [$runs('Data', 'Mounted', []), $runs('Data', 'Unmountable: wrong or no file system', [])]);
    same('hippo stands: … a pool\'s disk while the kernel remembers its partition, mounted or not; a parity disk: nothing is said', [true, false, false], [$runs('Cache', 'Mounted', [32768]), $runs('Cache', 'Mounted', []), $runs('Parity', '', [32768])]);
}

/** The header of an encrypted disk: whole or not kept, a deleted key not kept with it, never on the flash, and a broken one never over the good one */
function testHippoHeads(): void
{
    $u = '12345678-1234-1234-1234-123456789abc';
    foreach (['LUKS2' => hippoMakeLuks2($u), 'LUKS1' => hippoMakeLuks1($u)] as $v => $bytes) {
        $h = hippoHead($bytes);
        same("hippo heads: $v: known by its uuid", $u, $h['uuid'] ?? null);
        $lean = hippoHeadLean($bytes, $h);
        same("hippo heads: $v: kept as long as it is, the key slot in it, a deleted key's rest not", [$h['bytes'], true, false], [strlen($lean), str_contains($lean, str_repeat('k', 30000)), str_contains($lean, 'OLD KEY')]);
        same("hippo heads: $v: … and read again the same header", [$u, $h['used']], [hippoHead($lean)['uuid'] ?? null, hippoHead($lean)['used'] ?? null]);
        same("hippo heads: $v: only its beginning read: how much more it takes", true, (hippoHead(substr($bytes, 0, $v === 'LUKS2' ? 16384 : 4096))['need'] ?? 0) > 4096);
    }
    $l = hippoMakeLuks2($u);
    same('hippo heads: LUKS2 with a byte wrong in either copy, or without its beginning: not whole', [null, null, null], [hippoHead(substr_replace($l, 'x', 5000, 1)), hippoHead(substr_replace($l, 'x', 16384 + 5000, 1)), hippoHead(str_repeat("\0", 4096) . substr($l, 4096))]);
    $mine = array_diff_key(hippoHead($l), ['used' => 1]);
    $strange = ['uuid' => 'ffffffff-1234-1234-1234-123456789abc'] + $mine;
    $slot = array_diff_key(hippoHead(hippoMakeLuks2($u, 'x')), ['used' => 1]);
    $newer = array_diff_key(hippoHead(hippoMakeLuks2($u, 'x', 4)), ['used' => 1]);
    same('hippo heads: a new password changes the header itself, a slot overwritten doesn\'t', [true, true, false, false], [$slot['core'] === $mine['core'], $slot['slots'] !== $mine['slots'], $newer['core'] === $mine['core'], $newer['slots'] === $mine['slots']]);
    same('hippo heads: stored: the first one, the same disk\'s, another one the server has opened the disk with', ['store', 'store', 'store'], [hippoHeadIs(null, $mine, null), hippoHeadIs($mine, $mine, null), hippoHeadIs($mine, $strange, $strange['uuid'])]);
    same('hippo heads: broken: none where one was, or while the disk is open, or where one was ever seen; only the slots are others — unless the server has opened it with them; never one: nothing', ['torn', 'torn', 'torn', 'torn', 'store', 'none'],
        [hippoHeadIs($mine, null, null), hippoHeadIs(null, null, $u), hippoHeadIs(null, null, null, true), hippoHeadIs($mine, $slot, $u), hippoHeadIs($mine, $slot, $u, true, true), hippoHeadIs(null, null, null)]);
    same('hippo heads: a whole one of another disk is never «broken»: the disk closed; open with the good one still; none kept', ['other', 'other', 'other'], [hippoHeadIs($mine, $strange, null), hippoHeadIs($mine, $strange, $u), hippoHeadIs(null, $strange, $u)]);
    same('hippo heads: … the header itself changed: stored', 'store', hippoHeadIs($mine, $newer, null));
    // one of LUKS2's two copies broken: the disk still opens
    $one = [substr_replace($l, 'x', 5000, 1), substr_replace($l, 'x', 16384 + 5000, 1), str_repeat("\0", 4096) . substr($l, 4096)];
    same('hippo heads: one of the two copies whole: known by it, with the same key slots; both broken, zeros, a LUKS1 without its beginning: none', [[$u, $u, $u], [true, true, true], [null, null, null]],
        [array_map(fn (string $x): ?string => hippoHeadHalf($x)['uuid'] ?? null, $one), array_map(fn (string $x): bool => hippoHeadHalf($x)['slots'] === $mine['slots'], $one),
         array_map('hippoHeadHalf', [substr_replace($one[0], 'x', 16384 + 5000, 1), str_repeat("\0", HIPPO_MIB), str_repeat("\0", 4096) . substr(hippoMakeLuks1($u), 4096)])]);
    $half = hippoHeadHalf($one[0]);
    same('hippo heads: … no emergency: with the good one kept, without; broken all the same when the key slots are others; another disk\'s stays another\'s', ['half', 'half', 'torn', 'half', 'other', 'other'],
        [hippoHeadIs($mine, null, $u, true, false, $half), hippoHeadIs(null, null, null, false, false, $half), hippoHeadIs($slot, null, $u, true, false, $half), hippoHeadIs($slot, null, $u, true, true, $half),
         hippoHeadIs($strange, null, null, true, false, $half), hippoHeadIs(null, null, $strange['uuid'], true, false, $half)]);

    $b = new HippoBench(hardeningTmp('hippo-heads'));
    try {
        $ini = hippoBenchServer($b, ['disk1' => ['fsType' => 'luks:xfs']]);
        $b->ini($ini);
        $b->write('md1p1', 0, hippoMakeLuks2($u));
        @mkdir("{$b->tmp}/lab/block/md1p1/holders/dm-0/dm", 0700, true);
        file_put_contents("{$b->tmp}/lab/block/md1p1/holders/dm-0/dm/uuid", 'CRYPT-LUKS2-' . str_replace('-', '', $u) . "-md1p1\n");
        $id = 'MODEL_SERIAL-disk1';
        $b->exam();
        same('hippo heads: the switch is off: looked at, nothing of it kept', [true, null, true, false], [$b->entry($id)['luks'], $b->entry($id)['head'] ?? null, is_int($b->entry($id)['whole'] ?? null), is_dir("{$b->tmp}/heads")]);
        $b->write('md1p1', 0, str_repeat("\0", 40960));
        $b->exam();
        same('hippo heads: … broken: known all the same, and still nothing kept', [true, null, false], [is_array($b->entry($id)['torn'] ?? null), $b->entry($id)['head'] ?? null, is_dir("{$b->tmp}/heads")]);
        $b->write('md1p1', 0, hippoMakeLuks2($u));
        hippoSetHeads(true);
        $b->exam();
        $f = hippoHeadFile($id);
        same('hippo heads: on: kept in the data folder, for root alone, and it is the one on the disk', ['0600', $u, '0700'], [substr(sprintf('%o', fileperms($f)), -4), hippoHead((string) gzdecode((string) file_get_contents($f)))['uuid'] ?? null, substr(sprintf('%o', fileperms(dirname($f))), -4)]);
        $flash = (string) file_get_contents("{$b->tmp}/flash/file.json");
        same('hippo heads: … on the flash the tables, no word of a header', [true, false, false], [str_contains($flash, $id), str_contains($flash, '"head"'), str_contains($flash, $u . '","bytes')]);
        same('hippo heads: … for a download: the same bytes', (string) file_get_contents($f), (string) base64_decode(hippoHeadGive('disk1')['data']));
        $good = (string) file_get_contents($f);
        $b->write('md1p1', 0, str_repeat("\0", 40960));
        $b->exam();
        same('hippo heads: it is broken on the disk: the good one stays, and it is said', [$good, true], [(string) file_get_contents($f), is_array($b->entry($id)['torn'])]);
        $b->exam();
        same('hippo heads: … still after the next examination', $good, (string) file_get_contents($f));
        $b->write('md1p1', 0, hippoMakeLuks2($u));
        $b->exam();
        same('hippo heads: … written back: over', null, $b->entry($id)['torn']);
        // another table over it: only where the header should be does «none there» mean anything
        $file = fn (): array => hippoFileNow(hippoFile(), $ini, time(), "{$b->tmp}/lab/block")['disk1'];
        $table = (string) file_get_contents("{$b->tmp}/dev/sdc", false, null, 0, 512);
        $b->write('sdc', 0, substr(hippoMakeMbr(2048, 120000, 'else')[0], 0, 512));
        $b->exam();
        same('hippo heads: another table over it, the server still knows the old one: the header is looked at where it is', ['gone', null], [$file()['state'], $file()['head']]);
        $b->kernel('sdc', [[1, 2048 * 512, 120000 * 512]]);
        $b->md(1, 'sdc', 2048 * 512, 120000 * 512);
        [$marks, $b->marks['md1p1']] = [$b->marks['md1p1'], []];
        $b->exam();
        same('hippo heads: … started since, the partition begins elsewhere: no word of a broken header, the good one stays', ['gone', null, $good], [$file()['state'], $file()['head'], (string) file_get_contents($f)]);
        $b->write('sdc', 0, $table);
        $b->kernel('sdc', [[1, 64 * 512, HIPPO_T_SIZE - 64 * 512]]);
        $b->md(1, 'sdc', 64 * 512, HIPPO_T_SIZE - 64 * 512);
        $b->write('md1p1', 0, str_repeat("\0", 40960));
        $b->write('sdc', 0, substr(hippoMakeMbr(2048, 120000, 'else')[0], 0, 512));
        $b->exam();
        same('hippo heads: … both gone, table and header, before a start: both are said', ['gone', 'gone'], [$file()['state'], $file()['head']]);
        $b->marks['md1p1'] = $marks;
        $b->write('sdc', 0, $table);
        $b->write('md1p1', 0, hippoMakeLuks2($u));
        $b->exam();
        same('hippo heads: … all of it back', ['ok', null], [$file()['state'], $file()['head']]);
        $b->write('md1p1', 0, str_repeat("\0", 4096));
        $b->exam();
        same('hippo heads: only the first of its two copies broken: the good one stays, and it is said as what it is', [$good, true, 'half'],
            [(string) file_get_contents($f), $b->entry($id)['torn']['half'] ?? null, hippoFileNow(hippoFile(), $ini, time(), "{$b->tmp}/lab/block")['disk1']['head']]);
        $b->write('md1p1', 0, str_repeat("\0", 40960));
        $b->exam();
        same('hippo heads: … then the second one too: broken', ['gone', false], [hippoFileNow(hippoFile(), $ini, time(), "{$b->tmp}/lab/block")['disk1']['head'], isset($b->entry($id)['torn']['half'])]);
        $b->write('md1p1', 0, hippoMakeLuks2($u));
        $b->exam();

        // a new password: the header itself is another one, the one before it stays for a while
        $kept = fn (bool $before = false): string => is_file(hippoHeadFile($id, $before)) ? substr((string) gzdecode((string) file_get_contents(hippoHeadFile($id, $before))), 32768, 4) : '';
        $b->write('md1p1', 0, hippoMakeLuks2($u, 'n', 4));
        $b->exam();
        same('hippo heads: a new password: the new header, the one before it put aside, both to download', ['nnnn', 'kkkk', null, true], [$kept(), $kept(true), $b->entry($id)['torn'], str_ends_with(hippoHeadGive('disk1', true)['name'], '.before.img.gz')]);
        $b->exam();
        same('hippo heads: … examined once more, and it is whole: the old one goes', ['nnnn', '', null], [$kept(), $kept(true), $b->entry($id)['before']]);

        // LUKS1 has no checksum: whether the new one is good shows only once the server has opened the disk with it
        $b->write('md1p1', 0, hippoMakeLuks1($u));
        $b->exam();
        $one = hippoMakeLuks1($u);
        $b->write('md1p1', 0, substr_replace($one, "\7", 208 + 9, 1));
        $b->exam();
        $first = md5_file(hippoHeadFile($id, true));
        $b->write('md1p1', 0, substr_replace($one, "\5", 208 + 9, 1));
        $b->exam();
        $b->exam();
        same('hippo heads: LUKS1 changed twice, nothing proved yet: the one put aside first stays', [true, $first, false], [$first !== false, md5_file(hippoHeadFile($id, true)), $b->entry($id)['before']['sure']]);
        $GLOBALS['hippoBoot'] = 'boot-2';
        $b->exam();
        same('hippo heads: … the server has started and opened it: it goes', [false, null], [is_file(hippoHeadFile($id, true)), $b->entry($id)['before']]);

        // only the key slots are others: broken — until the server opens the disk with them
        $b->write('md1p1', 0, hippoMakeLuks2($u));
        $b->exam();
        $b->exam();
        $b->write('md1p1', 0, hippoMakeLuks2($u, 'x'));
        $b->exam();
        same('hippo heads: a key slot overwritten, the header before it whole: the good one stays, and it is said', ['kkkk', true, false], [$kept(), is_array($b->entry($id)['torn']), isset($b->entry($id)['torn']['other'])]);
        $GLOBALS['hippoBoot'] = 'boot-3';
        $b->exam();
        same('hippo heads: … started since, and it opened: that one works; the old one still stays', ['xxxx', 'kkkk', null], [$kept(), $kept(true), $b->entry($id)['torn']]);

        // another disk's header, a whole one
        $strange = 'ffffffff-1234-1234-1234-123456789abc';
        $b->write('md1p1', 0, hippoMakeLuks2($strange, 's'));
        $b->exam();
        $now = hippoFileNow(hippoFile(), $ini, time(), "{$b->tmp}/lab/block")['disk1'];
        same('hippo heads: another\'s header on it, still open with its own: the good one stays, not «broken» but «another»', ['xxxx', true, 'other'], [$kept(), $b->entry($id)['torn']['other'] ?? null, $now['head']]);
        file_put_contents("{$b->tmp}/lab/block/md1p1/holders/dm-0/dm/uuid", 'CRYPT-LUKS2-' . str_replace('-', '', $strange) . "-md1p1\n");
        $b->exam();
        same('hippo heads: … the server opened the disk with that one: the user made it anew', ['ssss', null], [$kept(), $b->entry($id)['torn']]);

        // a header file that can't be read any more is none
        file_put_contents($f, substr((string) file_get_contents($f), 0, 200));
        $b->exam();
        same('hippo heads: the kept file itself broken: stored anew', 'ssss', $kept());
        $b->write('md1p1', 0, hippoMakeLuks2($u));
        file_put_contents("{$b->tmp}/lab/block/md1p1/holders/dm-0/dm/uuid", 'CRYPT-LUKS2-' . str_replace('-', '', $u) . "-md1p1\n");
        $b->exam();
        hippoSetHeads(false);
        same('hippo heads: off again: every one of them goes, the tables stay', [false, null, true], [is_file($f), $b->entry($id)['head'], is_array($b->entry($id)['table'])]);
        $threw = '';
        try {
            hippoHeadGive('disk1');
        } catch (Problem $p) {
            $threw = $p->getMessage();
        }
        same('hippo heads: … and there is nothing to download', 'not_there', $threw);
        same('hippo heads: … nor one put aside', [], glob("{$b->tmp}/heads/*") ?: []);
    } finally {
        $b->close();
    }

    // encrypted once; today another table with XFS in it that Unraid never mounted (it still takes it for encrypted), nobody said a word for a month — or somebody did —, and then the mark of that one goes
    // too: the blocks would find nothing there, and the old header would go over the new file system
    foreach (['nobody said a word for a month' => false, '«That was me»' => true] as $how => $said) {
        $b = new HippoBench(hardeningTmp('hippo-heads-over'));
        try {
            [$id, $new] = ['MODEL_SERIAL-tank', 'aaaaaaaa-0001-4000-8000-000000000001'];
            $ini = hippoBenchServer($b, ['tank' => ['fsType' => 'luks:xfs', 'uuid' => '']]);
            unset($ini['tank2']);
            $b->ini($ini);
            $b->write('sdh1', 0, hippoMakeLuks2($u));
            hippoSetHeads(true);
            $b->exam();
            $sheet = fn (): array => array_map(fn ($x): bool => (bool) $x, array_diff_key(hippoSheetOf($b->entry($id), 'tank', hippoFileDisks($ini)['tank']), ['no' => 1, 'beside' => 1]));
            same("hippo heads: $how: encrypted: all three ways back", ['table' => true, 'marks' => true, 'head' => true], $sheet());
            $b->disk('sdh', hippoMakeGpt([[8192, 129023]], id: 'new'), [[1, 8192 * 512, 120832 * 512]], "ata-$id");
            $b->write('sdh1', 0, 'XFSB');
            $b->marks['sdh1'] = [[0, 4, $new]];
            $ini['tank']['fsStatus'] = 'Unmountable: wrong or no file system';
            $b->ini($ini);
            $b->exam();
            same("hippo heads: $how: another table, another file system: no way back for any of it", ['table' => false, 'marks' => false, 'head' => false], $sheet());
            hippoFileChange(function (array $f) use ($id, $said): array {
                $said ? $f['disks'][$id] = hippoFileMine($f['disks'][$id]) : $f['disks'][$id]['new']['t'] -= 31 * 86400;
                return $f;
            });
            $said && same("hippo heads: $how: at once no block for the old header, before anybody examines", false, $sheet()['head']);
            $b->exam();
            $said ? same("hippo heads: $how: the new one holds, the old header is put aside, nothing is «broken»", [$new, null, null, true, false],
                [$b->entry($id)['uuid'], $b->entry($id)['head'], $b->entry($id)['torn'], is_file(hippoHeadFile($id, true)), is_file(hippoHeadFile($id))])
                : same("hippo heads: $how: but the disk can't be mounted with it: the earlier one stays the good one, and its header", [$u, $u, null, false, true],
                [$b->entry($id)['uuid'], $b->entry($id)['head']['uuid'] ?? null, $b->entry($id)['torn'], is_file(hippoHeadFile($id, true)), is_file(hippoHeadFile($id))]);
            $b->write('sdh1', 0, "\0\0\0\0");
            $b->marks['sdh1'] = [];
            $b->exam();
            same("hippo heads: $how: … its mark gone: " . ($said ? 'the way back for that, none for the old header' : 'nothing of another one stands there any more, the way back to the earlier one'), ['table' => true, 'marks' => true, 'head' => !$said], $sheet());
            $said && same("hippo heads: $how: … whatever file it lies in", [], hippoSheetHead(['head' => ['uuid' => $u]] + $b->entry($id)));
        } finally {
            $b->close();
        }
    }
}

/** When a kept header goes, and when it never does: it may be the only good one. By itself only once the disk provably works without it, or with the one after it */
function testHippoHeadStays(): void
{
    $u = '12345678-1234-1234-1234-123456789abc';
    [$id, $new] = ['MODEL_SERIAL-disk1', 'aaaaaaaa-0001-4000-8000-000000000001'];
    $lab = function (callable $do) use ($u): void {
        $b = new HippoBench(hardeningTmp('hippo-headstays'));
        try {
            $ini = hippoBenchServer($b, ['disk1' => ['fsType' => 'luks:xfs']]);
            unset($ini['tank2']);
            $b->ini($ini);
            foreach (['md1p1', 'sdh1'] as $dev) {
                @mkdir("{$b->tmp}/lab/block/$dev/holders/dm-0/dm", 0700, true);
            }
            $open = function (string $dev, ?string $with) use ($b): void {
                $f = "{$b->tmp}/lab/block/$dev/holders/dm-0/dm/uuid";
                $with === null ? @unlink($f) : file_put_contents($f, 'CRYPT-LUKS2-' . str_replace('-', '', $with) . "-$dev\n");
            };
            $open('md1p1', $u);
            hippoSetHeads(true);
            $do($b, $ini, $open);
        } finally {
            $b->close();
        }
    };
    $sum = fn (string $id, bool $before = false): ?string => is_file($f = hippoHeadFile($id, $before)) ? md5((string) gzdecode((string) file_get_contents($f))) : null;
    $old = function (string $id): void {
        hippoFileChange(function (array $f) use ($id): array { $f['disks'][$id]['before']['t'] -= 31 * 86400; return $f; });
    };
    $two = hippoMakeLuks1($u);
    $luks = fn (string $salt): string => substr_replace($two, $salt, 208 + 9, 1);           // LUKS1 has no checksum: a byte of a key slot's salt overwritten, and it still reads as a whole header

    $lab(function (HippoBench $b, array $ini, callable $open) use ($id, $sum, $old, $luks): void {
        $b->write('md1p1', 0, $luks("\1"));
        $b->exam();
        $good = $sum($id);
        $b->write('md1p1', 0, $luks("\7"));
        $b->exam();
        $old($id);
        $b->exam();
        same('hippo head stays: LUKS1 with one byte overwritten passes for a new header; the server not started since: the one before it stays, however old', [true, true, $good, true],
            [is_string($good), $sum($id) !== $good, $sum($id, true), is_array($b->entry($id)['before'])]);
        // started, and nobody examined; then the next change: only a start after THAT proves it
        $GLOBALS['hippoBoot'] = 'boot-2';
        $b->write('md1p1', 0, $luks("\5"));
        $b->exam();
        $b->exam();
        same('hippo head stays: … changed once more after a start: that start proved the one between, not this one: it stays', $good, $sum($id, true));
        $GLOBALS['hippoBoot'] = 'boot-3';
        $open('md1p1', null);
        $b->exam();
        same('hippo head stays: … started since, the disk is shut: nothing proved', $good, $sum($id, true));
        $open('md1p1', '12345678-1234-1234-1234-123456789abc');
        $b->exam();
        same('hippo head stays: … opened with the new one: now it goes', [null, null], [$sum($id, true), $b->entry($id)['before']]);
    });

    // still open with its header, and something else stands at its beginning
    $lab(function (HippoBench $b, array $ini, callable $open) use ($id, $u, $new, $sum, $old): void {
        $b->write('md1p1', 0, hippoMakeLuks2($u));
        $b->exam();
        $good = $sum($id);
        $b->write('md1p1', 0, 'XFSB' . str_repeat("\0", 40000));
        $b->marks['md1p1'] = [[0, 4, $new]];
        $b->exam();
        $now = fn (array $ini): array => hippoFileNow(hippoFile(), $ini, time(), "{$b->tmp}/lab/block")['disk1'];
        $what = fn (): array => [$now($ini)['head'], $now($ini)['held'], hippoFilePage(hippoFile(), hippoFileNow(hippoFile(), $ini, time(), "{$b->tmp}/lab/block"), [], [])['disks'][1]['held']];
        same('hippo head stays: open with the record\'s header, another mark at its beginning: the header is broken — nobody made the disk anew', ['gone', true, true], $what());
        $said = '';
        try {
            hippoMine('disk1');
        } catch (Problem $p) {
            $said = $p->getMessage();
        }
        same('hippo head stays: … «That was me» isn\'t taken for it, and changes nothing', ['mark_held', $u], [$said, $b->entry($id)['uuid']]);
        // the same mark, but the header itself couldn't be read this time: no header is called broken, and still nobody is asked whether it was them
        $b->write('md1p1', 0, hippoMakeLuks2($u));
        $b->exam();
        $b->write('md1p1', 0, 'XFSB' . str_repeat("\0", 40000));
        $b->say['md1p1']['start'] = [1, ''];
        $b->exam();
        $board = function (array $ini) use ($b): array {
            $c = array_values(array_filter(array_column($b->lab->look($ini, time(), watchDisksPool('ok')), 'cases', 'name')['disk1'], fn (array $c): bool => in_array($c['sit'], HIPPO_FILE_CASES, true)));
            return array_map(fn (array $c): array => [$c['sit'], $c['p']['held'] ?? null, implode(' ', array_column($c['board']['parts'], 0))], $c);
        };
        same('hippo head stays: … the header not read, another mark: the mark is another, and the board says not to restart, to copy and to ask', [[null, true], [['mark_changed', true, 'diag @mark_held always']]], [array_slice($what(), 0, 2), $board($ini)]);
        $js = (string) file_get_contents(OFFICE_WEB . '/desks/hippocrash/desk.js');
        same('hippo head stays: … why, on the card instead of «this happens when a disk is formatted anew», in the record where the button would stand', [1, 1],
            [substr_count($js, "if (p.held) { say('mark_held'); out.push(T('errors.mark_held')); }"), substr_count($js, "if (!d.part && d.held) box.appendChild(el('p', '', T('errors.mark_held')));")]);
        unset($b->say['md1p1']);
        $b->exam();
        $words = array_map(fn (string $c): bool => isset(langFile(OFFICE_WEB . "/desks/hippocrash/lang/$c.json")['errors.mark_held']), ['en', 'de', 'it', 'fr', 'es']);
        same('hippo head stays: … in five languages', array_fill(0, 5, true), $words);
        hippoFileChange(fn (array $f): array => ['disks' => [$id => hippoFileMine($f['disks'][$id])] + $f['disks']] + $f);           // however the record got there
        $b->exam();
        same('hippo head stays: … even a record that goes by the other mark: the header stays where it is, and it is still said', [$new, $good, null, 'gone'], [$b->entry($id)['uuid'], $sum($id), $sum($id, true), $what()[0]]);
        $open('md1p1', null);
        $b->exam();
        same('hippo head stays: … shut by now: it is over and put aside', [null, $good, null], [$sum($id), $sum($id, true), $what()[0]]);
    });
    // a pool: Unraid names it by a uuid whether it is open or not
    $lab(function (HippoBench $b, array $ini, callable $open) use ($u, $new, $sum): void {
        $tank = 'MODEL_SERIAL-tank';
        $ini['tank'] = ['fsType' => 'luks:xfs', 'uuid' => $u] + $ini['tank'];
        $b->ini($ini);
        $b->write('sdh1', 0, hippoMakeLuks2($u));
        $b->marks['sdh1'] = [];
        $open('sdh1', $u);
        $b->exam();
        $good = $sum($tank);
        $b->write('sdh1', 0, 'XFSB' . str_repeat("\0", 40000));
        $b->marks['sdh1'] = [[0, 4, $new]];
        $b->exam();
        hippoFileChange(fn (array $f): array => ['disks' => [$tank => hippoFileMine($f['disks'][$tank])] + $f['disks']] + $f);
        $b->exam();
        same('hippo head stays: a pool open with it, its beginning another\'s, its record too: it stays', [true, $new, $good, null], [is_string($good), $b->entry($tank)['uuid'], $sum($tank), $sum($tank, true)]);
        $open('sdh1', null);
        $b->exam();
        same('hippo head stays: … shut, though Unraid still names the pool by the old uuid: put aside', [null, $good], [$sum($tank), $sum($tank, true)]);
    });

    // formatted anew without encryption
    $lab(function (HippoBench $b, array $ini, callable $open) use ($id, $u, $new, $sum, $old): void {
        $b->write('md1p1', 0, hippoMakeLuks2($u));
        $b->exam();
        $good = $sum($id);
        $open('md1p1', null);
        $b->write('md1p1', 0, 'XFSB' . str_repeat("\0", 40000));
        $b->marks['md1p1'] = [[0, 4, $new]];
        $plain = array_replace_recursive($ini, ['disk1' => ['fsType' => 'xfs']]);
        $b->ini($plain);
        $b->exam();
        $old($id);
        $b->exam();
        same('hippo head stays: formatted anew without encryption, a month ago, never started since: put aside, and it stays there', [null, $good], [$sum($id), $sum($id, true)]);
        $GLOBALS['hippoBoot'] = 'boot-2';
        $b->ini(array_replace_recursive($plain, ['disk1' => ['fsStatus' => 'Unmountable: wrong or no file system']]));
        $b->exam();
        same('hippo head stays: … started, and Unraid can\'t mount what is on it: it stays', $good, $sum($id, true));
        $b->ini($plain);
        $b->exam();
        same('hippo head stays: … started, and the disk works without it: it goes', [null, null, false], [$sum($id, true), $b->entry($id)['before'], is_dir("{$b->tmp}/heads")]);
    });

    // the place beside it is taken: either may be the only good one
    foreach (['formatted without encryption' => false, 'shut, and its record goes by another mark' => true] as $how => $shut) {
        $lab(function (HippoBench $b, array $ini, callable $open) use ($id, $new, $sum, $old, $luks, $how, $shut): void {
            $b->write('md1p1', 0, $luks("\1"));
            $b->exam();
            $first = $sum($id);
            $b->write('md1p1', 0, $luks("\7"));
            $b->exam();
            $second = $sum($id);
            $open('md1p1', null);
            $b->write('md1p1', 0, 'XFSB' . str_repeat("\0", 40000));
            $b->marks['md1p1'] = [[0, 4, $new]];
            $ini = array_replace_recursive($ini, ['disk1' => $shut ? ['fsStatus' => 'Unmountable: Wrong encryption key'] : ['fsType' => 'xfs']]);
            $b->ini($ini);
            $b->exam();
            if ($shut) {
                hippoFileChange(fn (array $f): array => ['disks' => [$id => hippoFileMine($f['disks'][$id])] + $f['disks']] + $f);
                $b->exam();
            }
            $now = fn (): ?string => hippoFileNow(hippoFile(), $ini, time(), "{$b->tmp}/lab/block")['disk1']['head'];
            $block = fn (): array => hippoSheetOf($b->entry($id), 'disk1', hippoFileDisks($ini)['disk1'])['head'];
            same("hippo head stays: $how, one put aside already: both stay where they are; no alarm, no block", [true, $second, $first, null, null, []], [$first !== $second, $sum($id), $sum($id, true), $b->entry($id)['torn'], $now(), $block()]);
            $b->write('md1p1', 0, "\0\0\0\0");
            $b->exam();
            same("hippo head stays: $how: … the new one's mark gone as well, nothing stands there now: still no block, the old header would go over the new file system", [$second, $first, null, []], [$sum($id), $sum($id, true), $now(), $block()]);
            $b->write('md1p1', 0, 'XFSB');
            $b->exam();
            $old($id);
            $GLOBALS['hippoBoot'] = 'boot-2';
            $b->exam();
            if ($shut) {
                same("hippo head stays: $how: … nothing on the disk works: both stay", [$second, $first, null], [$sum($id), $sum($id, true), $now()]);
                $b->write('md1p1', 0, hippoMakeLuks2('ffffffff-1234-1234-1234-123456789abc'));
                $b->exam();
                $third = $sum($id);
                same("hippo head stays: $how: … encrypted anew: that header is this disk's, no «another one's»; the oldest stays", [true, $first, null], [$third !== null && $third !== $second, $sum($id, true), $now()]);
                return;
            }
            same("hippo head stays: $how: … started since, and it works: the older one goes", [$second, null], [$sum($id), $sum($id, true)]);
            $b->exam();
            same("hippo head stays: $how: … the place is free: the other one is put aside", [null, $second], [$sum($id), $sum($id, true)]);
            $old($id);
            $b->exam();
            $stays = $sum($id, true);
            $GLOBALS['hippoBoot'] = 'boot-3';
            $b->exam();
            same("hippo head stays: $how: … and goes as well, after a start of its own", [$second, null], [$stays, $sum($id, true)]);
        });
    }
}

/** The examination: whom it reads, whom it leaves in peace, and what it leaves behind when something is in the way */
function testHippoExam(): void
{
    $b = new HippoBench(hardeningTmp('hippo-exam'));
    try {
        $ini = hippoBenchServer($b);
        $b->ini($ini);
        same('hippo exam: before the first one: no file', [[], null], [hippoFile()['disks'], hippoFile()['at']]);
        $early = [];
        foreach (['sdc', 'sdh', 'sdi'] as $dev) {
            $b->open["start $dev"] = function () use (&$early, $b): void { $early[] = is_file("{$b->tmp}/flash/file.json"); };
        }
        $b->exam();
        $b->open = [];
        same('hippo exam: the flash is written once, at its end, not after every disk', [[], true], [array_filter($early), $early !== [] && is_file("{$b->tmp}/flash/file.json")]);
        $f = hippoFile();
        same('hippo exam: every disk with its place, an array disk with the device parity sees, all of them with a table', [['parity', null, true], ['data', 'md1p1', true], ['pool', null, true], ['pool', null, true]],
            array_map(fn ($n) => [$f['disks']["MODEL_SERIAL-$n"]['place'], $f['disks']["MODEL_SERIAL-$n"]['md'], is_array($f['disks']["MODEL_SERIAL-$n"]['table'])], ['parity', 'disk1', 'tank', 'tank2']));
        same('hippo exam: … the mark with its very bytes, and the name that stays', [[[0, bin2hex('XFSB')]], [[126976, '0cb1ba0000000000']], 'ata-MODEL_SERIAL-disk1'],
            [$f['disks']['MODEL_SERIAL-disk1']['marks'], $f['disks']['MODEL_SERIAL-tank']['marks'], $f['disks']['MODEL_SERIAL-disk1']['byid']]);
        same('hippo exam: … how it went', ['ok', [], []], [$f['last']['how'], $f['last']['slept'], $f['last']['skipped']]);
        same('hippo exam: … the folders last, and it is over', ['folders', null], [end($b->asked), hippoExamRuns()]);
        same('hippo exam: … on the flash too, without the times that move', [['MODEL_SERIAL-disk1', 'MODEL_SERIAL-parity', 'MODEL_SERIAL-tank', 'MODEL_SERIAL-tank2'], false],
            (function () use ($b): array { $x = readJson("{$b->tmp}/flash/file.json")['disks']; $k = array_keys($x); sort($k); return [$k, isset($x['MODEL_SERIAL-disk1']['seen'])]; })());
        $t = filemtime("{$b->tmp}/flash/file.json");
        touch("{$b->tmp}/flash/file.json", $t - 100);
        clearstatcache();
        $b->exam();
        clearstatcache();
        same('hippo exam: … another one, nothing new: the flash isn\'t written', $t - 100, filemtime("{$b->tmp}/flash/file.json"));

        // asleep, and something wrong with one
        $b->ini(array_replace_recursive($ini, ['disk1' => ['spundown' => '1'], 'tank' => ['numErrors' => '3']]));
        $b->exam();
        same('hippo exam: a sleeping disk and one with errors: not asked a thing, and named', [[], [], ['disk1'], ['tank']],
            [preg_grep('/ (?:sdc|md1p1)$/', $b->asked), preg_grep('/ sdh1?$/', $b->asked), hippoFile()['last']['slept'], hippoFile()['last']['skipped']]);
        $b->exam(['wake']);
        same('hippo exam: … the user had it woken: read — the one with errors still not', [true, []], [in_array('start sdc', $b->asked, true), preg_grep('/ sdh1?$/', $b->asked)]);
        same('hippo exam: … woken on the user\'s word: its values are asked for as they are; an SSD needs no such care', [true, false], [in_array('values sdc', $b->asked, true), in_array('calm sdc', $b->asked, true)]);
        // it went to sleep by itself: Unraid doesn't know, the disk says so — and nothing else is asked of it
        $b->ini(array_replace_recursive($ini, ['tank' => ['rotational' => '0']]));
        $b->say['sdc']['calm'] = [2, "smartctl 7.5\n\nDevice is in STANDBY mode, exit(2)\n"];
        $was = $b->entry('MODEL_SERIAL-disk1');
        $b->exam();
        same('hippo exam: a disk that sleeps on its own account: asked that one thing, not woken, and named', [['calm sdc'], ['disk1'], $was['table'], ['values sdh']], [array_values(preg_grep('/ (?:sdc|md1p1)$/', $b->asked)), hippoFile()['last']['slept'], $b->entry('MODEL_SERIAL-disk1')['table'], array_values(preg_grep('/^(?:calm|values) sdh$/', $b->asked))]);
        unset($b->say['sdc']);
        $b->ini($ini);
        $b->exam([], [['name' => 'tank', 'cases' => [['sit' => 'last', 'level' => 'bad']]], ['name' => 'disk1', 'cases' => [['sit' => 'table_gone', 'level' => 'bad']]]]);
        same('hippo exam: a red pool: none of its disks; red for what is in the file alone: that one is read', [[], true], [preg_grep('/ sd[hi]1?$/', $b->asked), in_array('start sdc', $b->asked, true)]);

        // it doesn't answer as it should: nothing of it is written, the others are
        $was = $b->entry('MODEL_SERIAL-tank');
        $b->say['sdh']['start'] = [1, 'half'];
        $b->exam();
        same('hippo exam: a disk that breaks off: its entry as it was, and said', [$was, ['tank'], 'partly'], [$b->entry('MODEL_SERIAL-tank'), hippoFile()['last']['skipped'], hippoFile()['last']['how']]);
        unset($b->say['sdh']);

        // «Cancel»: seen before the next disk, never in the middle of one — what was read until then is whole and stays
        $b->ini($ini);
        hippoFileChange(fn (array $f): array => ['disks' => array_map(fn (array $e): array => ['seen' => 1] + $e, $f['disks'])] + $f);
        same('hippo exam: cancel, and none runs: no mark is left lying', false, (function (): bool { hippoExamStop(); return is_file(hippoExamStopped()); })());
        $seen = null;
        $b->open['start sdc'] = function () use (&$seen): void { hippoExamStop(); $seen = hippoExamRuns(); };
        $b->exam();
        $b->open = [];
        same('hippo exam: … in the middle of disk1: said at once; that one is read to its end, none after it, no folder either', [true, [true, true], [], false],
            [$seen['stop'] ?? null, [$b->entry('MODEL_SERIAL-disk1')['seen'] > 1, $b->entry('MODEL_SERIAL-tank')['seen'] === 1], preg_grep('/ sd[hi]1?$/', $b->asked), in_array('folders', $b->asked, true)]);
        same('hippo exam: … and how it ended; the mark is gone', ['stopped', 'user', false], [hippoFile()['last']['how'], hippoFile()['last']['why'] ?? null, is_file(hippoExamStopped())]);
        $b->exam();
        same('hippo exam: … the next one isn\'t held up by it', ['ok', true], [hippoFile()['last']['how'], $b->entry('MODEL_SERIAL-tank')['seen'] > 1]);

        // what was left in peace is so under /mnt too, and before every place there it is asked again whether something is in the way
        $places = ['disk1' => ['name' => 'disk1', 'kind' => 'data', 'verdict' => 'ok', 'cases' => []], 'tank' => ['name' => 'tank', 'kind' => 'pool', 'verdict' => 'ok', 'cases' => []]];
        $ran = [];
        $run = function (array $words) use (&$ran): void { $ran[] = end($words); };
        $b->say['sdi']['start'] = [1, 'half'];
        $b->exam([], [], null, function (array $patients, bool $wake, callable $say, array $leave, callable $holds) use (&$ran, $places, $run, $b): ?string {
            $ran[] = $leave;
            $why = hippoExamFolders($places, $wake, $say, $leave, $holds, $run);
            $ran[] = $why;
            $b->ini(hippoBenchServer($b), ['shareMoverActive' => 'yes']);
            return hippoExamFolders($places, $wake, $say, [], $holds, $run);
        });
        same('hippo exam: the second disk of a pool didn\'t answer: nobody looks into its folders either; Unraid\'s mover begins: no further place, and it is said why', [[['tank'], 'disk1', null], ['stopped', 'mover', ['tank2']]],
            [$ran, [hippoFile()['last']['how'], hippoFile()['last']['why'], hippoFile()['last']['skipped']]]);
        unset($b->say['sdi']);
        $b->ini($ini);
        $strays = fn (): array => array_filter(['sdb', 'sdc', 'sdh', 'sdi'], fn (string $n): bool => is_link(dirname($b->tmp) . "/$n"));
        $before = $strays();
        hippoBenchServer($b);
        same('hippo exam: these tests, the bench set up a second time: no link of theirs outside its own folder', $before, $strays());

        // in the middle of it something begins: it ends before the next disk
        $b->open['start sdb'] = fn () => $b->ini($ini, ['mdResyncPos' => '10', 'mdResyncAction' => 'check P', 'mdResync' => '100', 'mdResyncSize' => '100', 'mdResyncDt' => '1', 'mdResyncDb' => '1']);
        $b->exam();
        same('hippo exam: a parity check begins in the middle: over before the next disk, and why', [[], ['stopped', 'parity'], false], [preg_grep('/ sd[chi]$/', $b->asked), [hippoFile()['last']['how'], hippoFile()['last']['why']], in_array('folders', $b->asked, true)]);
        $b->open = [];
        $b->ini($ini);
        $n = 0;
        $before = hippoFile();
        $b->exam([], [], function () use (&$n): bool { return ++$n < 2; });
        same('hippo exam: he is let go in the middle: nothing more is read, and nothing written at the end', [[], $before['at'], $before['last']], [preg_grep('/ sd[chi]$/', $b->asked), hippoFile()['at'], hippoFile()['last']]);

        // «Read fresh»: one disk, its values alone
        $b->asked = [];
        $b->say['sdc']['values'] = [0, "=== START OF READ SMART DATA SECTION ===\nID# ATTRIBUTE_NAME          FLAG     VALUE WORST THRESH TYPE      UPDATED  WHEN_FAILED RAW_VALUE\n  9 Power_On_Hours          0x0032   099   099   000    Old_age   Always       -       120\n"];
        $b->exam(['wake', 'read', 'disk1']);
        same('hippo exam: «Read fresh»: this disk\'s values and nothing else', [['values sdc'], 120, $before['at']], [$b->asked, hippoHours($b->paths(), 'disk1', 'MODEL_SERIAL-disk1'), hippoFile()['at']]);

        // two at once
        $lock = fopen(hippoExamLock(), 'c');
        flock($lock, LOCK_EX);
        $b->exam();
        same('hippo exam: one runs already: no second one', [[], true], [$b->asked, hippoExamRuns() !== null]);
        fclose($lock);
        // a disk that isn't there any more keeps its entry for a year and more, then it goes
        hippoFileChange(fn (array $f): array => ['disks' => ['OLD' => ['seen' => time() - HIPPO_FILE_END - 5] + $f['disks']['MODEL_SERIAL-disk1'], 'AWAY' => ['seen' => time() - 200 * 86400] + $f['disks']['MODEL_SERIAL-disk1']] + $f['disks']] + $f);
        $b->exam();
        same('hippo exam: a disk gone from the server: kept, for it may come back; after more than a year not', [true, false], [isset(hippoFile()['disks']['AWAY']), isset(hippoFile()['disks']['OLD'])]);
        // the data folder's file is broken: the flash has it
        file_put_contents("{$b->tmp}/file.json", '{broken');
        same('hippo exam: the data folder\'s copy is broken: the one on the flash is read', true, is_array($b->entry('MODEL_SERIAL-tank')['table'] ?? null));
    } finally {
        $b->close();
    }
}

/** Never by himself: what stands in the way of an examination, the user's schedule, and his tick on a server where nobody asked for one */
function testHippoExamWaits(): void
{
    $b = new HippoBench(hardeningTmp('hippo-waits'));
    try {
        $ini = hippoBenchServer($b);
        $var = ['fsState' => 'Started', 'mdState' => 'STARTED', 'startMode' => 'Normal'];
        $sync = ['mdResyncPos' => '10', 'mdResync' => '100', 'mdResyncSize' => '100', 'mdResyncDt' => '1', 'mdResyncDb' => '1', 'mdResyncAction' => 'check P'] + $var;
        same('hippo waits: nothing in the way; the array stands; a parity check; … paused; a rebuild; the mover, twice; a job of the office', [null, 'array', 'parity', null, 'building', 'mover', 'mover', 'run'],
            [hippoHolds($var, $ini, [], false), hippoHolds(['fsState' => 'Stopped'] + $var, $ini, [], false), hippoHolds($sync, $ini, [], false), hippoHolds(['mdResync' => '0', 'mdResyncDt' => '0'] + $sync, $ini, [], false),
             hippoHolds(['mdResyncAction' => 'recon D1'] + $sync, array_replace_recursive($ini, ['disk1' => ['status' => 'DISK_INVALID']]), [], false), hippoHolds(['shareMoverActive' => 'yes'] + $var, $ini, [], false), hippoHolds($var, $ini, [], true),
             hippoHolds($var, $ini, [['id' => 'backup']], false)]);
        // the button
        $b->ini($ini);
        $did = null;
        $try = function (bool $wake, ?string $one = null) use (&$did): string {
            $did = null;
            try {
                hippoExamine($wake, $one, function (array $args) use (&$did): void { $did = $args; });
                return 'began';
            } catch (Problem $p) {
                return $p->getMessage();
            }
        };
        same('hippo waits: the button: begins, with what the user chose', [['began', ['wake']], ['began', ['read', 'disk1']], ['not_there', null]], [[$try(true), $did], [$try(false, 'disk1'), $did], [$try(false, '../x'), $did]]);
        $GLOBALS['hippoPaths'] = ['jobs' => [['id' => 'backup']]] + $b->paths();
        same('hippo waits: … a backup runs: refused, with the reason', ['not_now_run', null], [$try(true), $did]);
        $GLOBALS['hippoPaths'] = $b->paths();
        foreach (['array', 'parity', 'building', 'mover', 'run'] as $why) {
            check("hippo waits: … the page has a sentence for «{$why}»", isset(langFile(OFFICE_WEB . '/desks/hippocrash/lang/de.json')["errors.not_now_$why"]));
        }
        // … and for each reason an examination ended early or was left out (last.why; «let_go» is never written: his file goes with him)
        same('hippo waits: … and why one ended early or never began', [], array_values(array_filter(['array', 'parity', 'building', 'mover', 'run', 'late', 'write', 'user'], fn (string $why): bool => !isset(langFile(OFFICE_WEB . '/desks/hippocrash/lang/de.json')["exam.why.$why"]))));

        // the schedule: off until the user sets it
        same('hippo waits: no schedule at first', false, officeJobSchedule('hippocrash', "{$b->tmp}/office.cron")['enabled']);
        $began = [];
        $tick = function (int $now) use (&$began): int {
            $GLOBALS['hippoDueNext'] = 0;
            $n = count($began);
            hippoDueTick(true, function (array $args) use (&$began): void { $began[] = $args; }, $now);
            return count($began) - $n;
        };
        same('hippo waits: a tick without a mark: nothing', 0, $tick(time()));
        hippoSetSchedule('0 4 1 * *', true, "{$b->tmp}/office.cron", false);
        same('hippo waits: set by the user: its line, and whether it may wake', ['0 4 1 * *', true], [officeCronLines("{$b->tmp}/office.cron")['hippocrash'] ?? null, hippoFile()['wake']]);
        hippoDue();
        same('hippo waits: due: begins once, as chosen', [1, 0, ['wake', 'plan']], [$tick(time()), $tick(time()), end($began)]);
        hippoDue();
        $GLOBALS['hippoPaths'] = ['backup_next' => time() + 600] + $b->paths();
        same('hippo waits: a backup begins in ten minutes: not now, and the mark stays', [0, true], [$tick(time()), is_file(hippoDueFile())]);
        same('hippo waits: … its turn never comes: left out after some hours, and the page is told', [0, false, ['skipped', 'run']], [$tick(time() + HIPPO_DUE_WAIT + 60), is_file(hippoDueFile()), [hippoFile()['last']['how'], hippoFile()['last']['why']]]);
        $GLOBALS['hippoPaths'] = $b->paths();
        $late = function (int $at) use ($tick): array { file_put_contents(hippoDueFile(), (string) $at); return [$tick(time()), is_file(hippoDueFile()), hippoFile()['last']['why'] ?? null]; };
        same('hippo waits: nothing in the way, but the mark is a day old, or from tomorrow (the agent was away, the clock was set): not made up for at an hour nobody chose', [[0, false, 'late'], [0, false, 'late']], [$late(time() - 86400), $late(time() + 86400)]);
        // the data folder takes nothing: said from memory, until an examination ends well
        $kept = $GLOBALS['hippoFile'];
        file_put_contents("{$b->tmp}/full", '');
        $GLOBALS['hippoFile'] = "{$b->tmp}/full/file.json";
        hippoExamLast(['at' => 5, 'how' => 'failed', 'slept' => [], 'skipped' => []]);
        same('hippo waits: the disk file can\'t be written: nothing thrown in the agent\'s tick, and the page says why', ['failed', 'write', 5], (fn (array $l): array => [$l['how'], $l['why'], $l['at']])(hippoPageNow(['patients' => []])['file']['last']));
        $GLOBALS['hippoFile'] = $kept;
        hippoExamLast(['at' => 6, 'how' => 'failed', 'slept' => [], 'skipped' => []]);
        same('hippo waits: … it can again: the file\'s own word', [null, 6], [$GLOBALS['hippoLast'], hippoPageNow(['patients' => []])['file']['last']['at']]);
        // the process fails: one disk's values alone say nothing about the last examination
        $GLOBALS['hippoCommand'] = ['sh', '-c', 'exit 1'];
        $end = function (array $args): bool {
            hippoExamStart($args);
            for ($i = 0; $i < 300 && ($GLOBALS['hippoExam'] !== null || $GLOBALS['hippoLook'] !== null); $i++) {
                usleep(10000);
                hippoReap(true);
            }
            return hippoFile()['last']['at'] === 6;
        };
        same('hippo waits: «Read fresh» fails: how the last examination ended stays as it was; a whole one that fails: said', [true, false], [$end(['read', 'disk1']), $end([])]);
        unset($GLOBALS['hippoCommand']);
        // a button was pressed for the disk the page showed: another one is at its place now
        $meant = function (array $r): string { try { return hippoMeant($r); } catch (Problem $p) { return $p->getMessage(); } };
        same('hippo waits: his buttons are for the disk that was shown, not for whatever is at its place now', ['disk1', 'not_there', 'not_there'],
            [$meant(['disk' => 'disk1', 'id' => 'MODEL_SERIAL-disk1']), $meant(['disk' => 'disk1', 'id' => 'MODEL_SERIAL-other']), $meant(['disk' => 'disk9', 'id' => 'MODEL_SERIAL-disk1'])]);
        hippoDue();
        $GLOBALS['hippoDueNext'] = 0;
        hippoDueTick(false, function () use (&$began): void { $began[] = 'no'; });
        same('hippo waits: not hired any more: the mark goes, nothing begins', [false, false], [is_file(hippoDueFile()), in_array('no', $began, true)]);
        hippoDue();
        hippoSetSchedule(null, false, "{$b->tmp}/office.cron", false);
        same('hippo waits: switched off: its line gone, and what was due is not', [null, false], [officeCronLines("{$b->tmp}/office.cron")['hippocrash'] ?? null, is_file(hippoDueFile())]);

        // a day of ticks and looks, and nobody asked for anything
        $b->asked = [];
        $GLOBALS['hippoNext'] = 0;
        $GLOBALS['hippoDueNext'] = $GLOBALS['hippoTestNext'] = 0;
        hippoTick(true, true, '/mnt/cache/appdata/x', ['cache' => false], fn () => hippoScan(true));
        hippoPageNow(hippoScan(true));
        same('hippo waits: his ticks, his looks, his page: no disk is asked a thing', [], $b->asked);
    } finally {
        @unlink(deskFile('hippocrash'));
        @unlink(DATA_DIR . '/' . HIPPO_MEMORY);
        $b->close();
    }
}

/** But on his operating table (testHippoOpCode()) he writes to no disk: every question he can ask one reads, and nothing in his other files opens a device in any other way */
function testHippoReadsOnly(): void
{
    $reads = ['dd' => '/^dd if=\S+ bs=\S+ count=\S+ (?:skip=\S+ )?iflag=\S+ status=none$/', 'sfdisk' => '/^sfdisk -d \S+$/', 'wipefs' => '/^wipefs -n -J -O \S+ \S+$/',
              'smartctl' => '/^smartctl (?:(?:-n standby )?-A|-X|-t (?:short|long)|(?:-n standby )?-j -c -l selftest) \{type\} \S+$/'];
    $bad = fn (array $asks): array => array_filter($asks, fn (array $w): bool => !preg_match($reads[$w[0]] ?? '/^$/', implode(' ', $w)));
    same('hippo reads only: every question of his list reads: dd without of=, sfdisk only -d, wipefs only -n, smartctl only values and the disk\'s own self-test', [], $bad(HIPPO_ASKS));
    // the check itself, on words that are never run
    same('hippo reads only: … and one that writes would stand out', 5, count($bad([['dd', 'of=/dev/{dev}', 'bs=1M', 'count={n}', 'iflag=direct', 'status=none'], ['sfdisk', '/dev/{dev}'], ['wipefs', '-a', '/dev/{dev}'], ['smartctl', '-s', 'off', '/dev/{dev}'], ['hdparm', '-y', '/dev/{dev}']])));
    $src = [];
    foreach (array_diff(glob(OFFICE_DIR . '/agent/desks/hippocrash*.php') ?: [], [OFFICE_DIR . '/agent/desks/hippocrash-op.php']) as $f) {
        $src[basename($f)] = php_strip_whitespace($f);
    }
    $all = implode("\n", $src);
    // the only commands: his list through hippoAsk(), his own jobs, hippoStart(), and dmidecode: what the BIOS wrote into RAM (testHippoServerCards)
    preg_match_all('/(?<![\w$>])(run|runAll|exec|shell_exec|system|passthru|popen|proc_open|hostLaunch|hostRun)\(([^;]{0,60})/', $all, $m, PREG_SET_ORDER);
    $calls = array_values(array_unique(array_map(fn (array $x): string => $x[1] . '(' . substr($x[2], 0, 11), $m)));
    sort($calls);
    same('hippo reads only: whatever else he starts are his own jobs', ['proc_open([...($GLOBA', 'run($job, HIPPO', 'run($words, HIP', 'run([$p[\'dmidec'], $calls);
    // the sheet's commands are text for the user; nothing else names a device, and none is opened
    $file = (string) preg_replace('/function hippoSheet\(.*?(?=function hippoSafe\()/s', '', $all);
    preg_match_all('#/dev/(?!null|disk/by-id\')[^\s\'",)]*#', $file, $m);
    same('hippo reads only: outside of his list and the sheet no device is named', ['/dev/{dev}'], array_values(array_unique($m[0])));
    $writes = fn (string $all, string $file): bool => preg_match('/\b(?:file_put_contents|fwrite|fputs|fputcsv|ftruncate|copy|rename|symlink|link|chmod|chown|stream_copy_to_stream|pcntl_exec|call_user_func(?:_array)?|eval)\(|\bSpl\w*File/i', $all) || preg_match('/fopen\((?!\$file, \'ce\'\)|hippoExamLock\(\), \'ce\'\))/', $all) || preg_match('/\bof=(?!\$PART|\$DISK|\$name|"|\\\\\$)/', $file);
    check('hippo reads only: nothing is written but through the office\'s own writer, into its own files', !$writes($all, $file));
    same('hippo reads only: … a line that did would stand out', array_fill(0, 9, true), [$writes('file_put_contents("x", "")', ''), $writes("fopen(\$f, 'c+')", ''), $writes('', "'of=/x'"), $writes("fopen(\$file, 'r+')", ''), $writes('fopen($file, "ce")', ''),
        $writes('new SplFileObject($f, $how)', ''), $writes('stream_copy_to_stream($a, $b)', ''), $writes('call_user_func($f)', ''), $writes('pcntl_exec($f)', '')]);
    // no command in backticks, and no name of a function that starts one as a text a variable could call
    $hidden = fn (string $code): int => (int) preg_match_all('/`|([\'"])(?:exec|shell_exec|system|passthru|popen|proc_open|pcntl_exec|fopen|fwrite|file_put_contents)\1/i', $code);
    same('hippo reads only: … nor a command in backticks, nor one called by its name', [0, 2, 1], [$hidden($all), $hidden('`ls`;'), $hidden("\$f = 'exec';")]);
    preg_match_all('/fopen\((\$?\w+(?:\(\))?)/', $all, $m);
    same('hippo reads only: … opened: his locks alone', ['$file', 'hippoExamLock()'], (function (array $l): array { sort($l); return $l; })(array_values(array_unique($m[1]))));
    // cryptsetup writes even when it is only asked something: nothing of the plugin starts it, on no disk. It stands in the sheet's text alone, for the user's own hands (what is asked there: testHippoSheet())
    $crypt = fn (string $code): bool => preg_match('/cryptsetup|luks(?:Open|Dump|UUID|Format|Header|AddKey)|isLuks/i', (string) preg_replace('/function hippoSheetHead\(.*?(?=function hippoSheetPart\()/s', '', $code)) === 1;
    $found = [];
    $n = 0;
    foreach (['agent', 'plugin'] as $dir) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(OFFICE_DIR . "/$dir", FilesystemIterator::SKIP_DOTS)) as $f) {
            if ($f->isFile() && $f->getSize() < 4 << 20) {
                $n++;
                $crypt($f->getExtension() === 'php' ? php_strip_whitespace($f->getPathname()) : (string) file_get_contents($f->getPathname())) && $found[] = $f->getFilename();
            }
        }
    }
    same('hippo reads only: cryptsetup writes even when it only reads: nothing in the plugin starts it', [true, []], [$n > 50, $found]);
    same('hippo reads only: … a line that did would stand out', [true, true, false], [$crypt("run(['cryptsetup', 'luksUUID', \$dev]);"), $crypt("\$x = 'isLuks';"), $crypt("function hippoSheetHead(){ 'cryptsetup'; }function hippoSheetPart(){}")]);
    // asked with a name that is none: not asked
    $was = $GLOBALS['hippoAsk'] ?? null;
    $asked = 0;
    $GLOBALS['hippoAsk'] = function () use (&$asked): array { $asked++; return [0, '']; };
    foreach (['', '../sda', 'a b', "sda\n", '-n', 'disk/by-id/x', str_repeat('a', 80)] as $dev) {
        hippoAsk('start', $dev);
    }
    same('hippo reads only: a name that isn\'t a device\'s is never asked', 0, $asked);
    $words = [];
    $GLOBALS['hippoAsk'] = function (string $what, string $dev, array $with, array $w) use (&$words): array { $words = $w; return [0, '']; };
    hippoAsk('progress', 'sdb', [], ['-d', 'sat']);
    same('hippo reads only: a self-test\'s progress never wakes a disk, and it is reached as the user set it in Unraid', ['smartctl', '-n', 'standby', '-j', '-c', '-l', 'selftest', '-d', 'sat', '/dev/sdb'], $words);
    $GLOBALS['hippoAsk'] = $was;
    // how the disk is reached: only words smartctl knows
    $tmp = hardeningTmp('hippo-type');
    file_put_contents("$tmp/smart-all.cfg", "smType=\"\"\n");
    file_put_contents("$tmp/smart-one.cfg", "[\"A\"]\nsmType=\"-d sat\"\n[\"B\"]\nsmType=\"-d 3ware\"\nsmPort1=\"2\"\nsmDevice=\"twa0\"\n[\"C\"]\nsmType=\"-d sat -s off; rm\"\nsmDevice=\"../sdz x\"\n");
    same('hippo reads only: … SAT, a 3ware port, nonsense, nothing, NVMe', [['sdb', ['-d', 'sat']], ['twa0', ['-d', '3ware,2']], ['sdd', []], ['sde', []], ['nvme0', []]],
        [hippoSmartType('A', 'sdb', $tmp), hippoSmartType('B', 'sdc', $tmp), hippoSmartType('C', 'sdd', $tmp), hippoSmartType('D', 'sde', $tmp), hippoSmartType('E', 'nvme0n1', $tmp)]);
    hardeningRm($tmp);
}

/** The sheet: every block done for real on a made-up disk after an accident — as it stands on the page, and as it is broken for the paper */
function testHippoSheet(): void
{
    $b = new HippoBench(hardeningTmp('hippo-sheet'));
    try {
        $u = '12345678-1234-1234-1234-123456789abc';
        [, $xfs, , , $xu] = hippoMade('xfs');
        $b->ini(hippoBenchServer($b, ['disk1' => ['fsType' => 'luks:xfs'], 'tank' => ['fsType' => 'xfs', 'uuid' => $xu]]));
        $b->write('md1p1', 0, hippoMakeLuks2($u));
        foreach (['sdh1', 'sdi1'] as $p) {
            $b->write($p, 0, $xfs);
            $b->marks[$p] = [[0, 4, $xu]];
        }
        hippoSetHeads(true);
        $b->exam();
        $sheets = [];
        foreach (['parity', 'disk1', 'tank', 'tank2'] as $n) {
            $e = $b->entry("MODEL_SERIAL-$n");
            $sheets[$n] = ['table' => hippoSheet($e), 'marks' => hippoSheetMarks($e), 'head' => hippoSheetHead($e)];
        }
        same('hippo sheet: a table for each, in four blocks; a mark where there is a file system, in one; a header for the encrypted one, in three', [['table', 'save', 'write', 'look'], [], ['mark'], ['fetch', 'save', 'head']],
            [array_column($sheets['tank']['table'], 0), $sheets['parity']['marks'], array_column($sheets['tank']['marks'], 0), array_column($sheets['disk1']['head'], 0)]);
        $lines = fn (string $t, int $n): array => array_slice(explode("\n", $t), 0, $n);
        $md = ['if N=1 &&', 'PART=/dev/md${N}p1 &&', '[ "$(blockdev --getsize64 $PART)" = ' . $b->entry('MODEL_SERIAL-disk1')['psize'] . ' ] &&', 'grep -qxF "rdevId.$N=MODEL_SERIAL-disk1" /proc/mdstat &&'];
        same('hippo sheet: an array disk\'s mark and header go through md, for parity to learn of it — and only when the disk with this serial is there; a pool\'s disk by its serial', [$md, $md, $md, ['if PART=/dev/disk/by-id/ata-MODEL_SERIAL-tank-part1 &&']],
            [$lines($sheets['disk1']['marks'][0][1], 4), $lines($sheets['disk1']['head'][1][1], 4), $lines($sheets['disk1']['head'][2][1], 4), $lines($sheets['tank']['marks'][0][1], 1)]);
        $all = array_map(fn (array $s): string => implode("\n", array_column($s['table'], 1)), $sheets);
        check('hippo sheet: never sfdisk that writes (it asks, and may wipe a file system\'s mark), never a letter', !preg_match('#sfdisk (?!-d \$DISK(?:;| 2>/dev/null\)))|/dev/sd|/dev/nvme|wipefs (?!-n -i -O )|mkfs#m', implode("\n", $all)));

        $flat = [];
        foreach ($sheets as $n => $s) {
            foreach (['table', 'marks', 'head'] as $k) {
                foreach ($s[$k] as [$what, $text]) {
                    $flat["$n $k $what"] = $text;
                }
            }
        }
        same('hippo sheet: nothing in a block but what a terminal takes as it is: no odd character', [], array_keys(preg_grep('/[^\x20-\x7e\n]/', $flat)));
        same('hippo sheet: no line ends with a backslash: pasted with Windows\' line ends an empty one follows each, and the command would end there', [], array_keys(preg_grep('/\\\\[ \t]*$/m', $flat)));
        // each block for itself: a single command that names its own disk and checks it before anything else, says OK or STOP and forgets all it named
        $odd = [];
        foreach ($flat as $which => $text) {
            $bare = (string) preg_replace(["/<<'EOF'(.*)\n(?s:.*?)\nEOF$/m", '/^\( (?:for .*^  done; done|\[ "\$\(cryptsetup luksUUID .*"\$OLD" \] \)|S=.*^  done|READS\(\).*?-getsize64 \$PART\)|mdcmd .*flushbufs \$PART) \)/ms', '/^case .*?\)" = 0 \]/ms', '#^(\( … \)) </dev/null#m', '/ \|\n  grep -qx /'], ['$1', '( … )', '( … )', '$1', ' | grep -qx '], $text);
            [$if, $l] = [str_starts_with($bare, 'if '), explode("\n", $bare = substr($bare, 3))];
            $last = (string) array_pop($l);
            $if = $if && str_ends_with((string) end($l), '; then');
            $l[count($l) - 1] = substr((string) end($l), 0, -6) . ' &&';
            preg_match_all('/^([A-Z]+)=/m', $bare, $set);
            $uses = preg_match('/\$(DISK|PART)\b/', $bare, $m) ? $m[1] : '';
            $size = $uses === 'DISK' ? (array_search('SIZE=$(blockdev --getsize64 $DISK) &&', $l, true) ?: null) : array_key_first(preg_grep('/^\[ "\$\(blockdev --getsize64 \$PART\)" = \d{8,} \] &&$/', $l));
            $size = $uses === 'DISK' && preg_match('/^\[ "\$SIZE" = \d{8,} \] &&$/', $l[(int) $size + 1] ?? '') !== 1 ? null : $size;
            $first = array_key_first(array_filter($l, fn (string $x): bool => $uses !== '' && str_contains($x, "\$$uses") && !str_contains($x, 'MARKS')));
            if (!$if || preg_match('#^echo OK; else echo STOP; fi(?: </dev/null)?; unset ([A-Z ]+)$#D', $last, $m) !== 1 || array_diff(array_unique($set[1]), explode(' ', $m[1])) || array_filter($l, fn (string $x): bool => !str_ends_with($x, ' &&'))
                || $uses !== '' && ($size === null || $size !== $first || !in_array($uses, $set[1], true))) {
                $odd[] = $which;
            }
        }
        same('hippo sheet: no block reads from the keyboard, where the rest of it stands when a line is lost: but the one in which cryptsetup asks, and of that one only what stands behind the question', [['disk1 head head'], true],
            [array_keys(array_filter($flat, fn (string $t): bool => !str_contains($t, '; fi </dev/null; unset '))), str_contains($flat['disk1 head head'], ") ) </dev/null &&\n")]);
        same('hippo sheet: every block is one command, names its own disk, checks its size first, says OK or STOP, and forgets the disk again', [], $odd);
        // cryptsetup writes even when it is only asked something (a LUKS2 header with one broken copy): so it is asked about files alone, and gets the disk only to write the header
        $asks = function (string $all): array {
            preg_match_all('/cryptsetup\s+([\w-]+)([^\n|;)]*)/', $all, $m, PREG_SET_ORDER);
            $l = array_map(fn (array $x): string => $x[1] . (preg_match('/^ (?:\$GOOD-(?:header|now)|\$1)\s*$/D', $x[2]) ? '' : ' the disk'), $m);
            sort($l);
            return array_values(array_unique($l));
        };
        same('hippo sheet: cryptsetup is asked about the copies in /tmp, and gets the disk itself only to write the header back', ['isLuks', 'luksDump', 'luksHeaderRestore the disk', 'luksUUID'], $asks(implode("\n", $flat)));
        same('hippo sheet: … one that asks the disk would stand out', ['isLuks the disk', 'luksDump the disk', 'luksUUID the disk'], $asks("cryptsetup luksUUID \$PART\ncryptsetup isLuks /dev/none\n\$(cryptsetup luksDump \"\$PART\" | sed p)"));

        // as on the paper: broken by the page's own helper
        $r = newServerNode("{$b->tmp}/lab", ['papers' => array_values($flat)]);
        $paper = $r === null ? $flat : array_combine(array_keys($flat), $r['papers']);
        $long = array_filter($paper, fn (string $t): bool => max(array_map('strlen', explode("\n", $t))) > 90);
        same('hippo sheet: on paper no line is much wider than the sheet: its letters get a little smaller, it is never broken anywhere', [], array_keys($long));

        // done by a shell, on a copy of the disk: whatever names a device, the flash, /tmp or the kernel leads into the test's own folder; it finds these commands and no other, and stand-ins for the three
        // that need a real disk — cryptsetup only writes down what it was asked
        hippoCommands("{$b->tmp}/cmds", $b->tmp, ['sfdisk' => 'echo "$@"; exec ' . escapeshellarg((string) bin('sfdisk')) . ' "$@"']);
        $room = "{$b->tmp}/room";
        // whatever a mistake may have made of a command: one that names something outside of the test's folder is never run — this may be a real server
        $run = function (string $text) use ($b, $room): array {
            if (preg_match('#/dev/|/proc/|/mnt/|/boot\b|of=/|(?<![\w$/])/tmp/#', str_replace(["$room/boot/", "$room/tmp/", "{$b->tmp}/dev/", "{$b->tmp}/heads", "{$b->tmp}/mdstat"], '', $text))) {
                return ["refused: $text"];
            }
            return hippoPaste($text, $b->tmp, "{$b->tmp}/cmds");
        };
        same('hippo sheet: a command that names a real device would never be run here', [true, true, true], array_map(fn (string $t): bool => str_starts_with($run($t)[0] ?? '', 'refused'), ['DISK=/dev/none', 'cd /boot', 'gunzip -f /tmp/none.gz']));
        $psize = fn (string $n): int => (int) $b->entry("MODEL_SERIAL-$n")['psize'];
        foreach (['tank' => 'sdh', 'tank2' => 'sdi', 'disk1' => 'sdc'] as $n => $dev) {
            symlink($dev, "{$b->tmp}/dev/by-id-ata-MODEL_SERIAL-$n");
            symlink("part-$n", "{$b->tmp}/dev/" . ($n === 'disk1' ? 'md1p1' : "by-id-ata-MODEL_SERIAL-$n-part1"));
        }
        symlink('part-disk2', "{$b->tmp}/dev/md2p1");
        $mdstat = fn (string ...$ids) => file_put_contents("{$b->tmp}/mdstat", "mdState=STARTED\n" . implode('', array_map(fn (int $i, string $id): string => "rdevId.$i=$id\nrdevName.$i=sd$i\n", range(1, count($ids)), $ids)));
        $mdstat('MODEL_SERIAL-disk1', 'MODEL_SERIAL-disk2');
        // one terminal: block after block, what a line sets stays for the next; $new: with empty folders
        $term = function (array $blocks, bool $new = true) use ($b, $run, $room): array {
            if ($new) {
                exec('rm -rf ' . escapeshellarg($room));
                mkdir("$room/boot", 0700, true);
                mkdir("$room/tmp", 0700, true);
            }
            return $run(strtr(implode("\n", $blocks), ["{$b->tmp}/heads" => "{$b->tmp}/heads", '/dev/disk/by-id/' => "{$b->tmp}/dev/by-id-", '/dev/' => "{$b->tmp}/dev/", '/proc/mdstat' => "{$b->tmp}/mdstat", '/boot/' => "$room/boot/", '/tmp/' => "$room/tmp/",
                'conv=fdatasync' => 'conv=fdatasync,notrunc']));           // onto a file dd cuts off what is behind; onto a device it can't
        };
        $says = fn (array $say): array => array_values(array_intersect($say, ['OK', 'STOP']));
        $ends = fn (string $dev): array => [(string) file_get_contents("{$b->tmp}/dev/$dev", false, null, 0, HIPPO_MIB), (string) file_get_contents("{$b->tmp}/dev/$dev", false, null, HIPPO_T_SIZE - HIPPO_MIB)];
        $back = function (string $dev, array $ends) use ($b): void {
            $h = fopen("{$b->tmp}/dev/$dev", 'r+');
            ftruncate($h, HIPPO_T_SIZE);
            fclose($h);
            $b->write($dev, 0, $ends[0]);
            $b->write($dev, HIPPO_T_SIZE - HIPPO_MIB, $ends[1]);
        };
        $sum = fn (string $dev): string => (string) hash_file('xxh3', "{$b->tmp}/dev/$dev");
        $cut = function (string $dev, int $size) use ($b): void {
            $h = fopen("{$b->tmp}/dev/$dev", 'c+');
            ftruncate($h, $size);
            fclose($h);
        };
        $slips = ['left out' => fn (string $t): string => (string) preg_replace('/^.*\n/', '', $t), 'without its «=»' => fn (string $t): string => (string) preg_replace('/^(if \w+)=/', '$1-', $t),
                  'another word' => fn (string $t): string => (string) preg_replace('/^if \w+=/', 'if DKSI=', $t)];
        $no = fn (string $slip): array => $slip === 'left out' ? [] : ['STOP'];             // without its `if` it is no command at all: neither word («STOP or nothing at all» on the sheet)
        $blank = [0, str_repeat("\0", 17408)];
        foreach (['as on the page' => $flat, 'as on paper' => $paper] as $how => $texts) {
            foreach (['tank' => 'sdh', 'disk1' => 'sdc'] as $name => $dev) {
                [$good, $whole] = [$ends($dev), $sum($dev)];
                $four = array_map(fn (string $k): string => $texts["$name table $k"], ['table', 'save', 'write', 'look']);
                foreach (['the first MiB wiped' => fn () => $b->write($dev, 0, str_repeat("\0", $dev === 'sdh' ? 17408 : 32768)), 'both ends of the table wiped' => function () use ($b, $dev): void {
                    $b->write($dev, 0, str_repeat("\0", 17408));
                    $dev === 'sdh' && $b->write($dev, HIPPO_T_SIZE - 33 * 512, str_repeat("\0", 33 * 512));
                }, 'another table over it' => function () use ($b, $dev): void {
                    $b->write($dev, 0, substr(hippoMakeGpt([[34, 90000]], id: 'x')[0], 0, 17408));
                    $dev === 'sdh' && $b->write($dev, HIPPO_T_SIZE - 33 * 512, substr(hippoMakeGpt([[34, 90000]], id: 'x')[1], -33 * 512));
                }] as $what => $accident) {
                    $accident();
                    [$hurt, $t] = [$ends($dev), $b->entry("MODEL_SERIAL-$name")['table']];
                    check("hippo sheet ($how): $name, $what: the disk is another one", $sum($dev) !== $whole);
                    $say = $term($four);
                    same("hippo sheet ($how): $name, $what: laid out, saved, written, looked at: OK each time, and the disk is as before, byte for byte", [['OK', 'OK', 'OK', 'OK'], 'OK', true], [$says($say), end($say), $sum($dev) === $whole]);
                    $saved = fn (string $k): string => (string) @file_get_contents((glob("$room/boot/$name-*-$k.img") ?: ["$room/none"])[0]);
                    same("hippo sheet ($how): $name, $what: … saved before: exactly what was written over, no byte more; and what is on the disk today was shown", [true, true, 1],
                        [$saved('start') === substr($hurt[0], 0, $t['keep']), $saved('end') === ($t['tail'] === null ? '' : substr($hurt[1], $t['tail'] - HIPPO_T_SIZE)), count(preg_grep('/^-d .*by-id-ata-MODEL_SERIAL-' . $name . '$/', $say))]);
                    $back($dev, $good);
                }
                // refused: nothing is written
                $b->write($dev, ...$blank);
                $hurt = $sum($dev);
                same("hippo sheet ($how): $name: nothing laid out: STOP from each of the others, nothing written", [['STOP', 'STOP', 'STOP'], $hurt], [$says($term(array_slice($four, 1))), $sum($dev)]);
                $say = $term([preg_replace('/\n[\w+\/=]{20,}(?=\n)/', '', $four[0], 1), $four[2]]);
                same("hippo sheet ($how): $name: a line of the table forgotten: STOP twice, nothing written", [['STOP', 'STOP'], $hurt], [$says($say), $sum($dev)]);
                $laid = $term([$four[0]]);
                $file = (glob("$room/tmp/$name-*-start") ?: ["$room/none"])[0];
                $raw = str_pad((string) @file_get_contents($file), 447, "\0");
                file_put_contents($file, substr_replace($raw, chr(ord($raw[446]) ^ 1), 446, 1));
                same("hippo sheet ($how): $name: … laid out well: OK; one bit of it another by then: STOP, nothing written", [['OK'], ['STOP'], $hurt], [$says($laid), $says($term([$four[2]], false)), $sum($dev)]);
                same("hippo sheet ($how): $name: looked at without having written: STOP", ['OK', 'STOP'], $says($term([$four[0], $four[3]])));
                $cut($dev, HIPPO_T_SIZE - 512);
                $hurt = $sum($dev);
                same("hippo sheet ($how): $name: a disk of another size: STOP, nothing written", [['OK', 'STOP', 'STOP'], $hurt], [$says($term(array_slice($four, 0, 3))), $sum($dev)]);
                $back($dev, $good);
            }
            // two disks of the same size, one after the other in one terminal
            [$one, $two] = [$ends('sdh'), $ends('sdi')];
            [$sum1, $sum2] = [$sum('sdh'), $sum('sdi')];
            $b->write('sdh', ...$blank);
            $b->write('sdi', ...$blank);
            $hurt = $sum('sdi');
            $first = array_map(fn (string $k): string => $texts["tank table $k"], ['table', 'save', 'write']);
            $say = $term([...$first, $texts['tank2 table table'], $texts['tank2 table write']]);
            same("hippo sheet ($how): two disks alike, the second one not saved first: each has its own table again", [array_fill(0, 5, 'OK'), $sum1, $sum2], [$says($say), $sum('sdh'), $sum('sdi')]);
            foreach ($slips as $slip => $f) {
                $back('sdi', $two);
                $b->write('sdi', ...$blank);
                foreach (['after its first block' => [$first[0]], 'after all of them' => $first] as $after => $done) {
                    $say = $term([...$done, $texts['tank2 table table'], $f($texts['tank2 table write'])]);
                    same("hippo sheet ($how): … the second one's first line $slip, $after of the first disk: never OK, and neither is written on", [[...array_fill(0, count($done) + 1, 'OK'), ...$no($slip)], $sum1, $hurt], [$says($say), $sum('sdh'), $sum('sdi')]);
                }
            }
            $back('sdh', $one);
            $back('sdi', $two);

            // the mark: the bytes at their place, and only where nothing stands
            foreach (['tank', 'tank2', 'disk1', 'disk2'] as $n) {
                $cut("part-$n", 0);
                $cut("part-$n", $psize($n === 'disk2' ? 'disk1' : $n));
                $b->at["part-$n"] = ["{$b->tmp}/dev/part-$n", 0];
            }
            $b->write('part-tank', 0, $xfs);
            $b->write('part-tank2', 0, "\0\0\0\0" . substr($xfs, 4));
            $was = $sum('part-tank');
            $mark = $texts['tank marks mark'];
            same("hippo sheet ($how): the mark: it stands there already: OK, nothing changed", [['OK'], $was], [$says($term([$mark])), $sum('part-tank')]);
            $b->write('part-tank', 0, "\0\0\0\0");
            same("hippo sheet ($how): … gone: OK, its very bytes at their place, nothing beside it", [['OK'], $was], [$says($term([$mark])), $sum('part-tank')]);
            $b->write('part-tank', 0, "\0\0\0\1");
            $hurt = $sum('part-tank');
            same("hippo sheet ($how): … something else stands at its place: STOP, nothing written", [['STOP'], $hurt], [$says($term([$mark])), $sum('part-tank')]);
            // several places: one of them taken — then none is written (its own type's word at each: another's would count as somebody else's, hippoOwn())
            $e4 = ['marks' => [[0, '58465342'], [389120, '58465342'], [$psize('tank') - 200000, '58465342'], [4096, '58465342']]] + $b->entry('MODEL_SERIAL-tank');
            $many = hippoSheetMarks($e4)[0][1];
            $b->write('part-tank', 0, "\0\0\0\0");
            $b->write('part-tank', 4096, 'full');
            $hurt = $sum('part-tank');
            same("hippo sheet ($how): … four places, the last one taken: STOP, not one of them written", [['STOP'], $hurt], [$says($term([$many])), $sum('part-tank')]);
            $b->write('part-tank', 4096, "\0\0\0\0");
            same("hippo sheet ($how): … all free: OK, every one at its place", [['OK'], '58465342', '58465342'], [$says($term([$many])), bin2hex((string) file_get_contents("{$b->tmp}/dev/part-tank", false, null, $psize('tank') - 200000, 4)), bin2hex((string) file_get_contents("{$b->tmp}/dev/part-tank", false, null, 4096, 4))]);
            $was = $sum('part-tank');
            // another file system's on a partition just as big: never onto the one before
            $other = hippoSheetMarks(['marks' => [[0, bin2hex('XFSB')]]] + $b->entry('MODEL_SERIAL-tank2'))[0][1];
            $empty = $sum('part-tank2');
            foreach ($slips as $slip => $f) {
                $say = $term([$mark, $f($other)]);
                same("hippo sheet ($how): … another disk's, its first line $slip: never OK, and neither is written on", [['OK', ...$no($slip)], $was, $empty], [$says($say), $sum('part-tank'), $sum('part-tank2')]);
            }
            $say = $term([$mark, $other]);
            same("hippo sheet ($how): … onto its own, not onto the one before", ['OK', $was, 'XFSB'], [end($say), $sum('part-tank'), file_get_contents("{$b->tmp}/dev/part-tank2", false, null, 0, 4)]);
            $cut('part-tank', $psize('tank') - 512);
            $b->write('part-tank', 0, "\0\0\0\0");
            $hurt = $sum('part-tank');
            same("hippo sheet ($how): … a partition of another size: STOP, nothing written", [['STOP'], $hurt], [$says($term([$mark])), $sum('part-tank')]);
            $mark1 = hippoSheetMarks(['marks' => [[0, bin2hex('XFSB')]]] + $b->entry('MODEL_SERIAL-disk1'))[0][1];
            [$p1, $p2] = [$sum('part-disk1'), $sum('part-disk2')];
            $mdstat('MODEL_SERIAL-disk2', 'MODEL_SERIAL-disk1');
            same("hippo sheet ($how): … an array disk that has changed places with one just as big: STOP, neither is written on", [['STOP'], $p1, $p2], [$says($term([$mark1])), $sum('part-disk1'), $sum('part-disk2')]);

            // the header: from the file that is there, handed to cryptsetup
            @unlink("{$b->tmp}/asked");
            $three = array_map(fn (string $k): string => $texts["disk1 head $k"], ['fetch', 'save', 'head']);
            same("hippo sheet ($how): the header, the disk at another place by now: STOP, cryptsetup is not even asked", [['OK', 'STOP', 'STOP'], false], [$says($term($three)), is_file("{$b->tmp}/asked")]);
            $mdstat('MODEL_SERIAL-disk1', 'MODEL_SERIAL-disk2');
            $b->write('part-disk1', 0, 'what is there');
            $say = $term($three);
            $file = "$room/tmp/" . hippoSheetName($b->entry('MODEL_SERIAL-disk1')) . '-header';
            $saved = (string) @file_get_contents((glob("$room/boot/disk1-*-header.img") ?: ["$room/none"])[0]);
            same("hippo sheet ($how): the header laid out, whole, what was there saved, and given back to its partition: OK each time; no copy of it stays in /tmp", [['OK', 'OK', 'OK'], [], "luksHeaderRestore {$b->tmp}/dev/md1p1 --header-backup-file $file", [HIPPO_MIB, 'what is there']],
                [$says($say), glob("$room/tmp/*"), trim((string) @file_get_contents("{$b->tmp}/asked")), [strlen($saved), substr($saved, 0, 13)]]);
            same("hippo sheet ($how): … laid out: whole, and for root alone", [['OK'], $u, '0600'], [$says($term([$three[0]])), hippoHead((string) @file_get_contents($file))['uuid'] ?? null, substr(sprintf('%o', (int) @fileperms($file)), -4)]);
            file_put_contents($file, 'LUKS another');
            same("hippo sheet ($how): … another file lies there: nothing is saved, nothing asked", [['STOP', 'STOP'], []], [$says($term([$three[1], $three[2]], false)), glob("$room/boot/*")]);
            @unlink("{$b->tmp}/asked");
            $cut('part-disk1', $psize('disk1') - 512);
            same("hippo sheet ($how): … a partition of another size: STOP, cryptsetup is not even asked", [['OK', 'STOP'], false], [$says($term([$three[0], $three[2]])), is_file("{$b->tmp}/asked")]);
            foreach ($slips as $slip => $f) {
                $say = $term([$mark, $f($three[2])]);
                same("hippo sheet ($how): … its first line $slip: never OK, cryptsetup is not even asked", [['STOP', ...$no($slip)], false], [$says($say), is_file("{$b->tmp}/asked")]);
            }
            same("hippo sheet ($how): … the header isn't in that folder: STOP", ['STOP'], $says($term([strtr($three[0], ['HEADER=' => 'HEADER=nowhere'])])));
        }
        same('hippo sheet: the header: from the file in the data folder, cryptsetup asks for itself (no -q)', ["if HEADER={$b->tmp}/heads &&", true, false],
            [strtok($sheets['disk1']['head'][0][1], "\n"), str_contains($sheets['disk1']['head'][2][1], ") </dev/null &&\n( mdcmd dump\n"), (bool) preg_match('/^\s*cryptsetup .* (?:-\w*q|--batch-mode)/m', $sheets['disk1']['head'][2][1])]);

        // every single number typed wrong once, in three ways: never a byte elsewhere, and OK only when all is as it was
        $wrong = function (string $text): array {
            $body = [];
            preg_match_all("/<<'EOF'.*?\nEOF$/ms", $text, $docs, PREG_OFFSET_CAPTURE);
            foreach ($docs[0] as [$t, $at]) {
                $body[] = [$at + 7, $at + strlen($t)];
            }
            preg_match_all('/[0-9a-f]{32}|\d+/', $text, $m, PREG_OFFSET_CAPTURE);
            $out = [];
            foreach ($m[0] as [$n, $at]) {
                if (!array_filter($body, fn (array $r): bool => $at >= $r[0] && $at < $r[1])) {
                    foreach ([($n[0] === '9' ? '1' : (ctype_digit($n[0]) ? (string) ($n[0] + 1) : '0')) . substr($n, 1), substr($n, 0, -1), $n . substr($n, -1)] as $x) {
                        $out["$n → $x at $at"] = substr_replace($text, $x, $at, strlen($n));
                    }
                }
            }
            return $out;
        };
        foreach (['tank' => 'sdh', 'disk1' => 'sdc'] as $name => $dev) {
            [$good, $whole] = [$ends($dev), $sum($dev)];
            $four = array_map(fn (string $k): string => $flat["$name table $k"], ['table', 'save', 'write', 'look']);
            $b->write($dev, ...$blank);
            $dev === 'sdh' && $b->write($dev, HIPPO_T_SIZE - 33 * 512, str_repeat("\0", 33 * 512));             // both ends hurt: one written and the other not would stand out
            [$bad, $hurt] = [$ends($dev), $sum($dev)];
            [$slip, $tried] = [[], 0];
            foreach ($four as $i => $block) {
                foreach ($wrong($block) as $what => $text) {
                    $say = $term($i === 3 ? [$four[0], $text] : array_replace(array_slice($four, 0, 3), [$i => $text]));
                    $now = $sum($dev);
                    $tried++;
                    // a number gone from the pattern (« | 0 »): the shell takes the whole block for nonsense and says neither OK nor STOP — the last word is then the block's before
                    if (!in_array($now, [$hurt, $whole], true) || count($says($say)) === ($i === 3 ? 2 : 3) && end($say) === 'OK' && $now !== $whole) {
                        $slip[] = "block $i: $what";
                    }
                    $now === $hurt || $back($dev, $bad);
                }
            }
            same("hippo sheet: $name: every number of the four blocks typed wrong, in three ways: the disk is as it was or whole again, never OK without that", [[], true], [$slip, $tried > 60]);
            $back($dev, $good);
        }
        $fresh = function () use ($cut, $psize, $b, $xfs): void {
            $cut('part-tank', 0);
            $cut('part-tank', $psize('tank'));
            $b->write('part-tank', 0, "\0\0\0\0" . substr($xfs, 4));
        };
        $fresh();
        [$hurt, $slip] = [$sum('part-tank'), []];
        $many = hippoSheetMarks($e4)[0][1];
        $term([$many]);
        $whole = $sum('part-tank');
        foreach ($wrong($many) as $what => $text) {
            $fresh();
            $say = $term([$text]);
            $now = $sum('part-tank');
            foreach ($e4['marks'] as [$at, $hex]) {
                $b->write('part-tank', $at, str_repeat("\0", intdiv(strlen($hex), 2)));
            }
            if ($sum('part-tank') !== $hurt || end($say) === 'OK' && $now !== $whole) {
                $slip[] = $what;
            }
        }
        same('hippo sheet: … the mark: nothing beside its places, and OK only with all of them', [[], true], [$slip, $whole !== $hurt]);

        // nothing where it can't be sure
        $e = $b->entry('MODEL_SERIAL-tank');
        same('hippo sheet: none without a name by its serial, with a name no command could take, with a broken copy, for a size that isn\'t whole sectors, without a serial', [[], [], [], [], []],
            [hippoSheet(['byid' => ''] + $e), hippoSheet(['byid' => 'ata-X; reboot'] + $e), hippoSheet(['table' => ['raw' => 'AAAA'] + $e['table']] + $e), hippoSheet(['size' => $e['size'] + 1] + $e), hippoSheet(['id' => '-_'] + $e)]);
        $e1 = $b->entry('MODEL_SERIAL-disk1');
        same('hippo sheet: … no mark and no header where nobody knows how big the partition is, or with a serial no command could take', [[], [], []], [hippoSheetMarks(['psize' => 0] + $e), hippoSheetHead(['psize' => 0] + $e1), hippoSheetHead(['id' => 'MODEL "X" $(id)'] + $e1)]);
        same('hippo sheet: … no mark for a parity disk, or an array disk without md, or with another place\'s; no header where another disk\'s stands', [[], [], [], []],
            [hippoSheetMarks($b->entry('MODEL_SERIAL-parity')), hippoSheetMarks(['md' => null] + $e1), hippoSheetMarks(['md' => 'md2p1'] + $e1), hippoSheetHead(['torn' => ['t' => 1, 'boot' => '', 'other' => true]] + $e1)]);
        same('hippo sheet: a name by the serial that stays: no letter, no partition', [true, true, false, false, false], array_map('hippoSafe', ['ata-WDC_WD80EFAX-68_ABC', 'nvme-Samsung_SSD_990.1:x', 'wwn-0x5000', 'ata-X_Y-part1', 'sda']));

        // for which disk at all, as the page has it
        $ini = readCfg("{$b->tmp}/lab/disks.ini", true);
        $page = fn (array $ini): array => array_column(array_map(fn (array $d): array => [$d['name'], [$d['sheet']['no'] ?? null, count($d['sheet']['table'] ?? []), count($d['sheet']['marks'] ?? []), count($d['sheet']['head'] ?? [])]],
            hippoFilePage(hippoFile(), hippoFileNow(hippoFile(), $ini, time(), "{$b->tmp}/lab/block"), [], [])['disks']), 1, 0);
        same('hippo sheet: on the page: nothing for a parity disk, nor for a pool of several disks: what happens then isn\'t proved', ['parity' => ['parity', 0, 0, 0], 'disk1' => [null, 4, 1, 3], 'tank' => ['pool', 0, 0, 0], 'tank2' => ['pool', 0, 0, 0]], $page($ini));
        $alone = $ini;
        unset($alone['tank2']);
        same('hippo sheet: … it had two when it was examined, now one is missing: the same', ['pool', 0, 0, 0], $page($alone)['tank']);
        $b->ini($alone);
        $b->exam();
        same('hippo sheet: … a pool of one disk: its table and its mark', [null, 4, 1, 0], $page($alone)['tank']);
        same('hippo sheet: … Unraid says it had three: nothing', ['pool', 0, 0, 0], $page(array_replace_recursive($alone, ['tank' => ['devicesSb' => '3']]))['tank']);
        $moved = $alone;
        unset($moved['disk1']);
        $moved['disk3'] = ['name' => 'disk3'] + $alone['disk1'];
        same('hippo sheet: … at another place since: examined first', ['moved', 0, 0, 0], $page($moved)['disk3']);
        // the page: each command marked, broken for the paper on the sheet itself
        $js = (string) file_get_contents(OFFICE_WEB . '/desks/hippocrash/desk.js');
        check('hippo sheet: the page marks its commands and breaks them on the sheet, before it is handed over', str_contains($js, "dataset.cmd = '1'") && preg_match('/Office\.paperCommands\(d\.body\);.*?outerHTML/s', $js) === 1);
        $css = (string) file_get_contents(OFFICE_WEB . '/desks/hippocrash/desk.css');
        same('hippo sheet: no button prints it, and whoever prints it or makes a PDF gets no command: they stand in the one part both styles leave out there', [false, true, true, 1, true],
            [str_contains($js, 'print()'), str_contains($js, '@media print{.hc-sheet-file{display:none}'), str_contains($css, '@media print{.hc-sheet-file{display:none}'), substr_count($js, "el('pre', 'code', code)"),
             preg_match("/only\\.append\\(el\\('h2', '', T\\(title\\)\\).*?el\\('pre', 'code', code\\).*?only\\.appendChild\\(b\\);/s", $js) === 1]);
        // what comes first: an encrypted disk's mark before its header, unless the header is what is broken; the files looked at before the copy goes; after the last OK a word for when it didn't help; a disk without a block is named with the reason
        $part = fn (string $what): string => preg_match("/^  part\\('$what', .*$/m", $js, $m) === 1 ? $m[0] : '';
        $order = function (string $line, string ...$keys): bool { $at = array_map(fn (string $k) => strpos($line, "'$k'"), $keys); $up = $at; sort($up); return !in_array(false, $at, true) && $at === $up; };
        same('hippo sheet: the page\'s order: the header after the mark, its copy on the flash deleted only once files opened, and what to do when they don\'t', [true, true, true],
            [$order($part('head'), 'h0', 'h1', 'h2', 'h3', 'open', 'not', 'h4'), $order($part('table'), 'open', 'not_table'), $order($part('marks'), 'm1', 'm0', 'm3', 'open', 'not_marks')]);
        check('hippo sheet: … a disk with no block and no other reason is named', str_contains($js, "['way', [...none('way'), ...bare]]"));
        foreach (['en', 'de', 'it', 'fr', 'es'] as $c) {
            $l = langFile(OFFICE_WEB . "/desks/hippocrash/lang/$c.json");
            same("hippo sheet: … the downloaded header: where to, and how its name ends; another table holds after so many days ($c)", [true, true, true, true],
                [str_contains($l['sheet.h1'], '/tmp'), str_contains($l['sheet.h1'], '.img.gz'), str_contains($l['file.changed_text'], ' ' . HIPPO_SPLIT . ' '), str_contains($l['board.table_changed'], ' ' . HIPPO_SPLIT . ' ')]);
        }
    } finally {
        $b->close();
    }
}

/**
 * An old sheet, a disk formatted since: before a block writes it asks blkid (the real one) what stands there today, and only what the record knows, or nothing, lets it go on. Every pair of the file systems
 * Unraid makes, and ext4 — and the accidents the blocks are for, which must still go on. The lab did the same with real file systems, tables and files (docs/DEVELOPMENT.md)
 */
function testHippoSheetKnown(): void
{
    $b = new HippoBench(hardeningTmp('hippo-known'));
    try {
        [$cmds, $room, $id] = ["{$b->tmp}/cmds", "{$b->tmp}/room", 'MODEL_SERIAL-tank'];
        hippoCommands($cmds, $b->tmp);
        [$size, $far, $psize] = [128 << 20, 2048 * 512, 256000 * 512];
        $all = ['xfs', 'btrfs', 'zfs', 'luks2', 'ext4'];
        $put = hippoPut(...);
        $ends = fn (array $e): array => [[0, $e[0]], [$size - HIPPO_MIB, $e[1]]];
        $made = fn (string $fs, bool $again = false, int $from = 0): array => [$from + hippoMade($fs, $again)[0], hippoMade($fs, $again)[1]];
        // the disk's own file and its partition's, each as one block needs it
        [$disk, $part] = ["{$b->tmp}/dev/by-id-ata-$id", "{$b->tmp}/dev/by-id-ata-$id-part1"];
        $run = fn (string ...$blocks): string => hippoRunBlocks($b, $cmds, $room, $blocks);
        $known = [];
        foreach ([...$all, 'zfs again', 'luks2 again'] as $w) {
            [$fs, $again] = explode(' ', "$w ");
            $put($part, $psize, [$made($fs, $again !== '')]);
            exec(escapeshellarg((string) bin('blkid')) . ' -p -s UUID -o value ' . escapeshellarg($part), $known[$w]);
        }
        same('hippo known: blkid knows each of the made-up ones by its uuid', array_map(fn (string $w): array => [hippoMade(explode(' ', $w)[0], str_contains($w, ' '))[4]], array_combine(array_keys($known), array_keys($known))), $known);

        $gpt = hippoMakeGpt([[2048, 258047]], $size, id: 'tank');
        $x = hippoMakeGpt([[40, 1999], [60000, 90000]], $size, id: 'x');
        $two = hippoMakeGpt([[34, 4095], [4096, 258047]], $size, id: 'two of them');
        [$wrong, $way, $harm, $both, $blank, $deep, $first, $broken] = [[], [], [], [], [], [], [], []];
        // an XFS and a ZFS at once: blkid has no word for it and says 2, as over nothing
        $put($part, $psize, [$made('xfs'), $made('zfs')]);
        exec(escapeshellarg((string) bin('blkid')) . ' -p -s UUID -s TYPE -o value ' . escapeshellarg($part), $says, $exit);
        same('hippo known: two file systems at once: blkid answers as if there were none', [[], 2], [$says, $exit]);
        foreach ($all as $old) {
            foreach (["{$b->tmp}/file.json", "{$b->tmp}/flash/file.json"] as $f) {
                @unlink($f);
            }
            $ini = hippoBenchServer($b, ['tank' => ['fsType' => $old === 'luks2' ? 'luks:xfs' : $old, 'uuid' => '']]);
            unset($ini['tank2']);
            $b->ini($ini);
            $b->disk('sdh', $gpt, [[1, $far, $psize]], "ata-$id", $size);
            [$from, $bytes, $at, $n, $uuid] = hippoMade($old);
            $b->write('sdh1', $from, $bytes);
            $b->marks['sdh1'] = [[$at, $n, $uuid], ...($old === 'luks2' ? [[16384, 6, $uuid]] : [])];
            $b->exam();
            $e = $b->entry($id);
            $mark = hippoSheetMarks($e)[0][1] ?? '';
            [$lay, , $write] = array_column(hippoSheet($e), 1) + ['', '', ''];
            // what they are for: go on
            $wiped = [[$at, str_repeat("\0", $n)], ...($old === 'luks2' ? [[16384, str_repeat("\0", 6)]] : [])];
            $whole = $put($part, $psize, [$made($old)]);
            $way["$old: its mark, nothing happened"] = [$run($mark), hash_file('xxh3', $part) === $whole];
            $put($part, $psize, [$made($old), ...$wiped]);
            $way["$old: its mark wiped"] = [$run($mark), hash_file('xxh3', $part) === $whole];
            if (in_array($old, ['xfs', 'btrfs'], true)) {
                // the mark goes back, and what it belongs to is broken all the same: wipefs wouldn't say so
                $put($part, $psize, [$made($old), ...$wiped, [$at + ($old === 'xfs' ? 200 : 236), "\xa5\x5a"]]);
                $broken[$old] = $run($mark);
                $put($part, $psize, [$made($old), ...$wiped, [$at + ($old === 'xfs' ? 200 : 236), "\xa5\x5a"]]);
                $broken["$old, an old ZFS known beside it"] = $run(hippoSheetMarks(['besides' => [[hippoMade('zfs')[4], 'zfs_member', 0]]] + $e)[0][1]);
            }
            $mine = [...$ends($gpt), $made($old, false, $far), ...array_map(fn (array $m): array => [$far + $m[0], $m[1]], hippoFarSign($old, $bytes, $psize))];
            $whole = $put($disk, $size, $mine);
            foreach (['nothing happened' => [], 'its beginning wiped' => [[0, str_repeat("\0", 32768)]], 'both ends wiped' => [[0, str_repeat("\0", 17408)], [$size - 16896, str_repeat("\0", 16896)]],
                'another table, nothing in it' => [[0, substr($x[0], 0, 17408)], [$size - 16896, substr($x[1], -16896)]],
                'another table of two, nothing in them' => [[0, substr($two[0], 0, 17408)], [$size - 16896, substr($two[1], -16896)]]] as $what => $hurt) {
                $put($disk, $size, [...$mine, ...$hurt]);
                $way["$old: its table, $what"] = [$run($lay, $write), hash_file('xxh3', $disk) === $whole];
            }
            // two at once, one of them the record's or neither: not one byte
            $was = $put($part, $psize, [$made('xfs'), $made('zfs')]);
            $both["$old, then two at once: the mark"] = [$run($mark), hash_file('xxh3', $part) === $was];
            foreach (['a new table, at the same place' => [...$ends(hippoMakeGpt([[2048, 258047]], $size, id: 'new')), $made('xfs', false, $far), $made('zfs', false, $far)],
                'no table left' => [$made('xfs', false, $far), $made('zfs', false, $far)], 'over the whole disk' => [$made('xfs'), $made('zfs')]] as $what => $is) {
                $was = $put($disk, $size, $is);
                $both["$old, then two at once: $what"] = [$run($lay, $write), hash_file('xxh3', $disk) === $was];
                $harm["$old, two at once: $what"] = hippoAskedOnce($write) !== $write && str_ends_with($run($lay, hippoAskedOnce($write)), 'OK') && hash_file('xxh3', $disk) !== $was;
            }
            // somebody's own table in the partition, a virtual machine's disk for one: blkid says 0 and not a word. The same table at the beginning of the whole disk is what the block is for
            foreach (['GPT' => hippoMakeGpt([[2048, 249999]], $psize, id: 'inner')[0], 'MBR' => hippoMakeMbr(2048, 200000)[0]] as $kind => $inner) {
                $was = $put($part, $psize, [[0, $inner]]);
                $deep["$old, then a $kind in the partition: the mark"] = [$run($mark), hash_file('xxh3', $part) === $was];
                foreach (['a new table' => $ends(hippoMakeGpt([[2048, 258047]], $size, id: 'new')), 'no table left' => []] as $what => $is) {
                    $was = $put($disk, $size, [...$is, [$far, $inner]]);
                    $deep["$old, then a $kind in the partition: $what"] = [$run($lay, $write), hash_file('xxh3', $disk) === $was];
                    $harm["$old, $kind in it: $what"] = str_ends_with($run($lay, hippoAskedOnce($write)), 'OK') && hash_file('xxh3', $disk) !== $was;
                }
            }
            // its own, and beside it one the record knows nothing of: blkid stops at the first and says its name alone
            if ($old === 'luks2') {
                $was = $put($disk, $size, [$made('luks2', false, $far), $made('btrfs', false, $far)]);
                exec(escapeshellarg((string) bin('blkid')) . ' -p -s UUID -o value -O ' . $far . ' -S ' . $psize . ' ' . escapeshellarg($disk), $first);
                $deep['luks2, and a btrfs beside it: the table'] = [$run($lay, $write), hash_file('xxh3', $disk) === $was];
                $harm['luks2, and a btrfs beside it'] = str_ends_with($run($lay, hippoAskedOnce($write)), 'OK') && hash_file('xxh3', $disk) !== $was;
            }
            // wipefs fails, or isn't there: nobody knows, so STOP — where everything else would go on
            foreach (['fails' => "#!/bin/bash\nexit 1\n", 'says nothing and fails late' => "#!/bin/bash\necho\nexit 4\n", 'missing' => null] as $what => $does) {
                unlink("$cmds/wipefs");
                $does === null || file_put_contents("$cmds/wipefs", $does) && chmod("$cmds/wipefs", 0700);
                $was = $put($disk, $size, []);
                $blank["$old, wipefs $what: the table"] = [$run($lay, $write), hash_file('xxh3', $disk) === $was];
                $was = $put($part, $psize, []);
                $blank["$old, wipefs $what: the mark"] = [$run($mark), hash_file('xxh3', $part) === $was];
                $does === null || unlink("$cmds/wipefs");
                symlink((string) bin('wipefs'), "$cmds/wipefs");
            }
            $put($disk, $size, []);
            $blank["$old, an empty disk"] = [$run($lay, $write), hash_file('xxh3', $disk, false) === $put($disk, $size, $ends($gpt))];
            // formatted since: not one byte
            foreach ([...array_diff($all, [$old]), ...array_intersect(["$old again"], array_keys($known))] as $new) {
                [$fs, $again] = [explode(' ', $new)[0], str_contains($new, ' ')];
                $was = $put($part, $psize, [$made($fs, $again)]);
                $wrong["$old, then $new: the mark"] = [$run($mark), hash_file('xxh3', $part) === $was];
                $bare = (string) preg_replace('/^case .*?\)" = 0 \] &&\n/ms', '', $mark);
                $harm["$old, then $new"] = $bare !== $mark && $run($bare) !== '' && hash_file('xxh3', $part) !== $was;
                foreach (['a new table, at the same place' => [...$ends(hippoMakeGpt([[2048, 258047]], $size, id: 'new')), $made($fs, $again, $far)],
                    'a new table, at another place' => [...$ends(hippoMakeGpt([[8192, 258047]], $size, id: 'new')), $made($fs, $again, 8192 * 512)],
                    'a new table of two, in its second, which the record knows nothing of' => [...$ends($two), $made($fs, $again, 4096 * 512)],
                    'no table left' => [$made($fs, $again, $far)], 'over the whole disk' => [$made($fs, $again)]] as $what => $is) {
                    $was = $put($disk, $size, $is);
                    $wrong["$old, then $new: $what"] = [$run($lay, $write), hash_file('xxh3', $disk) === $was];
                }
            }
        }
        same('hippo known: the accidents the blocks are for: they go on, and all is as it was', [], array_filter($way, fn (array $x): bool => !in_array($x, [['OK', true], ['OK OK', true]], true)));
        same('hippo known: the mark wiped and two bytes of the superblock wrong as well: no OK, the disk wouldn\'t open', array_fill_keys(['xfs', 'xfs, an old ZFS known beside it', 'btrfs', 'btrfs, an old ZFS known beside it'], 'STOP'), $broken);
        same('hippo known: formatted since, every pair, the mark and the table: STOP, not one byte written', [], array_filter($wrong, fn (array $x): bool => !in_array($x, [['STOP', true], ['OK STOP', true]], true)));
        same('hippo known: … this many of each', [35, 132], [count($way), count($wrong)]);
        same('hippo known: … without the question an old btrfs mark would go into a new XFS: its place is zeros there', true, $harm['btrfs, then xfs']);

        same('hippo known: two file systems at once, the mark and the table: STOP, not one byte written', [20, []], [count($both), array_filter($both, fn (array $x): bool => !in_array($x, [['STOP', true], ['OK STOP', true]], true))]);
        same('hippo known: … with the question as it was the table would go over them', 15, count(array_filter($harm, fn (bool $x, string $k): bool => $x && str_contains($k, 'two at once'), ARRAY_FILTER_USE_BOTH)));
        same('hippo known: a table in the partition, or another file system beside its own: STOP, not one byte written', [31, [], [hippoMade('luks2')[4]]], [count($deep), array_filter($deep, fn (array $x): bool => !in_array($x, [['STOP', true], ['OK STOP', true]], true)), $first]);
        same('hippo known: … asked with blkid alone every one of them would be written over', [20, true], [count(array_filter($harm, fn (bool $x, string $k): bool => $x && str_contains($k, ' in it: '), ARRAY_FILTER_USE_BOTH)), $harm['luks2, and a btrfs beside it']]);
        $empty = array_filter($blank, fn (string $k): bool => str_ends_with($k, 'an empty disk'), ARRAY_FILTER_USE_KEY);
        same('hippo known: wipefs fails or is missing: STOP, not one byte written', [30, []], [count($blank) - count($empty), array_filter(array_diff_key($blank, $empty), fn (array $x): bool => !in_array($x, [['STOP', true], ['OK STOP', true]], true))]);
        same('hippo known: a disk with nothing on it: the table goes onto it', array_fill(0, 5, ['OK OK', true]), array_values($empty));
        // what another system left at the disk's end, long before: no reason to stop — the same thing at its beginning is one
        [$tail, $bytes] = $made('zfs', false, $size - 262144);              // the last of a whole disk's four labels
        $whole = $put($disk, $size, [...$mine, [$tail, $bytes]]);
        exec(escapeshellarg((string) bin('blkid')) . ' -p -s UUID -o value -O 0 -S ' . $size . ' ' . escapeshellarg($disk) . ' 2>/dev/null', $sees);
        $put($disk, $size, [...$mine, [$tail, $bytes], [0, str_repeat("\0", 32768)]]);
        same('hippo known: a rest of an old ZFS at the disk\'s end, the table wiped: blkid sees it, the block goes on, and the rest stays as it was', [[hippoMade('zfs')[4]], 'OK OK', true], [$sees, $run($lay, $write), hash_file('xxh3', $disk) === $whole]);

        // the record's own at the partition's beginning and somebody's only at its very end, where a ZFS keeps its last label
        $was = $put($disk, $size, [...$mine, $made('zfs', false, $far + $psize - 262144), [0, str_repeat("\0", 32768)]]);
        same('hippo known: … the same rest at the end of the partition: something else may be in there: STOP, and no copy of it stays', ['OK STOP', true, []], [$run($lay, $write), hash_file('xxh3', $disk) === $was, glob("$room/tmp/*-{now,piece}", GLOB_BRACE)]);
        $put($disk, $size, []);
        same('hippo known: no copy stays after an OK either', ['OK OK', []], [$run($lay, $write), glob("$room/tmp/*-{now,piece}", GLOB_BRACE)]);
        // a place that reads the first time and not the second: whichever of its reads fails, in the question or in the copy for it
        unlink("$cmds/dd");
        file_put_contents("$cmds/dd", "#!/bin/bash\ncase \"\$*\" in if=*count_bytes*) n=\$(( \$(<{$b->tmp}/reads) + 1 )); echo \$n > {$b->tmp}/reads; [ \$n != \$(<{$b->tmp}/fails) ] || exit 1;; esac\nexec " . bin('dd') . " \"\$@\"\n");
        chmod("$cmds/dd", 0700);
        $torn = [];
        // … and one that says all is well and brought nothing: the copy is a hole then, and a hole says «nothing there»
        $real = (string) file_get_contents("$cmds/dd");
        foreach (['into the copy' => '*of=*-now*) exit 0;;', 'from the disk' => '*of=*-piece*) : > "$(set -- "$@"; for a; do case $a in of=*) echo "${a#of=}";; esac; done)"; exit 0;;'] as $which => $lie) {
            file_put_contents("$cmds/dd", "#!/bin/bash\ncase \"\$*\" in $lie esac\nexec " . bin('dd') . " \"\$@\"\n");
            $was = $put($disk, $size, [$made('xfs', false, $far), $made('zfs', false, $far)]);
            same("hippo known: nothing came $which, and nobody complained: STOP, not one byte written", ['OK STOP', true], [$run($lay, $write), hash_file('xxh3', $disk) === $was]);
        }
        file_put_contents("$cmds/dd", $real);
        for ($i = 1; $i <= 40; $i++) {
            file_put_contents("{$b->tmp}/reads", "0\n");
            file_put_contents("{$b->tmp}/fails", "$i\n");
            $was = $put($disk, $size, []);
            $said = $run($lay, $write);
            if ((int) file_get_contents("{$b->tmp}/reads") < $i) {
                break;
            }
            $torn[$i] = [$said, hash_file('xxh3', $disk) === $was];
        }
        unlink("$cmds/dd");
        symlink((string) bin('dd'), "$cmds/dd");
        same('hippo known: any one of its reads fails: STOP, not one byte written', [true, [['OK STOP', true]]], [count($torn) >= 8 && $said === 'OK OK', array_values(array_unique($torn, SORT_REGULAR))]);

        // a partition the record knows besides (a pool beside what the server starts from) has a uuid of its own: no reason to stop. At its own place only
        foreach (["{$b->tmp}/file.json", "{$b->tmp}/flash/file.json"] as $f) {
            @unlink($f);
        }
        $b->ini($ini);
        $two = hippoMakeGpt([[2048, 8191], [8192, 258047]], $size, id: 'two');
        $b->disk('sdh', $two, [[1, $far, 6144 * 512], [2, 8192 * 512, 249856 * 512]], "ata-$id", $size);
        $ini['tank']['deviceSb'] = 'sdh2';
        $b->ini($ini);
        $b->write('sdh1', ...$made('ext4'));
        $b->write('sdh2', ...$made('xfs'));
        $b->marks = ['sdh2' => [[0, 4, hippoMade('xfs')[4]]]] + $b->marks;
        $b->exam();
        $e = $b->entry($id);
        [$lay, , $write] = array_column(hippoSheet($e), 1) + ['', '', ''];
        $mine = [...$ends($two), $made('ext4', false, $far), $made('xfs', false, 8192 * 512)];
        $whole = $put($disk, $size, $mine);
        $put($disk, $size, [...$mine, [512, str_repeat("\0", 16896)]]);         // the copy at the end still tells of both, for sfdisk too: it wants the very first sector
        same('hippo known: a second partition the record knows, with another file system in it: goes on', [2, 'OK OK', true], [$e['part'], $run($lay, $write), hash_file('xxh3', $disk) === $whole]);
        $was = $put($disk, $size, [...$ends(hippoMakeGpt([[2048, 6143], [8192, 258047]], $size, id: 'new')), $made('ext4', false, $far), $made('xfs', false, 8192 * 512)]);
        same('hippo known: … the same one in a partition of another size: STOP', ['OK STOP', true], [$run($lay, $write), hash_file('xxh3', $disk) === $was]);

        // the uuid gets into a pattern of the shell: letters, digits and lines, else there is no block. Without one: only an empty place will do
        $bad = ['*', 'a)b;c', "x\ny", 'a_bcd', '$(id)', 77, str_repeat('a', 41)];
        same('hippo known: an odd uuid in the record: no block for table or mark, no header by it', [[], [], []], [array_filter($bad, fn ($u): bool => hippoSheet(['uuid' => $u] + $e) !== []), array_filter($bad, fn ($u): bool => hippoSheetMarks(['uuid' => $u] + $e) !== []),
            array_filter($bad, fn ($u): bool => hippoSheetHead(['head' => ['uuid' => $u]] + $e) !== [])]);
        same('hippo known: … none at all: the table over nothing, or over another table alone; no mark, for nobody could say afterwards that it is the one', [4, true, []],
            [count(hippoSheet(['uuid' => ''] + $e)), str_contains(hippoSheet(['uuid' => ''] + $e)[2][1], "  0 | 2) ;;\n      *) exit 1;; esac\n"), hippoSheetMarks(['uuid' => ''] + $e)]);

        // the page: something else seen on it: no blocks to paste, and it says why
        $now = fn (): array => hippoFileNow(hippoFile(), $ini, time(), "{$b->tmp}/lab/block")['tank'];
        $says = fn (array $x): array => [$x['state'], $x['head'], $x['way'], hippoSheetOf($x['e'], 'tank', $x['d'])['no']];
        same('hippo known: the page: as it was: a way back', ['ok', null, ['table' => true, 'marks' => true, 'head' => false], null], $says($now()));
        $none = ['table' => false, 'marks' => false, 'head' => false];
        $ini['tank']['fsStatus'] = 'Unmountable: wrong or no file system';
        $b->ini($ini);
        $b->marks['sdh2'] = [[65600, 8, hippoMade('btrfs')[4]]];
        $b->write('sdh2', ...$made('btrfs'));
        $b->exam();
        same('hippo known: … another file system on it: none, for the table neither', ['mark', null, $none, 'other'], $says($now()));
        $b->marks['sdh2'] = [];
        $b->exam();
        same('hippo known: … only its mark gone: there it is again', ['mark', null, ['table' => true, 'marks' => true, 'head' => false], null], $says($now()));
        $b->disk('sdh', hippoMakeGpt([[4096, 258047]], $size, id: 'new'), [[1, 4096 * 512, 253952 * 512]], "ata-$id", $size);
        $ini['tank']['deviceSb'] = 'sdh1';
        $b->ini($ini);
        $b->marks = ['sdh1' => [[0, 4, 'cccccccc-0001-4000-8000-000000000001']]];
        $b->write('sdh1', 0, 'XFSB');
        $b->exam();
        same('hippo known: … another table with something of its own in it: none', ['changed', null, $none, 'other'], $says($now()));
        $b->marks = [];
        $b->write('sdh1', 0, str_repeat("\0", 65536 + 4096));
        $b->exam();
        same('hippo known: … another table and nothing in it: that is the accident', ['gone', null, ['table' => true, 'marks' => true, 'head' => false], null], $says($now()));

        // an old ZFS's labels stood beside the XFS when all was well: the record knows both, and a table or mark that is gone comes back
        foreach (["{$b->tmp}/file.json", "{$b->tmp}/flash/file.json"] as $f) {
            @unlink($f);
        }
        $ini = hippoBenchServer($b, ['tank' => ['fsType' => 'xfs', 'uuid' => '']]);
        unset($ini['tank2']);
        $b->ini($ini);
        $b->disk('sdh', $gpt, [[1, $far, $psize]], "ata-$id", $size);
        [$xfs, $zfs] = [hippoMade('xfs'), hippoMade('zfs')];
        $b->write('sdh1', $xfs[0], $xfs[1]);
        $b->write('sdh1', $zfs[0], $zfs[1]);
        $b->marks['sdh1'] = [[0, 4, $xfs[4]], [16384, 16, $zfs[4]]];
        $b->exam();
        $e = $b->entry($id);
        [$lay, , $write] = array_column(hippoSheet($e), 1) + ['', '', ''];
        $mark = hippoSheetMarks($e)[0][1] ?? '';
        $whole = $put($disk, $size, [...$ends($gpt), $made('xfs', false, $far), $made('zfs', false, $far)]);
        $put($disk, $size, [...$ends($gpt), $made('xfs', false, $far), $made('zfs', false, $far), [0, str_repeat("\0", 32768)]]);
        $says = [$e['uuid'], $e['besides'], $run($lay, $write), hash_file('xxh3', $disk) === $whole];
        $whole = $put($part, $psize, [$made('xfs'), $made('zfs'), [16384, str_repeat("\0", 16)]]);
        $put($part, $psize, [$made('xfs'), $made('zfs'), [0, str_repeat("\0", 4)], [16384, str_repeat("\0", 16)]]);
        same('hippo known: two at once, and both in the record: the table goes back, and of the marks its own alone', [$xfs[4], [[$zfs[4], 'x', 0]], 'OK OK', true, 'OK', true], [...$says, $run($mark), hash_file('xxh3', $part) === $whole]);
        // its own mark alone is gone: blkid names the old one, which the record knows
        $whole = $put($part, $psize, [$made('xfs'), $made('zfs')]);
        $put($part, $psize, [$made('xfs'), $made('zfs'), [0, str_repeat("\0", 4)]]);
        $says = [$run($mark), hash_file('xxh3', $part) === $whole];
        $whole = $put($disk, $size, [...$ends($gpt), $made('xfs', false, $far), $made('zfs', false, $far), [$far, str_repeat("\0", 4)]]);
        $put($disk, $size, [...$ends($gpt), $made('xfs', false, $far), $made('zfs', false, $far), [$far, str_repeat("\0", 4)], [0, str_repeat("\0", 32768)]]);
        same('hippo known: … only the old one still stands there: the right disk all the same, the mark and the table go back', ['OK', true, 'OK OK', true], [...$says, $run($lay, $write), hash_file('xxh3', $disk) === $whole]);
        $was = $put($disk, $size, [$made('xfs', false, $far), $made('zfs', true, $far)]);
        same('hippo known: … another ZFS than the one the record knows beside it: STOP', ['OK STOP', true], [$run($lay, $write), hash_file('xxh3', $disk) === $was]);
        $ini['tank']['fsStatus'] = 'Unmountable: wrong or no file system';
        $b->ini($ini);
        $b->marks['sdh1'] = [[0, 4, $xfs[4]], [16384, 16, $zfs[4]], [65600, 8, hippoMade('btrfs')[4]]];
        $b->exam();
        same('hippo known: … what comes beside it while the disk can\'t be mounted isn\'t taken into the record', [[$zfs[4], 'x', 0]], $b->entry($id)['besides']);
    } finally {
        $b->close();
    }
}

/** Any one line of the blocks lost on the way from the sheet to the terminal, over what they must not touch: two file systems at once, a table in the partition. Not one byte, whatever it says */
function testHippoSheetLost(): void
{
    $b = new HippoBench(hardeningTmp('hippo-lost'));
    try {
        [$cmds, $room, $id, $size, $far, $psize] = ["{$b->tmp}/cmds", "{$b->tmp}/room", 'MODEL_SERIAL-tank', 128 << 20, 2048 * 512, 256000 * 512];
        hippoCommands($cmds, $b->tmp);
        $ini = hippoBenchServer($b, ['tank' => ['fsType' => 'btrfs', 'uuid' => '']]);
        unset($ini['tank2']);
        $b->ini($ini);
        $b->disk('sdh', hippoMakeGpt([[2048, 258047]], $size, id: 'tank'), [[1, $far, $psize]], "ata-$id", $size);
        [$from, $bytes, $at, $n, $uuid] = hippoMade('btrfs');           // its mark stands where an XFS and a ZFS have zeros: their bytes alone wouldn't stop the block
        $b->write('sdh1', $from, $bytes);
        $b->marks['sdh1'] = [[$at, $n, $uuid]];
        $b->exam();
        $e = $b->entry($id);
        [$lay, , $write] = array_column(hippoSheet($e), 1) + ['', '', ''];
        $mark = hippoSheetMarks($e)[0][1] ?? '';
        [$disk, $part] = ["{$b->tmp}/dev/by-id-ata-$id", "{$b->tmp}/dev/by-id-ata-$id-part1"];
        [$xfs, $zfs, $inner] = [hippoMade('xfs'), hippoMade('zfs'), hippoMakeGpt([[2048, 249999]], $psize, id: 'inner')[0]];
        $lies = ['two file systems' => fn (int $o): array => [[$o + $xfs[0], $xfs[1]], [$o + $zfs[0], $zfs[1]]], 'a table in the partition' => fn (int $o): array => [[$o, $inner]]];
        // the same disk encrypted: the header's block
        $ini['tank']['fsType'] = 'luks:xfs';
        $b->ini($ini);
        $b->write('sdh1', 0, hippoMade('luks2')[1]);
        $b->marks['sdh1'] = [[0, 6, hippoMade('luks2')[4]], [16384, 6, hippoMade('luks2')[4]]];
        unlink("{$b->tmp}/file.json");
        unlink("{$b->tmp}/flash/file.json");
        hippoSetHeads(true);
        $b->exam();
        [$fetch, , $head] = array_column(hippoSheetHead((array) $b->entry($id)), 1) + ['', '', ''];
        [$slip, $tried, $harm] = [[], 0, []];
        foreach ($lies as $what => $is) {
            foreach (['the header' => [[$fetch], $head, $part, $psize, 0], 'the table' => [[$lay], $write, $disk, $size, $far], 'the mark' => [[], $mark, $part, $psize, 0]] as $which => [$before, $block, $file, $long, $o]) {
                $was = hippoPut($file, $long, $is($o));
                $harm[] = str_ends_with(hippoRunBlocks($b, $cmds, $room, [...$before, hippoAskedOnce($block)]), 'OK') || hash_file('xxh3', $file) !== $was;
                $lines = explode("\n", $block);
                foreach ($lines as $i => $line) {
                    $was = hippoPut($file, $long, $is($o));
                    $said = hippoRunBlocks($b, $cmds, $room, [...$before, implode("\n", array_diff_key($lines, [$i => 1]))]);
                    $tried++;
                    if ($said === 'refused' || hash_file('xxh3', $file) !== $was) {
                        $slip[] = "$which over $what, lost: $line ($said)";
                    }
                }
            }
        }
        same('hippo lost: each line of the table\'s, the mark\'s and the header\'s block lost once, over two file systems and over a table in the partition: not one byte written', [[], true], [$slip, $tried > 200]);
        same('hippo lost: … asked with blkid alone every one of them writes', array_fill(0, 6, true), $harm);
    } finally {
        $b->close();
    }
}

/** The right disk, and it runs: its file system writes into the very places the blocks look at while they look. That is no reason to stop */
function testHippoSheetRuns(): void
{
    $b = new HippoBench(hardeningTmp('hippo-runs'));
    $p = null;
    try {
        [$cmds, $room, $id, $size, $far, $psize] = ["{$b->tmp}/cmds", "{$b->tmp}/room", 'MODEL_SERIAL-tank', 128 << 20, 2048 * 512, 256000 * 512];
        hippoCommands($cmds, $b->tmp);
        $ini = hippoBenchServer($b, ['tank' => ['fsType' => 'xfs', 'uuid' => '']]);
        unset($ini['tank2']);
        $b->ini($ini);
        [$start, $end] = hippoMakeGpt([[2048, 258047]], $size, id: 'tank');
        $b->disk('sdh', [$start, $end], [[1, $far, $psize]], "ata-$id", $size);
        [$from, $bytes, $at, $n, $uuid] = hippoMade('xfs');
        $b->write('sdh1', $from, $bytes);
        $b->marks['sdh1'] = [[$at, $n, $uuid]];
        $b->exam();
        $e = (array) $b->entry($id);
        [$lay, , $write, $look] = array_column(hippoSheet($e), 1) + ['', '', '', ''];
        $mark = hippoSheetMarks($e)[0][1] ?? '';
        foreach (['the table' => ["by-id-ata-$id", $size, [[0, $start], [$size - HIPPO_MIB, $end], [$far + $from, $bytes]], $far, [$lay, $write, $look], 'OK OK OK'], 'the mark' => ["by-id-ata-$id-part1", $psize, [[$from, $bytes]], 0, [$mark], 'OK']] as $what => [$name, $long, $is, $o, $blocks, $ok]) {
            $file = "{$b->tmp}/dev/$name";
            hippoPut($file, $long, $is);
            // a counter at both ends of the partition, five thousand times a second; it goes with this test, and by itself after a minute
            $writes = '$h = fopen($argv[1], "r+"); for ($i = 1; ; $i++) { foreach ([$argv[2], $argv[3]] as $at) { fseek($h, (int) $at); fwrite($h, pack("P", $i)); } usleep(200); }';
            $io = [];
            $p = proc_open(hippoShellAlone([PHP_BINARY, '-d', 'auto_prepend_file=', '-r', $writes, '--', $file, (string) ($o + (3 << 20)), (string) ($o + $psize - (1 << 20))], 60), array_fill(0, 3, ['file', '/dev/null', 'r+']), $io);
            $count = function () use ($file, $o): int { return (int) (unpack('P', (string) file_get_contents($file, false, null, $o + (3 << 20), 8))[1] ?? 0); };
            for ($till = microtime(true) + 10; $count() === 0 && microtime(true) < $till; usleep(20000));
            [$says, $before] = [[], $count()];
            for ($i = 0; $i < 8; $i++) {
                $says[] = hippoRunBlocks($b, $cmds, $room, $blocks);
            }
            $after = $count();
            usleep(50000);
            same("hippo runs: $what, while the disk's file system writes: OK, every time", [array_fill(0, 8, $ok), true, true], [$says, $before > 0 && $after > $before, $count() > $after]);
            proc_terminate($p, 9);
            proc_close($p);
            $p = null;
        }
    } finally {
        is_resource($p) && proc_terminate($p, 9);
        $b->close();
    }
}

/** What stands beside a disk's own file system: whose each mark is, what of it gets into the record, and what the page says of it */
function testHippoBesides(): void
{
    [$x, $z, $y] = ['11111111-1111-4111-8111-111111111111', '7777777777777777777', '22222222-2222-4222-8222-222222222222'];
    $sign = fn (string $uuid, string $type, string $usage = 'filesystem'): array => ['uuid' => $uuid, 'type' => $type, 'usage' => $usage];
    [$xfs, $zfs, $lvm] = [$sign($x, 'xfs'), $sign($z, 'zfs_member'), $sign('abcdef-1234', 'LVM2_member', 'raid')];
    $knows = ['uuid' => $x, 'besides' => [[$z, 'zfs_member', 0]]];
    foreach (['the one of the type it runs with, whatever comes first' => [$x, [$lvm, $zfs, $xfs], [], 'xfs', true, ''],
        'the one the server names' => [$y, [$xfs, $sign($y, 'xfs')], $knows, 'xfs', true, $y],
        'two of its type: the record\'s' => [$x, [$sign($y, 'xfs'), $xfs], $knows, 'xfs', true, ''],
        'it runs, and only something of another type stands there: its own is gone' => [null, [$zfs, $lvm], $knows, 'xfs', true, ''],
        'it can\'t be mounted: the record\'s' => [$x, [$zfs, $xfs], $knows, null, false, ''],
        'it can\'t be mounted, only the old one the record knows: its own is gone' => [null, [$zfs], $knows, null, false, ''],
        'it can\'t be mounted, and somebody else\'s stands there: that one' => [$y, [$zfs, $sign($y, 'btrfs')], $knows, null, false, ''],
        'nothing with a uuid' => ['', [$sign('', 'dos', 'partition-table')], $knows, null, false, '']] as $what => [$want, $signs, $e, $type, $up, $named]) {
        same("hippo besides: whose is it: $what", $want, hippoOwnUuid($signs, $e, $type, $up, $named));
    }

    // an entry from before 2.1.2: one list for all, and not a word about whose each is
    $old = ['name' => 'tank', 'uuid' => $x, 'fs' => 'xfs', 'luks' => false, 'marks' => [[0, '58465342'], [16384, '01010000000000000000000100000024'], [278528, '01010000000000000000000100000024']]];
    same('hippo besides: an entry from before: its own mark, and beside it one nobody knows the uuid of', [[[0, '58465342']], [[null, 'zfs_member', 0]]], [hippoOwn($old)['marks'], hippoOwn($old)['besides']]);
    same('hippo besides: … twice is the same', true, hippoOwn($old) == hippoOwn(hippoOwn($old)));
    $own = hippoOwn(['fs' => 'zfs', 'marks' => [[0, 'aa'], [126976, '0cb1ba0000000000'], [1, '58465342']]]);
    same('hippo besides: … a ZFS keeps what isn\'t surely somebody else\'s', [[[0, 'aa'], [126976, '0cb1ba0000000000']], [[null, 'xfs', 0]]], [$own['marks'], $own['besides']]);
    same('hippo besides: … both halves of a LUKS header are its own', [], hippoOwn(['fs' => 'xfs', 'luks' => true, 'marks' => [[0, '4c554b53babe'], [16384, '534b554cbabe']]])['besides']);

    // … and back on 2.1.1 for a while: all in one list again, `besides` as it was - also for what no name is known for here (an LVM's)
    $forth = fn (string $fs, string ...$hex): array => hippoOwn(['fs' => $fs, 'besides' => [[$z, 'zfs_member', 0]], 'marks' => array_map(fn (string $h): array => [0, $h], $hex)]);
    same('hippo besides: back on 2.1.1 and forth: an LVM\'s beside an XFS\'s is not its own', [[[0, '58465342']], [[null, '', 0]]], [$forth('xfs', '58465342', '4c564d3220303031')['marks'], $forth('xfs', '58465342', '4c564d3220303031')['besides']]);
    same('hippo besides: … its own alone leaves what is known beside it', [[[0, '58465342']], [[$z, 'zfs_member', 0]]], [$forth('xfs', '58465342')['marks'], $forth('xfs', '58465342')['besides']]);
    same('hippo besides: … a ZFS\'s with no name here stays its own', [[[0, '0cb1ba0000000000'], [0, 'aa']], [[$z, 'zfs_member', 0]]], [$forth('zfs', '0cb1ba0000000000', 'aa')['marks'], $forth('zfs', '0cb1ba0000000000', 'aa')['besides']]);

    // the sheet
    same('hippo besides: the sheet says beforehand when its blocks will stop: not known by uuid · has none · known · nothing there', ['unread', 'nameless', null, null],
        array_map(fn (array $s): ?string => hippoSheetBeside(['marks' => [], 'besides' => $s]), [[[null, 'zfs_member', 0], ['', 'dos', 0]], [['', 'dos', 0]], [[$z, 'zfs_member', 0]], []]));

    $b = new HippoBench(hardeningTmp('hippo-besides'));
    try {
        $id = 'MODEL_SERIAL-tank';
        $ini = hippoBenchServer($b, ['tank' => ['fsType' => 'xfs', 'uuid' => '']]);
        unset($ini['tank2']);
        $b->ini($ini);
        $nv = (string) hex2bin('01010000000000000000000100000024');
        $b->write('sdh1', 0, 'XFSB');
        $b->write('sdh1', 16384, $nv);
        [$a, $c] = [['offset' => '0x4000', 'length' => '16', 'type' => 'zfs_member', 'usage' => 'filesystem', 'uuid' => $z], ['offset' => '0x0', 'length' => '4', 'type' => 'xfs', 'usage' => 'filesystem', 'uuid' => $x]];
        $there = function (array ...$signs) use ($b): void { $b->say['sdh1']['marks'] = [0, (string) json_encode(['signatures' => $signs])]; $b->exam(); };
        $good = ['uuid' => $x, 'marks' => [[0, '58465342']], 'besides' => [[$z, 'zfs_member', 0]], 'mark' => null];
        $is = fn (): array => array_replace($good, array_intersect_key($b->entry($id) ?? [], $good));
        $page = fn (?array $on = null): array => array_column(hippoFilePage(hippoFile(), hippoFileNow(hippoFile(), $on ?? $ini, time(), "{$b->tmp}/lab/block"), [], [], $on ?? $ini)['disks'], null, 'name')['tank'];
        $there($a, $c);
        same('hippo besides: wipefs names the old one first: the record knows all the same which is its own', $good, $is());
        same('hippo besides: the page: it stands there, and it isn\'t new', [[['type' => 'zfs_member', 't' => 0]], null], [$page()['beside'], $page()['sheet']['beside']]);

        // an entry as 2.1.1 wrote it, its first uuid the old one's
        hippoFileChange(function (array $f) use ($id, $z, $nv): array {
            $f['disks'][$id] = ['uuid' => $z, 'marks' => [[16384, bin2hex($nv)], [0, '58465342']]] + array_diff_key($f['disks'][$id], ['besides' => 1]);
            return $f;
        });
        same('hippo besides: as 2.1.1 wrote it: the sheet says so', 'unread', $page()['sheet']['beside']);
        $there($a, $c);
        same('hippo besides: … examined once while it runs: the record is right, no alarm, no word of it any more', [$good, null], [$is(), $page()['sheet']['beside']]);

        // back on 2.1.1 for a while: it puts every mark into one list again and leaves `besides` as it was
        hippoFileChange(function (array $f) use ($id, $nv): array { $f['disks'][$id]['marks'] = [[0, '58465342'], [16384, bin2hex($nv)]]; return $f; });
        same('hippo besides: back on 2.1.1 and forth again: not known exactly, and the sheet says so', [[[0, '58465342']], [[null, 'zfs_member', 0]], 'unread'], [hippoFile()['disks'][$id]['marks'], hippoFile()['disks'][$id]['besides'], $page()['sheet']['beside']]);
        $there($a, $c);
        same('hippo besides: … examined once: right again, and no alarm', [$good, null], [$is(), $page()['sheet']['beside']]);

        // somebody wiped the old one on purpose: nothing is missing, and no block brings it back
        $there($c);
        same('hippo besides: the old one wiped on purpose: no alarm, and it is out of the record', ['besides' => []] + $good, ['besides' => $is()['besides']] + $is());
        $mark = hippoSheetMarks((array) $b->entry($id))[0][1] ?? '';
        same('hippo besides: … and out of the mark\'s block', [true, false, false], [str_contains($mark, '0:58465342'), str_contains($mark, bin2hex($nv)), str_contains($mark, $z)]);

        // something new beside it while it runs: into the record, and everybody sees it
        $there($a, $c);
        $t = $b->entry($id)['besides'][0][2] ?? 0;
        same('hippo besides: something new beside it while it runs: in the record with the time it was seen, and on the page', [true, [['type' => 'zfs_member', 't' => $t]]], [$t > 0, $page()['beside']]);
        $there($a, $c);
        same('hippo besides: … seen again: since the same time', $t, $b->entry($id)['besides'][0][2] ?? 0);

        // its own gone, the old one still there: gone, not somebody else's
        $b->write('sdh1', 0, "\0\0\0\0");
        $there($a);
        same('hippo besides: its own gone, only the old one there: its own is missing, and there is a way back', [$x, [[0, '58465342']], '', [], ['mark', null]],
            [$is()['uuid'], $is()['marks'], $is()['mark']['uuid'] ?? 'x', $is()['mark']['marks'] ?? 'x', [$page()['state'], $page()['sheet']['no']]]);

        // the type somebody set in Unraid says nothing of what is on the disk
        $ini['tank']['fsType'] = 'btrfs';
        $ini['tank']['fsStatus'] = 'Unmountable: wrong or no file system';
        same('hippo besides: the record\'s file system stands on the page, not the type set in Unraid', 'xfs', $page($ini)['fs']);
        same('hippo besides: … in words of Unraid; not known: nothing', ['luks:xfs', '', ''], [hippoFsOf(['fs' => 'xfs', 'luks' => true]), hippoFsOf(['fs' => 'auto']), hippoFsOf(null)]);
    } finally {
        $b->close();
    }
}

/**
 * A disk that can't be read everywhere: blkid and sfdisk then say what they say of an empty one (measured with the kernel's own error target, docs/DEVELOPMENT.md «The lab»), so every block tries to read
 * first. Stand-ins for the three here: one place of 4 KiB (`bad`) that none of them gets to read, or an sfdisk that fails by itself (`mute`)
 */
function testHippoSheetReads(): void
{
    $b = new HippoBench(hardeningTmp('hippo-reads'));
    try {
        [$cmds, $room, $id] = ["{$b->tmp}/cmds", "{$b->tmp}/room", 'MODEL_SERIAL-tank'];
        [$t, $dd, $blkid, $sfdisk] = array_map('escapeshellarg', [$b->tmp, (string) bin('dd'), (string) bin('blkid'), (string) bin('sfdisk')]);
        $bad = "BAD=-1; [ ! -e $t/bad ] || BAD=\$(<$t/bad)\n";
        hippoCommands($cmds, $b->tmp, [
            'dd' => $bad . 'FROM=0; MANY=; for A; do case $A in skip=*) FROM=${A#*=};; count=*) MANY=${A#*=};; esac; done' . "\n"
                . "if [ \$BAD -ge 0 ] && [ \"\$MANY\" ] && [ \$BAD -ge \$FROM ] && [ \$BAD -lt \$(( FROM + MANY )) ]; then $dd \"\$@\" count=\$(( BAD - FROM )); exit 1; fi; exec $dd \"\$@\"",
            'blkid' => $bad . 'FROM=0; F="${@: -1}"; MANY=$(stat -L -c %s "$F"); L=; for A; do case $L in -O) FROM=$A;; -S) MANY=$A;; esac; L=$A; done' . "\n"
                . "I=\$(( BAD - FROM )); if [ \$BAD -ge 0 ] && [ \$I -ge 0 ] && [ \$I -lt \$MANY ] && { [ \$I -lt 2097664 ] || [ \$I -ge \$(( MANY - 1580544 )) ]; }; then exit 2; fi; exec $blkid \"\$@\"",
            'sfdisk' => $bad . "[ ! -e $t/mute ] || exit 1; I=\$(stat -L -c %s \"\$2\"); if [ \$BAD -ge 0 ] && { [ \$BAD -lt 1048576 ] || [ \$BAD -ge \$(( I - 1048576 )) ]; }; then exit 1; fi; exec $sfdisk \"\$@\""]);
        [$size, $far, $psize] = [128 << 20, 2048 * 512, 256000 * 512];
        [$disk, $part] = ["{$b->tmp}/dev/by-id-ata-$id", "{$b->tmp}/dev/by-id-ata-$id-part1"];
        $put = function (string $file, int $size, array $what): string {
            @unlink($file);
            $h = fopen($file, 'c+');
            ftruncate($h, $size);
            foreach ($what as [$at, $bytes]) {
                fseek($h, $at);
                fwrite($h, $bytes);
            }
            fclose($h);
            return (string) hash_file('xxh3', $file);
        };
        // [what it says, not a byte changed]; $tty: through a terminal, [how its lines end, whether the paste is marked]
        [$tty, $odd] = [null, []];
        $run = function (string $file, ?int $at, string ...$blocks) use ($b, $cmds, $room, &$tty, &$odd): array {
            exec('rm -rf ' . escapeshellarg($room));
            mkdir("$room/tmp", 0700, true);
            mkdir("$room/boot", 0700, true);
            $at === null ? @unlink("{$b->tmp}/bad") : file_put_contents("{$b->tmp}/bad", "$at\n");
            $was = hash_file('xxh3', $file);
            $blocks = array_map(fn (string $x): string => strtr($x, ["{$b->tmp}/heads" => "{$b->tmp}/heads", '/dev/disk/by-id/' => "{$b->tmp}/dev/by-id-", '/dev/null' => "$room/null", '/tmp/' => "$room/tmp/", '/boot/' => "$room/boot/", 'conv=fdatasync' => 'conv=fdatasync,notrunc']), $blocks);
            $text = implode("\n", $blocks);
            if (preg_match('#/dev/|/proc/|/mnt/|/boot\b|of=/|(?<![\w$/])/tmp/#', str_replace(["$room/", "{$b->tmp}/dev/", "{$b->tmp}/heads"], '', $text))) {
                return ['refused', false];
            }
            if ($tty !== null) {
                [$says, , $more] = hippoPasteTty($blocks, $b->tmp, $cmds, ...$tty);
                $odd = [...$odd, ...$more];
            }
            return [implode(' ', $tty === null ? array_intersect(hippoPaste($text, $b->tmp, $cmds), ['OK', 'STOP']) : $says), hash_file('xxh3', $file) === $was];
        };
        $gpt = hippoMakeGpt([[2048, 258047]], $size, id: 'tank');
        $two = hippoMakeGpt([[40, 1999], [60000, 90000]], $size, id: 'two');
        $ends = fn (array $e): array => [[0, $e[0]], [$size - HIPPO_MIB, $e[1]]];
        $ini = hippoBenchServer($b, ['tank' => ['fsType' => 'luks:xfs', 'uuid' => '']]);
        unset($ini['tank2']);
        $b->ini($ini);
        $b->disk('sdh', $gpt, [[1, $far, $psize]], "ata-$id", $size);
        [, $luks, , , $uuid] = hippoMade('luks2');
        $b->write('sdh1', 0, $luks);
        $b->marks['sdh1'] = [[0, 6, $uuid], [16384, 6, $uuid]];
        hippoSetHeads(true);
        $b->exam();
        $e = $b->entry($id);
        [$lay, , $write, $look] = array_column(hippoSheet($e), 1) + ['', '', '', ''];
        $mark = hippoSheetMarks($e)[0][1] ?? '';
        [$fetch, , $head] = array_column(hippoSheetHead($e), 1) + ['', '', ''];
        $flag = fn (string $x): int => (int) preg_match_all('/ iflag=direct,skip_bytes,count_bytes\b/', $x);
        same('hippo reads: each block that writes reads from the disk itself first, never out of a cache', [2, 1, 1], [$flag($write), $flag($mark), $flag($head)]);
        // the block as it was: without the lines that read
        $bare = fn (string $x): string => hippoAskedOnce((string) preg_replace(['/^\( READS\(\).*?\$PART\) \) &&\n/ms', '/^ +READS \$?\w+ \$\w+ \|\| exit\n/m'], '', $x));

        // the header's block: two file systems at once where the encrypted one was
        $put($part, $psize, [hippoMade('xfs'), hippoMade('zfs')]);
        same('hippo reads: two file systems at once: the header isn\'t written over them', ['OK STOP', true], $run($part, null, $fetch, $head));
        same('hippo reads: … with the question as it was it would be', [true, ['OK OK', false]], [hippoAskedOnce($head) !== $head, $run($part, null, $fetch, hippoAskedOnce($head))]);

        // another table of two, and somebody's file system in the second, which begins at a place that can't be read
        [$from, $end] = [60000 * 512, 90001 * 512];
        $put($disk, $size, [...$ends($two), [$from, hippoMade('xfs')[1]]]);
        same('hippo reads: a new table with a file system in its second partition: STOP, as ever', ['OK STOP', true], $run($disk, null, $lay, $write));
        $places = ['its very first bytes' => 0, 'behind the table, still in the first 4 MiB' => 3 << 20, 'the end, where the second copy goes' => $size - 4096, 'the last 4 MiB' => $size - (3 << 20),
                   'where the record\'s partition begins' => $far, 'where the new partition begins' => $from, '… 2 MiB into it' => $from + (2 << 20), '… where it ends' => $end - 4096];
        foreach ($places as $what => $at) {
            same("hippo reads: the table: $what can't be read: STOP, not one byte written", ['OK STOP', true], $run($disk, $at, $lay, $write));
        }
        same('hippo reads: … without the lines that read it would go on, over that file system', [true, ['OK OK', false]], [$bare($write) !== $write, $run($disk, $from, $lay, $bare($write))]);
        $put($disk, $size, $ends($two));
        same('hippo reads: … a place nobody looks at and nothing is written to: no reason to stop', ['OK OK', false], $run($disk, 48 << 20, $lay, $write));

        // everything can be read, and yet sfdisk says nothing
        touch("{$b->tmp}/mute");
        $put($disk, $size, $ends($two));
        same('hippo reads: sfdisk fails, but blkid has a name for a table there: STOP', ['OK STOP', true], $run($disk, null, $lay, $write));
        // the same with the real sfdisk: a Mac's table, which it doesn't know
        unlink("{$b->tmp}/mute");
        $mac = fn (int $first, int $many, string $type): string => str_pad('PM' . pack('nNNN', 0, 2, $first, $many) . str_pad('x', 32, "\0") . str_pad($type, 32, "\0"), 512, "\0");
        $was = $put($disk, $size, [[0, 'ER' . pack('nN', 512, 262144)], [512, $mac(1, 63, 'Apple_partition_map')], [1024, $mac(60000, 30001, 'Apple_UNIX_SVR2')]]);
        exec("$blkid -p -s PTTYPE -o value " . escapeshellarg($disk), $sees);
        exec("$sfdisk -d " . escapeshellarg($disk) . " 2>/dev/null", $dump);
        same('hippo reads: … a table the real sfdisk doesn\'t know: STOP', [['mac'], [], ['OK STOP', true]], [$sees, $dump, $run($disk, null, $lay, $write)]);
        // both copies of a GPT gone, its first sector is still there (what a GPT is protected by): the accident
        $put($disk, $size, [[0, substr($gpt[0], 0, 512)], [$far, $luks]]);
        same('hippo reads: only a GPT\'s first sector is left: goes on', ['OK OK', false], $run($disk, null, $lay, $write));
        touch("{$b->tmp}/mute");
        $put($disk, $size, [[$far, $luks]]);
        same('hippo reads: sfdisk fails and blkid has no name for it either: the table is gone, and that is the accident', ['OK OK', false], $run($disk, null, $lay, $write));
        unlink("{$b->tmp}/mute");
        $put($disk, $size, [[$far, $luks]]);
        same('hippo reads: … the same with the real sfdisk, and the good table is there again', ['OK OK', true], [$run($disk, null, $lay, $write)[0], file_get_contents($disk, false, null, 0, 17408) === substr($gpt[0], 0, 17408)]);

        // one line of the table's block lost, or there twice: with the last block, which compares, OK only over a disk that is whole again
        $whole = $put($disk, $size, [...$ends($gpt), [$far, $luks]]);
        [$l, $slip, $tried] = [explode("\n", $write), [], 0];
        foreach ($l as $i => $line) {
            foreach (['lost' => array_diff_key($l, [$i => 1]), 'twice' => [...array_slice($l, 0, $i + 1), ...array_slice($l, $i)]] as $how => $lines) {
                $put($disk, $size, [...$ends($gpt), [$far, $luks], [0, str_repeat("\0", 17408)], [$size - 16896, str_repeat("\0", 16896)]]);
                [$says] = $run($disk, null, $lay, implode("\n", $lines), $look);
                $tried++;
                if ($says === 'OK OK OK' && hash_file('xxh3', $disk) !== $whole || $says === 'refused') {
                    $slip[] = "$how: $line";
                }
            }
        }
        same('hippo reads: each line of the table\'s block lost once, and twice there: never OK without the whole thing', [[], true], [$slip, $tried > 50]);

        // a mark and a header: zeros at their places, and what else stands there can't be read
        $gone = [[0, $luks], [0, str_repeat("\0", 6)], [16384, str_repeat("\0", 6)]];
        foreach (['the mark' => [[$mark], $gone, 'OK', 'STOP'], 'the header' => [[$fetch, $head], [], 'OK OK', 'OK STOP']] as $which => [$blocks, $is, $ok, $stop]) {
            $put($part, $psize, $is);
            same("hippo reads: $which: all can be read: OK", [$ok, false], $run($part, null, ...$blocks));
            foreach (['the first bytes' => 0, '2 MiB in' => 2 << 20, 'the partition\'s end' => $psize - 4096, 'the last 1.5 MiB' => $psize - 1572864] as $what => $at) {
                $put($part, $psize, $is);
                same("hippo reads: $which: $what can't be read: STOP, not one byte written", [$stop, true], $run($part, $at, ...$blocks));
            }
            $last = array_key_last($blocks);
            $put($part, $psize, $is);
            // the mark's own last question to blkid says STOP then, too late
            same("hippo reads: $which: … without the lines that read it would be written", [true, [$which === 'the mark' ? $stop : $ok, false]], [$bare($blocks[$last]) !== $blocks[$last], $run($part, $psize - 4096, ...array_replace($blocks, [$last => $bare($blocks[$last])]))]);
        }
        // pasted into a real terminal: every block of the sheet, whatever ends its lines — CR LF, as a file from Windows has them, gives an empty line after each
        same('hippo reads: a terminal of the test\'s own: bash asks for marked pastes, as in Unraid\'s, and what it complains of is heard', [[['OK'], true, []], 1], [hippoPasteTty(["if true &&\n[ 1 = 1 ]; then\necho OK; else echo STOP; fi"], $b->tmp, $cmds, "\n", true), count(hippoPasteTty(["none-such\nif true; then\necho OK; else echo STOP; fi"], $b->tmp, $cmds, "\n", true)[2])]);
        [, $save] = array_column(hippoSheet($e), 1) + ['', ''];
        [, $keep] = array_column(hippoSheetHead($e), 1) + ['', ''];
        $wiped = [...$ends($gpt), [$far, $luks], [0, str_repeat("\0", 17408)], [$size - 16896, str_repeat("\0", 16896)]];
        foreach (['LF' => "\n", 'CR' => "\r", 'CR LF' => "\r\n"] as $name => $nl) {
            foreach (['marked' => true, 'as if typed' => false] as $as => $marked) {
                $tty = [$nl, $marked];
                foreach (['the table' => [$disk, $size, $wiped, [$lay, $save, $write, $look], $far, 'OK OK STOP STOP'], 'the mark' => [$part, $psize, $gone, [$mark], $psize - 4096, 'STOP'],
                    'the header' => [$part, $psize, [], [$fetch, $keep, $head], $psize - 4096, 'OK OK STOP']] as $what => [$file, $many, $is, $blocks, $at, $stop]) {
                    $put($file, $many, $is);
                    $good = $run($file, null, ...$blocks);
                    $put($file, $many, $is);
                    same("hippo reads: in a terminal, lines end with $name, $as: $what: OK; a place that can't be read: STOP, not one byte written", [[implode(' ', array_fill(0, count($blocks), 'OK')), false], [$stop, true]], [$good, $run($file, $at, ...$blocks)]);
                }
            }
        }
        $tty = null;
        same('hippo reads: … and bash found nothing in them to complain of', [], $odd);

        // every line there twice, over what somebody else has on the disk since: not one byte, whatever the line; and no OK
        $mbr = str_repeat("\0", 446) . pack('CCCCCCCCVV', 0, 0, 2, 0, 0x83, 0, 0, 0, 2048, 256000) . str_repeat("\0", 48) . "\x55\xaa";
        $old = hippoTable(str_pad($mbr, HIPPO_MIB, "\0"), str_repeat("\0", HIPPO_MIB), $size, 512);
        [$layMbr, $saveMbr, $writeMbr, $lookMbr] = array_column(hippoSheet(['table' => hippoTableKeep($old, str_pad($mbr, HIPPO_MIB, "\0"), str_repeat("\0", HIPPO_MIB), $size, '', time())] + $e), 1) + ['', '', '', ''];
        $xfs = hippoMade('xfs')[1];
        same('hippo reads: an MBR has no end to write: one line less that writes', [2, 1], [substr_count($write, 'of=$DISK'), substr_count($writeMbr, 'of=$DISK')]);
        [$slip, $tried] = [[], 0];
        foreach (['the table' => [$disk, $size, [...$ends($two), [$from, $xfs]], [$lay], $write], 'the table, an MBR' => [$disk, $size, [...$ends($two), [$from, $xfs]], [$layMbr], $writeMbr],
            'the mark' => [$part, $psize, [[0, $xfs]], [], $mark], 'the header' => [$part, $psize, [[0, $xfs]], [$fetch], $head]] as $what => [$file, $many, $is, $before, $block]) {
            $put($file, $many, $is);
            foreach ($l = explode("\n", $block) as $i => $line) {
                [$says, $same] = $run($file, null, ...[...$before, implode("\n", [...array_slice($l, 0, $i + 1), ...array_slice($l, $i)])]);
                $tried++;
                if (!$same || substr_count($says, 'OK') > count($before)) {
                    $slip[] = "$what: $line: $says";
                    $put($file, $many, $is);
                }
            }
        }
        same('hippo reads: each line twice, over a disk that is somebody else\'s: nothing written, no OK', [[], true], [$slip, $tried > 100]);
        // the last step's line twice, on a disk that isn't the one (another size): its own success is no OK
        $put($disk, $size + 4096, $ends($gpt));
        $put($part, $psize + 4096, [[0, $luks]]);
        $slip = [];
        foreach (['save' => [$disk, [$lay], $save], 'write' => [$disk, [$lay], $write], 'look' => [$disk, [$lay], $look], 'save, an MBR' => [$disk, [$layMbr], $saveMbr], 'write, an MBR' => [$disk, [$layMbr], $writeMbr], 'look, an MBR' => [$disk, [$layMbr], $lookMbr],
            'the mark' => [$part, [], $mark], 'the header, save' => [$part, [$fetch], $keep], 'the header' => [$part, [$fetch], $head]] as $what => [$file, $before, $block]) {
            $l = explode("\n", $block);
            array_splice($l, count($l) - 1, 0, [$l[count($l) - 2]]);
            [$says, $same] = $run($file, null, ...[...$before, implode("\n", $l)]);
            if (!$same || substr_count($says, 'OK') !== count($before)) {
                $slip[] = "$what: $says";
            }
        }
        same('hippo reads: … the last step\'s line twice, another disk: no block says OK', [], $slip);

        // a table that says more than there is: a bigger disk's, or a GPT's first sector alone (2 TiB for any smaller disk)
        $entry = fn (int $type, int $first, int $count): string => pack('CCCCCCCCVV', 0, 0, 2, 0, $type, 0, 0, 0, $first, $count);
        $sector = fn (string ...$x): string => str_pad(str_repeat("\0", 446) . implode('', $x), 510, "\0") . "\x55\xaa";
        foreach (['a bigger disk\'s MBR' => $sector($entry(0x83, 2048, 1 << 30)), '… its second partition begins behind the end' => $sector($entry(0x83, 2048, 100000), $entry(0x83, 1 << 20, 1 << 20)),
            '… its second reaches past the end' => $sector($entry(0x83, 2048, 50000), $entry(0x83, 60000, 1 << 30)), 'the first sector of a GPT, 2 TiB' => $sector($entry(0xEE, 1, 0xFFFFFFFF))] as $what => $first) {
            $bytes = [[$far, $luks], [0, $first]];
            $whole = $put($disk, $size, [...$bytes, ...$ends($gpt), [$far, $luks]]);
            $put($disk, $size, $bytes);
            same("hippo reads: $what: goes on, and all is as it was", ['OK OK', $whole], [$run($disk, null, $lay, $write)[0], hash_file('xxh3', $disk)]);
        }
        foreach (['in the second, which reaches past the end' => [$sector($entry(0x83, 2048, 50000), $entry(0x83, 60000, 1 << 30)), $from], 'where the record\'s was, in one that reaches past the end' => [$sector($entry(0x83, 2048, 1 << 30)), $far],
            'the same, and a GPT\'s first sector' => [$sector($entry(0xEE, 1, 0xFFFFFFFF)), $far]] as $what => [$first, $at]) {
            $put($disk, $size, [[$at + hippoMade('ext4')[0], hippoMade('ext4')[1]], [0, $first]]);
            same("hippo reads: … somebody's file system $what: STOP, not one byte written", ['OK STOP', true], $run($disk, null, $lay, $write));
        }

        // a partition smaller than what is read of one: only up to its end
        $put($disk, $size, $ends(hippoMakeGpt([[40, 1999], [2048, 2055]], $size, id: 'small')));
        same('hippo reads: today\'s partitions are tiny: read to their end and no further', ['OK OK', false], $run($disk, null, $lay, $write));
    } finally {
        $b->close();
    }
}

/**
 * Unraid 7.3's internal boot on a disk whose rest is a pool: disks.ini names it twice, as the pool's and as «flash» (type Boot), with one serial and one device. One disk: it is in the record, by the
 * partition its pool lies in — the fourth —, and there is no block for it
 */
function testHippoBootPool(): void
{
    $u = '12345678-1234-1234-1234-123456789abc';
    $four = [[2048, 4095], [4096, 20479], [20480, 61439], [61440, 129023]];           // BIOS, EFI, the pool Unraid starts from, the user's
    $parts = array_map(fn (int $i): array => [$i + 1, $four[$i][0] * 512, ($four[$i][1] - $four[$i][0] + 1) * 512], [0, 1, 2, 3]);
    $places = ['mother' => ['sdh', $u], 'mother2' => ['sdi', '22345678-1234-1234-1234-123456789abc']];
    foreach (['one disk' => ['mother' => 'flash'], 'a mirror' => ['mother' => 'flash', 'mother2' => 'flash2']] as $what => $names) {
        $b = new HippoBench(hardeningTmp('hippo-bootpool'));
        try {
            $ini = array_diff_key(hippoBenchServer($b), ['tank' => 1, 'tank2' => 1]);
            $pool = $boot = [];
            foreach ($names as $name => $flash) {
                [$dev, $uuid] = $places[$name];
                $b->disk($dev, hippoMakeGpt($four, id: $name), $parts, "ata-MODEL_SERIAL-$name");
                $b->write("{$dev}1", 0, 'BIOS');
                $b->marks["{$dev}1"] = [[0, 4, 'b105-b105']];
                $b->write("{$dev}4", 0, hippoMakeLuks2($uuid));
                @mkdir("{$b->tmp}/lab/block/{$dev}4/holders/dm-0/dm", 0700, true);
                file_put_contents("{$b->tmp}/lab/block/{$dev}4/holders/dm-0/dm/uuid", 'CRYPT-LUKS2-' . str_replace('-', '', $uuid) . "-{$dev}4\n");
                $same = ['device' => $dev, 'id' => "MODEL_SERIAL-$name", 'idSb' => "MODEL_SERIAL-$name", 'size' => '65536', 'rotational' => '0', 'spundown' => '0', 'status' => 'DISK_OK', 'numErrors' => '0', 'transport' => 'ata'];
                $boot[$flash] = $same + ['name' => $flash, 'type' => 'Boot', 'fsType' => 'zfs'] + ($flash === 'flash' ? ['fsStatus' => 'Mounted'] : []);
                $pool[$name] = $same + ['name' => $name, 'type' => 'Cache', 'deviceSb' => "mapper/{$dev}4"] + ($name === 'mother' ? ['fsType' => 'luks:btrfs', 'fsStatus' => 'Mounted', 'uuid' => 'abcdabcd-1111-4000-8000-000000000001'] : []);
            }
            $ini += $boot + $pool;                  // «flash» first: nobody says in which order
            $page = fn (array $ini): array => hippoFileNow(hippoFile(), $ini, time(), "{$b->tmp}/lab/block");
            $b->ini($ini);
            hippoSetHeads(true);
            $b->exam();
            same("hippo boot pool: $what: in the record, by the partition its pool lies in; its header kept", [[], 'ok', array_fill(0, count($names), [4, true, 4, true, true])],
                [hippoFile()['last']['unsure'], hippoFile()['last']['how'], array_map(fn (string $n): array => (fn (?array $e): array => [$e['part'] ?? null, $e['boots'] ?? null, count($e['table']['parts'] ?? []), ($e['uuid'] ?? '') === $places[$n][1], is_file(hippoHeadFile("MODEL_SERIAL-$n"))])($b->entry("MODEL_SERIAL-$n")), array_keys($names))]);
            $x = $page($ini);
            $none = ['table' => false, 'marks' => false, 'head' => false];
            $why = count($names) > 1 ? 'pool' : 'way';
            same("hippo boot pool: … $what: all well, and no block for it, with the reason; the other disks as ever", [['ok', null, $none, $why], true, null], [[$x['mother']['state'], $x['mother']['head'], $x['mother']['way'], hippoSheetOf($x['mother']['e'], 'mother', $x['mother']['d'])['no']],
                $x['disk1']['way']['table'], hippoSheetOf($x['disk1']['e'], 'disk1', $x['disk1']['d'])['no']]);
            same("hippo boot pool: … $what: «flash» itself is no place of the record", [], array_intersect(array_keys($x), $names));
            $was = $b->entry('MODEL_SERIAL-mother');
            // it isn't mounted, and Unraid doesn't say where it lies: never the first partition, which is what the server starts from
            $shut = array_replace_recursive($ini, ['mother' => ['deviceSb' => '', 'fsStatus' => 'Unmountable: wrong or no file system']]);
            $b->ini($shut);
            $b->exam();
            $e = $b->entry('MODEL_SERIAL-mother');
            same("hippo boot pool: … $what: not mounted, its partition not named: looked at where it was, nothing is said, nothing changed", [['ok', null], $was['marks'], $was['uuid'], 4, [], $why],
                [[$page($shut)['mother']['state'], $page($shut)['mother']['head']], $e['marks'], $e['uuid'], $e['part'], array_values(preg_grep('/ sdh1$/', $b->asked)), hippoSheetOf($e, 'mother', $page($shut)['mother']['d'])['no']]);
            // the mark of its fourth partition overwritten: said, and the good one stays
            $b->write('sdh4', 0, str_repeat("\0", 40960));
            $b->exam();
            same("hippo boot pool: … $what: its header broken: said, the good one stays, still no block", ['gone', $none, $was['uuid']], [$page($shut)['mother']['head'], $page($shut)['mother']['way'], $b->entry('MODEL_SERIAL-mother')['uuid']]);
            // only what the server starts from is left in the kernel's memory: its pool doesn't run from that
            same("hippo boot pool: … $what: the pool runs only while the kernel knows ITS partition", [true, false], array_map(fn (array $at): bool => hippoStillRuns($e, $ini['mother'], $at), [array_column($parts, 1), [$parts[0][1], $parts[2][1]]]));
            // Unraid starts from a stick again: mounted and examined, it is a disk like any other
            if (count($names) === 1) {
                $b->write('sdh4', 0, hippoMakeLuks2($u));
                $stick = array_diff_key($ini, ['flash' => 1]);
                $off = array_replace_recursive($stick, ['mother' => ['fsStatus' => 'Unmountable: wrong or no file system']]);
                $b->ini($off);
                $b->exam();
                $off = (fn (array $x): array => [$x['d']['boots'], $x['e']['boots'] ?? null, $x['way'], hippoSheetOf($x['e'], 'mother', $x['d'])['no']])($page($off)['mother']);
                $b->ini($stick);
                $b->exam();
                same('hippo boot pool: … the server started from a stick, the pool shut: still no block; mounted again and examined: a disk like any other', [[false, true, $none, 'way'], null, null], [$off, $b->entry('MODEL_SERIAL-mother')['boots'] ?? null, hippoSheetOf($b->entry('MODEL_SERIAL-mother'), 'mother', $page($stick)['mother']['d'])['no']]);
            }
        } finally {
            $b->close();
        }
    }
    // never seen where its pool lies
    $b = new HippoBench(hardeningTmp('hippo-bootpool'));
    try {
        $b->disk('sdh', hippoMakeGpt($four, id: 'm'), $parts, 'ata-MODEL_SERIAL-mother');
        $d = ['device' => 'sdh', 'id' => 'MODEL_SERIAL-mother', 'idSb' => 'MODEL_SERIAL-mother', 'size' => '65536', 'status' => 'DISK_OK'];
        $ini = ['flash' => ['name' => 'flash', 'type' => 'Boot', 'fsStatus' => 'Mounted'] + $d, 'mother' => ['name' => 'mother', 'type' => 'Cache', 'fsStatus' => 'Unmountable: wrong or no file system'] + $d];
        $b->ini($ini);
        $b->exam();
        $b->exam();
        same('hippo boot pool: the first look, shut and its partition not named: nobody has seen it running, so nothing of it is taken for the good one, also the next time', [0, null, [], [], 'none'],
            [$b->entry('MODEL_SERIAL-mother')['part'], $b->entry('MODEL_SERIAL-mother')['table'], $b->entry('MODEL_SERIAL-mother')['marks'], array_values(preg_grep('/ sdh\d/', $b->asked)), hippoFileNow(hippoFile(), $ini, time(), "{$b->tmp}/lab/block")['mother']['state']]);
    } finally {
        $b->close();
    }
    $names = ['sde4' => 'sde', 'sdaa12' => 'sdaa', 'vdb1' => 'vdb', 'nvme0n1p4' => 'nvme0n1', 'nvme10n1p12' => 'nvme10n1', 'mmcblk0p1' => 'mmcblk0', 'sde' => 'sde', 'nvme0n1' => 'nvme0n1', 'mmcblk0' => 'mmcblk0', 'mmcblk1' => 'mmcblk1', 'md1' => 'md1', '' => ''];
    same('hippo boot pool: the disk a device is on; a whole one is its own', $names, array_combine(array_keys($names), array_map('hippoOnDisk', array_keys($names))));
    // one serial and one device is one disk, whatever stands behind the letter; one serial and two devices are two, and nobody knows which is which
    $two = fn (string $a, string $z): array => hippoUnsure(['flash' => ['name' => 'flash', 'type' => 'Boot', 'device' => $a, 'id' => 'X'], 'mother' => ['name' => 'mother', 'type' => 'Cache', 'device' => $z, 'id' => 'X', 'fsStatus' => 'Mounted']]);
    same('hippo boot pool: one device: one disk; two devices with one serial: twins as ever', [[], [], [], ['mother'], ['mother'], ['mother']], [$two('sde', 'sde'), $two('nvme0n1p3', 'nvme0n1'), $two('sde3', 'sde'), $two('sde', 'sdf'), $two('nvme0n1', 'nvme1n1'), $two('mmcblk0', 'mmcblk1')]);
    same('hippo boot pool: … a device\'s path: the place that names exactly it, not the first with that disk', ['mother', 'flash'],
        array_map(fn (string $p): ?string => diskstateDisk($p, ['flash' => ['name' => 'flash', 'type' => 'Boot', 'device' => 'sde', 'id' => 'X'], 'mother' => ['name' => 'mother', 'type' => 'Cache', 'device' => 'sde', 'deviceSb' => 'mapper/sde4', 'id' => 'X']])['n'] ?? null, ['/dev/mapper/sde4', '/dev/sde3']));
}

/**
 * A pool's disk of several partitions that is shut, and Unraid names none: the one the record has, while it begins where it did — read, judged and written back there, never at the first by default
 * (until 2.1.0 the sheet then said «-part1» for the fourth one's mark). Laid out anew the number says nothing any more: said to be another table — the way back to the record's stays: its table's block asks
 * each of today's partitions itself (testHippoSheetKnown())
 */
function testHippoPartKnown(): void
{
    $u = '12345678-1234-1234-1234-123456789abc';
    $id = 'MODEL_SERIAL-tank';
    $lay = fn (array $s): array => array_map(fn (int $i): array => [$i + 1, $s[$i][0] * 512, ($s[$i][1] - $s[$i][0] + 1) * 512], array_keys($s));
    $four = [[2048, 4095], [4096, 20479], [20480, 61439], [61440, 129023]];
    $lab = function (callable $do, ?array $first = null) use ($u, $id, $lay, $four): void {
        $b = new HippoBench(hardeningTmp('hippo-part'));
        try {
            $ini = array_diff_key(hippoBenchServer($b), ['tank2' => 1]);
            $b->disk('sdh', hippoMakeGpt($four, id: 'four'), $lay($four), "ata-$id");
            $b->write('sdh1', 0, 'BIOS');
            $b->marks = ['sdh1' => [[0, 4, 'b105-b105']]] + $b->marks;
            $b->write('sdh4', 0, hippoMakeLuks2($u));
            $ini['tank'] = ['deviceSb' => 'mapper/sdh4', 'fsType' => 'luks:btrfs'] + $ini['tank'];
            $shut = array_replace_recursive($ini, ['tank' => ['deviceSb' => '', 'fsStatus' => 'Unmountable: wrong or no file system']]);
            hippoSetHeads(true);
            $exam = function (array $ini) use ($b): array { $b->ini($ini); $b->exam(); return hippoFileNow(hippoFile(), $ini, time(), "{$b->tmp}/lab/block")['tank']; };
            $first === null && $exam($ini);
            $do($b, $ini, $shut, $exam, fn (array $x): array => (fn (array $s): array => [$x['state'], $x['head'], $s['no'], array_map(fn (string $k): bool => $s[$k] !== [], ['table', 'marks', 'head'])])(hippoSheetOf($x['e'], 'tank', $x['d'])));
        } finally {
            $b->close();
        }
    };
    $all = [true, true, true];
    $none = [false, false, false];
    $parts = fn (array $x): array => (function (string $s): array { preg_match_all('/-part\d+/', $s, $m); return array_values(array_unique($m[0])); })((string) json_encode(hippoSheetOf($x['e'], 'tank', $x['d'])));

    $lab(function (HippoBench $b, array $ini, array $shut, callable $exam, callable $says) use ($id, $u, $all, $none, $parts): void {
        $was = $b->entry($id);
        foreach (['no name for it' => '', 'its first one named' => 'sdh1', 'a letter of before' => 'sdq4'] as $what => $sb) {
            $x = $exam(['tank' => ['deviceSb' => $sb] + $shut['tank']] + $shut);
            same("hippo part: shut, $what: the fourth, as the record has it: nothing is wrong, and the blocks are for that one", [['ok', null, null, $all], ['-part4'], 4, $was['marks'], $was['psize'], []],
                [$says($x), $parts($x), $x['e']['part'], $x['e']['marks'], $x['e']['psize'], array_values(preg_grep('/ sdh1$/', $b->asked))]);
        }
        $b->write('sdh4', 0, str_repeat("\0", 40960));
        $x = $exam($shut);
        same('hippo part: … its header broken: said, and the way back leads to the fourth', [['ok', 'gone', null, $all], ['-part4']], [$says($x), $parts($x)]);
        $b->write('sdh4', 0, hippoMakeLuks2($u));
        // the server started from this disk when it was examined, and from a stick now
        hippoFileChange(fn (array $f): array => ['disks' => [$id => ['boots' => true] + $f['disks'][$id]] + $f['disks']] + $f);
        same('hippo part: a disk Unraid started from, from a stick now, its pool shut: no false alarm, and still no block', ['ok', null, 'way', $none], $says($exam($shut)));
        same('hippo part: … nor on the page', ['table' => false, 'marks' => false, 'head' => false], $exam($shut)['way']);
    });

    // its first partition carries no mark at all, as the one a BIOS starts from: looked at by default it read as «the mark is gone», and the block for the fourth one's mark named the first
    $lab(function (HippoBench $b, array $ini, array $shut, callable $exam, callable $says) use ($all, $parts): void {
        $b->marks['sdh1'] = [];
        $x = $exam($shut);
        same('hippo part: … beside a first partition without any mark: the same', [['ok', null, null, $all], ['-part4']], [$says($x), $parts($x)]);
    });

    // laid out anew
    $new = [
        'one partition, nothing in it' => [[[2048, 129023]], '', ['gone', null, null, $all], null, ['-part4']],
        'one partition, another file system in it' => [[[2048, 129023]], 'aaaa-1111', ['changed', null, 'other', $none], 1, []],
        'four, the fourth elsewhere' => [[[2048, 4095], [4096, 20479], [20480, 81919], [81920, 129023]], 'aaaa-1111', ['changed', null, 'other', $none], 0, []],
        'two' => [[[2048, 40959], [40960, 129023]], '', ['gone', null, null, $all], null, ['-part4']],
    ];
    foreach ($new as $what => [$to, $in, $want, $part, $named]) {
        $lab(function (HippoBench $b, array $ini, array $shut, callable $exam, callable $says) use ($id, $lay, $what, $to, $in, $want, $part, $named, $parts): void {
            $was = $b->entry($id);
            $b->disk('sdh', hippoMakeGpt($to, id: 'new'), $lay($to), "ata-$id");
            $b->marks = array_fill_keys(['sdh1', 'sdh2', 'sdh3', 'sdh4'], $in === '' ? [] : [[0, 4, $in]]) + $b->marks;
            foreach ($in === '' ? [] : array_column($lay($to), 0) as $n) {
                $b->write("sdh$n", 1080, "\x53\xef");             // an ext4's
            }
            $x = $exam($shut);
            same("hippo part: laid out anew, $what: said, never «ok»; the way back is the record's own, unless something else was seen on it", [$want, $part, $named], [$says($x), $x['e']['new']['with']['part'] ?? null, $parts($x)]);
            same("hippo part: … $what: what the record has stays", [$was['table']['key'], 4, $was['marks'], $was['uuid'], $was['head']], [$x['e']['table']['key'], $x['e']['part'], $x['e']['marks'], $x['e']['uuid'], $x['e']['head']]);
            $GLOBALS['hippoBoot'] = 'boot-2';
            same("hippo part: … $what: also after a restart and the next examination", [$want, $part], (fn (array $x): array => [$says($x), $x['e']['new']['with']['part'] ?? null])($exam($shut)));
            if ($part === null) {
                same("hippo part: … $what: an accident, whoever did it: nobody takes it for the good one", 'mine_not', (function (): string { try { hippoMine('tank'); } catch (Problem $p) { return $p->getMessage(); } return ''; })());
                return;
            }
            hippoMine('tank');
            $x = hippoFileNow(hippoFile(), $shut, time(), "{$b->tmp}/lab/block")['tank'];
            same("hippo part: … $what: «That was me»: its own partition or none, no word of the fourth", [$part, []], [$x['e']['part'], array_diff($parts($x), ['-part1'])]);
            $part === 0 && same("hippo part: … $what: … and no block", ['way', false, false, false], [hippoSheetOf($x['e'], 'tank', $x['d'])['no'], ...array_values($x['way'])]);
        });
    }

    // the plain case: a pool of one disk, one partition; a foreign table of two, nothing in them; started anew, shut, no partition named. The way back stays, also when the foreign ones are deleted again
    $lab(function (HippoBench $b, array $ini, array $shut, callable $exam, callable $says) use ($id, $lay, $u, $all, $parts): void {
        $b->disk('sdh', hippoMakeGpt([[2048, 129023]], id: 'one'), $lay([[2048, 129023]]), "ata-$id");
        $b->write('sdh1', 0, hippoMakeLuks2($u));
        $exam(array_replace_recursive($ini, ['tank' => ['deviceSb' => 'mapper/sdh1']]));
        $b->disk('sdh', hippoMakeGpt([[34, 4095], [4096, 129023]], id: 'foreign'), $lay([[34, 4095], [4096, 129023]]), "ata-$id");
        $b->marks = [];
        $GLOBALS['hippoBoot'] = 'boot-2';
        $x = $exam($shut);
        same('hippo part: one partition, a foreign table of two over it, nothing in them: gone, and the way back stays', [['gone', null, null, $all], ['-part1'], null], [$says($x), $parts($x), $x['e']['new']]);
        $b->disk('sdh', [str_repeat("\0", HIPPO_MIB), str_repeat("\0", HIPPO_MIB)], [], "ata-$id");
        foreach (['the foreign ones deleted again' => 'boot-2', 'started anew once more' => 'boot-3'] as $what => $GLOBALS['hippoBoot']) {
            same("hippo part: … $what: no table at all, the way back stays", [['gone', null, null, $all], ['-part1']], (fn (array $x): array => [$says($x), $parts($x)])($exam($shut)));
        }
    }, []);

    // data in the fourth; a foreign table of one, started anew, examined; the good one written back and examined before the next start: the kernel's first partition is the foreign one still
    foreach (['begins where the good one\'s first does' => 2048, 'begins elsewhere' => 34] as $what => $at) {
        $lab(function (HippoBench $b, array $ini, array $shut, callable $exam, callable $says) use ($id, $lay, $four, $all, $parts, $what, $at): void {
            $was = $b->entry($id);
            $b->marks = [];
            $good = (string) file_get_contents("{$b->tmp}/dev/sdh");
            $ends = hippoMakeGpt([[$at, 129023]], id: 'foreign');
            $b->write('sdh', 0, $ends[0]);
            $b->write('sdh', HIPPO_T_SIZE - HIPPO_MIB, $ends[1]);
            $b->kernel('sdh', $lay([[$at, 129023]]));
            $GLOBALS['hippoBoot'] = 'boot-2';
            $exam($shut);
            $b->write('sdh', 0, $good);
            $x = $exam($shut);
            same("hippo part: a foreign table of one that $what, the good one written back, examined before a start: the record's partition, its marks, its blocks", [4, $was['psize'], $was['marks'], [null, $all], ['-part4']],
                [$x['e']['part'], $x['e']['psize'], $x['e']['marks'], array_slice($says($x), 2), $parts($x)]);
        });
    }

    // nothing in the record yet
    $lab(function (HippoBench $b, array $ini, array $shut, callable $exam, callable $says) use ($none, $all, $u, $id): void {
        $x = $exam($shut);
        same('hippo part: the first look, shut, four partitions and none named: no table, no mark, no header, no block', [['none', null, 'way', $none], 0, [], '', null, []],
            [$says($x), $x['e']['part'], $x['e']['marks'], $x['e']['uuid'], $x['e']['head'] ?? null, array_values(preg_grep('/ sdh\d$/', $b->asked))]);
        same('hippo part: … mounted and examined: known, as ever', [['ok', null, null, $all], 4, $u], (fn (array $x): array => [$says($x), $x['e']['part'], $x['e']['uuid']])($exam($ini)));
    }, []);
    $lab(function (HippoBench $b, array $ini, array $shut, callable $exam, callable $says) use ($id, $lay): void {
        $b->kernel('sdh', $lay([[2048, 129023]]));
        same('hippo part: … the kernel still has a foreign table\'s only one: nothing is taken for the disk\'s own', [null, 0, [], ''], (fn (array $e): array => [$e['table'], $e['part'], $e['marks'], $e['uuid']])($exam($shut)['e']));
    }, []);
    $lab(function (HippoBench $b, array $ini, array $shut, callable $exam, callable $says) use ($id, $lay, $u): void {
        $b->disk('sdh', hippoMakeGpt([[2048, 129023]], id: 'one'), $lay([[2048, 129023]]), "ata-$id");
        $b->write('sdh1', 0, hippoMakeLuks2($u));
        same('hippo part: … with a single partition: that one, and its number only once it is mounted', [[1, ''], [1, $u]],
            array_map(fn (array $i): array => (fn (array $x): array => [$x['e']['part'], $x['e']['uuid']])($exam($i)), [$shut, $ini]));
    }, []);

    // the kernel's word against the record's
    $e = ['part' => 4, 'table' => ['parts' => [[1, 100, 1], [4, 900, 1]]]];
    same('hippo part: known only where it begins as in the record; of two tables the one the kernel has; no table: where it was when it went', [4, 4, null, null, 2, 4, 1, null],
        [hippoPartOf($e, [1 => 100, 4 => 900]), hippoPartOf($e, [4 => 900, 5 => 950]), hippoPartOf($e, [4 => 800]), hippoPartOf($e, []), hippoPartOf($e + ['new' => ['parts' => [[1, 100, 1], [2, 500, 1]], 'with' => ['part' => 2]]], [1 => 100, 2 => 500]),
         hippoPartOf($e + ['new' => ['parts' => [[1, 100, 1]], 'with' => ['part' => 1]]], [1 => 100, 4 => 900]), hippoPartOf(['part' => 1, 'table' => null, 'gone' => ['at' => 100]], [1 => 100]), hippoPartOf([], [1 => 100])]);
}

/**
 * Where a pool's data lies × what happened to the table × what Unraid names × started anew or not × examined or not — and then the good table written back, examined before the server is started anew
 * (the kernel still has the foreign partitions) and after. In every row the way back is there and leads to the data's own partition, and at the end the record is as it was
 */
function testHippoPartMatrix(): void
{
    $u = '12345678-1234-1234-1234-123456789abc';
    $id = 'MODEL_SERIAL-tank';
    $lay = fn (array $s): array => array_map(fn (int $i): array => [$i + 1, $s[$i][0] * 512, ($s[$i][1] - $s[$i][0] + 1) * 512], array_keys($s));
    $bad = [];
    $rows = 0;
    foreach ([1 => [[2048, 129023]], 2 => [[2048, 20479], [20480, 129023]], 4 => [[2048, 4095], [4096, 20479], [20480, 61439], [61440, 129023]]] as $n => $good) {
        $b = new HippoBench(hardeningTmp('hippo-matrix'));
        try {
            $ini = array_diff_key(hippoBenchServer($b), ['tank2' => 1]);
            $b->marks = [];
            $b->disk('sdh', $table = hippoMakeGpt($good, id: 'good'), $lay($good), "ata-$id");
            $n > 1 && $b->write('sdh1', 0, 'BIOS');
            $b->write("sdh$n", 0, hippoMakeLuks2($u));
            $ini['tank'] = ['deviceSb' => "mapper/sdh$n", 'fsType' => 'luks:btrfs'] + $ini['tank'];
            hippoSetHeads(true);
            $b->ini($ini);
            $b->exam();
            $file = (string) file_get_contents("{$b->tmp}/file.json");
            $keep = fn (array $e): array => [$e['part'], $e['psize'], $e['marks'], $e['uuid'], $e['table']['key'], $e['head']['uuid'] ?? null];
            $was = $keep($b->entry($id));
            $size = $was[1];
            $to = function (array $ends, ?array $kernel) use ($b): void {
                $b->write('sdh', 0, $ends[0]);
                $b->write('sdh', HIPPO_T_SIZE - HIPPO_MIB, $ends[1]);
                $kernel === null || $b->kernel('sdh', $kernel);
            };
            $empty = [str_repeat("\0", HIPPO_MIB), str_repeat("\0", HIPPO_MIB)];
            foreach (['zeros' => [], 'a foreign one' => [[2048, 120000]], 'a foreign two' => [[34, 4095], [4096, 129023]]] as $what => $foreign) {
                foreach (['', "mapper/sdh$n", 'sdh1'] as $sb) {
                    $shut = array_replace_recursive($ini, ['tank' => ['deviceSb' => $sb, 'fsStatus' => 'Unmountable: wrong or no file system']]);
                    foreach ([true, false] as $anew) {
                        foreach ([true, false] as $exam) {
                            $rows++;
                            file_put_contents("{$b->tmp}/file.json", $file);
                            $GLOBALS['hippoBoot'] = 'boot-1';
                            $to($table, $lay($good));
                            $b->ini($shut);
                            $look = function (string $when, bool $exam) use ($b, $id, $n, $shut, $what, $sb, $anew, $size, &$bad): array {
                                $exam && $b->exam();
                                $x = hippoFileNow(hippoFile(), $shut, time(), "{$b->tmp}/lab/block")['tank'];
                                $s = hippoSheetOf($x['e'], 'tank', $x['d']);
                                preg_match_all('/-part\d+/', (string) json_encode($s), $m);
                                $is = [$s['no'], $s['table'] !== [], $s['marks'] !== [], $s['head'] !== [], array_values(array_unique($m[0]))];
                                if ($is !== [null, true, true, true, ["-part$n"]] || $x['e']['psize'] !== $size) {
                                    $bad["data in $n, $what, «$sb», " . ($anew ? 'started anew' : 'running') . ", $when"] = json_encode([$x['state'], $x['e']['psize'], ...$is]);
                                }
                                return $x;
                            };
                            $GLOBALS['hippoBoot'] = $anew ? 'boot-2' : 'boot-1';
                            $to($foreign === [] ? $empty : hippoMakeGpt($foreign, id: 'foreign'), $anew ? $lay($foreign) : null);
                            $look($exam ? 'examined' : 'not examined', $exam);
                            $to($table, $anew ? null : $lay($foreign));             // written back; the kernel has the foreign ones, read again before or by the start
                            $look('written back, ' . ($exam ? 'examined' : 'not examined') . ' before, examined', true);
                            $GLOBALS['hippoBoot'] = 'boot-3';
                            $b->kernel('sdh', $lay($good));
                            $x = $look('… started anew, examined', true);
                            if ([$x['state'], $x['head'], $keep($x['e'])] !== ['ok', null, $was]) {
                                $bad["data in $n, $what, «$sb», " . ($anew ? 'started anew' : 'running') . ', at the end' . ($exam ? '' : ', not examined')] = json_encode([$x['state'], $x['head'], $keep($x['e'])]);
                            }
                        }
                    }
                }
            }
        } finally {
            $b->close();
        }
    }
    same('hippo matrix: in every row the way back leads to the data\'s own partition, and at the end the record is as it was', [108, []], [$rows, $bad]);
}

/** A pool's disk of four partitions goes into the array: its data lay in the fourth, the array's is the first. What the record has of the fourth is never written there */
function testHippoPartArray(): void
{
    $u = '12345678-1234-1234-1234-123456789abc';
    $id = 'MODEL_SERIAL-tank';
    $four = [[2048, 4095], [4096, 20479], [20480, 61439], [61440, 129023]];
    $b = new HippoBench(hardeningTmp('hippo-partarray'));
    try {
        $ini = array_diff_key(hippoBenchServer($b), ['tank2' => 1]);
        $b->marks = [];
        $b->disk('sdh', hippoMakeGpt($four, id: 'four'), array_map(fn (int $i): array => [$i + 1, $four[$i][0] * 512, ($four[$i][1] - $four[$i][0] + 1) * 512], [0, 1, 2, 3]), "ata-$id");
        $b->write('sdh4', 0, hippoMakeLuks2($u));
        $ini['tank'] = ['deviceSb' => 'mapper/sdh4', 'fsType' => 'luks:btrfs'] + $ini['tank'];
        hippoSetHeads(true);
        $b->ini($ini);
        $b->exam();
        $was = $b->entry($id);
        $b->md(3, 'sdh', 2048 * 512, 2048 * 512);
        $in = array_diff_key($ini, ['tank' => 1]) + ['disk3' => ['name' => 'disk3', 'type' => 'Data', 'deviceSb' => 'md3p1', 'fsStatus' => 'Unmountable: wrong or no file system', 'fsType' => 'auto', 'uuid' => ''] + $ini['tank']];
        $see = function (array $ini) use ($b): array {
            $b->ini($ini);
            $b->exam();
            $x = hippoFileNow(hippoFile(), $ini, time(), "{$b->tmp}/lab/block")['disk3'];
            $s = hippoSheetOf($x['e'], 'disk3', $x['d']);
            return [$x['e']['part'], $x['e']['uuid'], $s['no'], $s['table'] !== [], $s['marks'], $s['head']];
        };
        same('hippo part: into the array, shut: the record is the fourth one\'s still, and no mark and no header of it for the array\'s device', [[4, $u, null, true, [], []], $was['marks'], $was['psize']], [$see($in), $b->entry($id)['marks'], $b->entry($id)['psize']]);
        // formatted there: seen with the server running, known for sure once it was started with it
        $b->write('md3p1', 0, 'XFSB');
        $b->marks['md3p1'] = [[0, 4, '33333333-2222-3333-4444-555555555555']];
        $on = array_replace_recursive($in, ['disk3' => ['fsStatus' => 'Mounted', 'fsType' => 'xfs']]);
        same('hippo part: … formatted and mounted there: another mark, and the fourth one\'s still not for the array', [4, $u, 'other', false, [], []], $see($on));
        $file = hippoFile();
        hippoMine('disk3');
        same('hippo part: … «That was me»: the array\'s own partition with its own mark', [1, 2048 * 512, '33333333-2222-3333-4444-555555555555'], [$b->entry($id)['part'], $b->entry($id)['psize'], $b->entry($id)['uuid']]);
        hippoFileKeep($file);
        $GLOBALS['hippoBoot'] = 'boot-2';
        same('hippo part: … or the server started with it: the same', [1, '33333333-2222-3333-4444-555555555555', null, true], array_slice($see($on), 0, 4));
        same('hippo part: … and its mark\'s block is for the array\'s device', true, str_contains(hippoSheetOf($b->entry($id), 'disk3', hippoFileDisks($on)['disk3'])['marks'][0][1] ?? '', 'PART=/dev/md${N}p1'));
    } finally {
        $b->close();
    }
}

/** What the lab found in the blocks that write (2026-12-28): a letter wrong, a line lost or twice there may never end in an OK, and the array's parity comes out right */
function testHippoSheetLines(): void
{
    $b = new HippoBench(hardeningTmp('hippo-lines'));
    try {
        [$cmds, $room] = ["{$b->tmp}/cmds", "{$b->tmp}/room"];
        $dd = escapeshellarg((string) bin('dd'));
        $t = escapeshellarg($b->tmp);
        hippoCommands($cmds, $b->tmp, ['dd' => "case \"\$*\" in *conv=fdatasync*) echo \"dd \$(<$t/way)\" >> $t/md-asked; [ ! -e $t/fail ] || exit 1;; esac; exec $dd \"\$@\""]);
        $ini = hippoBenchServer($b, ['disk1' => ['fsType' => 'luks:xfs'], 'tank' => ['fsType' => 'luks:xfs', 'uuid' => '']]);
        unset($ini['tank2']);
        $b->ini($ini);
        $luks = ['disk1' => hippoMade('luks2')[1], 'tank' => hippoMade('luks2', true)[1]];
        $b->write('md1p1', 0, $luks['disk1']);
        $b->write('sdh1', 0, $luks['tank']);
        hippoSetHeads(true);
        $b->exam();
        [$all, $kept] = [[], []];
        foreach (['disk1', 'tank'] as $n) {
            $e = $b->entry("MODEL_SERIAL-$n");
            $kept[$n] = (string) gzdecode((string) file_get_contents(hippoHeadFile("MODEL_SERIAL-$n")));            // a deleted key slot's rest is not in it
            $all[$n] = [...array_column(hippoSheet($e), 1), ...array_column(hippoSheetMarks($e), 1), ...array_column(hippoSheetHead($e), 1)];
        }
        same('hippo lines: an encrypted disk in the array and one that is a pool: every block there is', [8, 8], array_map('count', array_values($all)));

        // what one letter or one line less would turn into harm, or into an OK that isn't one: nowhere on the sheet
        $never = function (string $t): array {
            $t = (string) preg_replace("/^((?:if GOOD=\S+ &&\n)?base64 -d <<'EOF') \| gunzip > \\\$GOOD-(start|end) &&\$/m", '$1', $t);          // from the sheet's own lines, never a file by its name
            return array_keys(array_filter(['conv=fsync' => str_contains($t, 'conv=fsync'), 'gunzip' => str_contains($t, 'gunzip'), 'an OK of its own' => (bool) preg_match('#echo OK(?!; else echo STOP; fi(?: </dev/null)?;)|(?<!; then\n)echo OK#', $t)]));
        };
        same('hippo lines: never conv=fsync (one letter less fills up with zeros), never gunzip with a file (one letter wrong puts the only copy away), never an OK a shell reaches by itself', [[], []],
            [$never(implode("\n", $all['disk1'])), $never(implode("\n", $all['tank']))]);
        same('hippo lines: … each of them would stand out', [['conv=fsync'], ['gunzip'], ['an OK of its own'], ['an OK of its own']], array_map($never, ['dd conv=fsync', '(gunzip -c "$HEADER/x" > $GOOD-header)', "x &&\necho OK || echo STOP; unset N", "x\necho OK; else echo STOP; fi;"]));
        $sets = fn (array $blocks): array => array_map(fn (string $x): array => [substr_count($x, 'mdcmd'), preg_match_all('/^ +trap "mdcmd set \$\{WAS:-md_write_method\}" EXIT; mdcmd set md_write_method 1$/m', $x)], $blocks);
        same('hippo lines: parity is written another way only for what goes through md, the mark and the header, and what gives the old way back stands before it; a pool\'s disk: not a word of it',
            [[[0, 0], [0, 0], [0, 0], [0, 0], [3, 1], [0, 0], [0, 0], [3, 1]], array_fill(0, 8, [0, 0])], [$sets($all['disk1']), $sets($all['tank'])]);

        // done, as pasted into a terminal
        file_put_contents("{$b->tmp}/mdstat", "rdevId.1=MODEL_SERIAL-disk1\n");
        $part = ['disk1' => "{$b->tmp}/dev/md1p1", 'tank' => "{$b->tmp}/dev/by-id-ata-MODEL_SERIAL-tank-part1"];
        $put = function (string $n, string $bytes) use ($b, $part): string {
            $h = fopen($part[$n], 'w');
            fwrite($h, $bytes);
            ftruncate($h, (int) $b->entry("MODEL_SERIAL-$n")['psize']);
            fclose($h);
            return (string) hash_file('xxh3', $part[$n]);
        };
        $paste = function (array $blocks, string $way = '0', ?callable $first = null) use ($b, $room, $cmds): array {
            exec('rm -rf ' . escapeshellarg($room));
            mkdir("$room/boot", 0700, true);
            mkdir("$room/tmp", 0700, true);
            file_put_contents("{$b->tmp}/way", "$way\n");
            @unlink("{$b->tmp}/md-asked");
            $first === null || $first();
            $text = strtr(implode("\n", $blocks), ["{$b->tmp}/" => "{$b->tmp}/", '/dev/disk/by-id/' => "{$b->tmp}/dev/by-id-", '/dev/' => "{$b->tmp}/dev/", '/proc/mdstat' => "{$b->tmp}/mdstat", '/boot/' => "$room/boot/", '/tmp/' => "$room/tmp/",
                'conv=fdatasync' => 'conv=fdatasync,notrunc']);
            if (preg_match('#/dev/|/proc/|/mnt/|/boot\b|of=/|(?<![\w$/])/tmp/#', str_replace(["$room/", "{$b->tmp}/"], '', $text))) {
                return [['refused'], [], ''];
            }
            $says = array_values(array_intersect(hippoPaste($text, $b->tmp, $cmds), ['OK', 'STOP']));
            return [$says, file("{$b->tmp}/md-asked", FILE_IGNORE_NEW_LINES) ?: [], trim((string) file_get_contents("{$b->tmp}/way"))];
        };
        $wiped = fn (string $x): string => substr_replace(substr_replace($x, str_repeat("\0", 6), 0, 6), str_repeat("\0", 6), 16384, 6);
        $gone = fn (string $x): string => str_repeat("\0", strlen($x));
        foreach (['0', '1'] as $way) {
            foreach (['disk1' => fn (string ...$x): array => ['dump', 'set md_write_method 1', ...array_map(fn (string $w): string => "$w 1", $x), "set md_write_method $way"], 'tank' => fn (string ...$x): array => array_map(fn (string $w): string => "$w $way", $x)] as $n => $asks) {
                [, , , , $mark, $fetch, , $head] = $all[$n];
                $whole = $put($n, $luks[$n]);
                $put($n, $wiped($luks[$n]));
                same("hippo lines: $n, parity written the way «{$way}»: the mark: OK, whole again; around the writing, and never longer, the array's parity comes from all disks", [[['OK'], $asks('dd', 'dd'), $way], true], [$paste([$mark], $way), hash_file('xxh3', $part[$n]) === $whole]);
                $files = [];
                foreach (glob("$room/boot/*") ?: [] as $f) {
                    $files[] = (string) preg_replace('/^.*-(\d+\.\w+)$/', '$1', $f) . ' ' . bin2hex((string) file_get_contents($f));
                }
                same("hippo lines: $n: … on the flash: what stood there and what was written, each as long as the mark — right behind it lie keys", ['0.new ' . bin2hex("LUKS\xba\xbe"), '0.old 000000000000', '16384.new ' . bin2hex("SKUL\xba\xbe"), '16384.old 000000000000'], $files);
                $was = $put($n, substr_replace($wiped($luks[$n]), 'x', 16384, 1));
                same("hippo lines: $n: … one of its places taken: STOP, nothing written, parity's way not touched", [[['STOP'], [], $way], true], [$paste([$mark], $way), hash_file('xxh3', $part[$n]) === $was]);
                $was = $put($n, $wiped($luks[$n]));
                touch("{$b->tmp}/fail");
                same("hippo lines: $n: … the disk refuses the write: STOP, and the way is as before", [[['STOP'], $asks('dd'), $way], true], [$paste([$mark], $way), hash_file('xxh3', $part[$n]) === $was]);
                $whole = $put($n, $kept[$n]);
                $was = $put($n, $gone($luks[$n]));
                same("hippo lines: $n: the header, cryptsetup's question answered with no: STOP, and the way is as before", [[['OK', 'STOP'], $asks('cryptsetup'), $way], true], [$paste([$fetch, $head], $way), hash_file('xxh3', $part[$n]) === $was]);
                unlink("{$b->tmp}/fail");
                same("hippo lines: $n: … with YES: OK, whole again, the same around it", [[['OK', 'OK'], $asks('cryptsetup'), $way], true], [$paste([$fetch, $head], $way), hash_file('xxh3', $part[$n]) === $whole]);
            }
        }
        touch("{$b->tmp}/quiet");
        rename("{$b->tmp}/log", "{$b->tmp}/log-kept");
        $put('disk1', $wiped($luks['disk1']));
        same('hippo lines: the kernel\'s log says nothing of the way: afterwards Unraid\'s default', [['OK'], ['dump', 'set md_write_method 1', 'dd 1', 'dd 1', 'set md_write_method'], '0'], $paste([$all['disk1'][4]], '1'));
        unlink("{$b->tmp}/quiet");
        rename("{$b->tmp}/log-kept", "{$b->tmp}/log");

        // one line lost, or there twice: OK only with everything in its place
        [$slip, $tried] = [[], 0];
        [, , , , $mark, $fetch, , $head] = $all['disk1'];
        foreach (['the mark' => [[], $mark, $wiped, $luks['disk1']], 'the header' => [[$fetch], $head, $gone, $kept['disk1']]] as $what => [$before, $block, $hurt, $is]) {
            $whole = $put('disk1', $is);
            $l = explode("\n", $block);
            foreach ($l as $i => $line) {
                foreach (['lost' => array_diff_key($l, [$i => 1]), 'twice' => [...array_slice($l, 0, $i + 1), ...array_slice($l, $i)]] as $how => $lines) {
                    $put('disk1', $hurt($luks['disk1']));
                    [$says] = $paste([...$before, implode("\n", $lines)]);
                    $tried++;
                    if (count(array_keys($says, 'OK', true)) > count($before) && hash_file('xxh3', $part['disk1']) !== $whole || in_array('refused', $says, true)) {
                        $slip[] = "$what, $how: $line";
                    }
                }
            }
        }
        same('hippo lines: each line of the mark\'s and the header\'s block lost once, and twice there: never OK without the whole thing', [[], true], [$slip, $tried > 100]);
        $was = $put('disk1', $wiped($luks['disk1']));
        same('hippo lines: a letter less in the loop\'s own word: it has nothing to do, and that is no OK', [['STOP'], true], [$paste([str_replace('for K in $MARKS', 'for K in $MARK', $mark)])[0], hash_file('xxh3', $part['disk1']) === $was]);
        // the data folder lies on the locked disk itself: the downloaded file in /tmp, as the sheet says
        rename("{$b->tmp}/heads", "{$b->tmp}/away");
        $file = "{$b->tmp}/away/" . basename(hippoHeadFile('MODEL_SERIAL-disk1'));
        $tmp = str_replace("HEADER={$b->tmp}/heads ", "HEADER=$room/tmp ", $fetch, $n);
        $whole = $put('disk1', $kept['disk1']);
        $put('disk1', $gone($luks['disk1']));
        $names = function () use ($room): array { $n = array_map('basename', glob("$room/tmp/*") ?: []); sort($n, SORT_STRING); return $n; };
        $says = $paste([$tmp], '0', fn () => copy($file, "$room/tmp/" . basename($file)));
        same('hippo lines: the header\'s file in /tmp, HEADER=/tmp: found; what the block lays beside it has another name, and the file is as it was', [1, ['OK'], [basename($file), 'disk1-IALdisk1-header'], md5_file($file)],
            [$n, $says[0], $names(), md5_file("$room/tmp/" . basename($file))]);
        same('hippo lines: … and the last block writes it back', [['OK', 'OK'], true, [basename($file)]],
            [$paste([$tmp, $head], '0', fn () => copy($file, "$room/tmp/" . basename($file)))[0], hash_file('xxh3', $part['disk1']) === $whole, $names()]);
        same('hippo lines: … unpacked by the browser (.img): STOP', ['STOP'], $paste([$tmp], '0', fn () => file_put_contents("$room/tmp/" . basename($file, '.gz'), 'x'))[0]);
        rename("{$b->tmp}/away", "{$b->tmp}/heads");
        $was = $put('disk1', $wiped($luks['disk1']));
        // the folder of the headers may be called anything: an umlaut, a blank, a quote
        $GLOBALS['hippoHeadsDir'] = "{$b->tmp}/Köpfe d'ici";
        rename("{$b->tmp}/heads", $GLOBALS['hippoHeadsDir']);
        same('hippo lines: the headers lie in a folder with an umlaut, a blank and a quote in its name: found', ['OK'], $paste([hippoSheetHead($b->entry('MODEL_SERIAL-disk1'))[0][1]])[0]);
        same('hippo lines: a letter less in «fdatasync»: dd doesn\'t know that word: STOP, nothing written', [['STOP'], true], [$paste([str_replace('conv=fdatasync', 'conv=datasync', $mark)])[0], hash_file('xxh3', $part['disk1']) === $was]);
    } finally {
        $b->close();
    }
}

/**
 * The header's way back with the real cryptsetup (Unraid's), on files: the last block compares before it writes, and it asks about a copy, for cryptsetup writes even while it reads. Only `luksHeaderRestore`
 * itself is noted, and told not to ask (-q): a person types YES there
 */
function testHippoHeadBlock(): void
{
    $real = bin('cryptsetup');
    if ($real === null) {
        check('hippo head block: no cryptsetup here (Unraid has it): not tried', true);
        return;
    }
    $b = new HippoBench(hardeningTmp('hippo-headblock'));
    try {
        $ini = hippoBenchServer($b, ['disk1' => ['fsType' => 'luks:xfs']]);
        $b->ini($ini);
        [$dir, $room, $part] = ["{$b->tmp}/cmds", "{$b->tmp}/room", "{$b->tmp}/dev/md1p1"];
        hippoCommands($dir, $b->tmp, ['cryptsetup' => 'echo "$@" >> ' . escapeshellarg("{$b->tmp}/asked") . '; exec ' . escapeshellarg($real) . ' "$@"'], escapeshellarg($real) . ' -q "$@"');
        file_put_contents("{$b->tmp}/mdstat", "rdevId.1=MODEL_SERIAL-disk1\n");
        foreach (['one', 'two'] as $k) {
            file_put_contents("{$b->tmp}/key-$k", "made up $k");
        }
        $quick = '--pbkdf pbkdf2 --pbkdf-force-iterations 1000 --key-file ' . escapeshellarg("{$b->tmp}/key-one");
        $img = "{$b->tmp}/made.img";
        $luks = function (string $words) use ($real, $quick, $img): bool {
            exec("$real -q " . $words . " $quick " . escapeshellarg($img) . ' 2>/dev/null </dev/null', $out, $code);
            return $code === 0;
        };
        $made = function (string $type, ?string $uuid = null) use ($img, $luks): string {
            $h = fopen($img, 'w');
            ftruncate($h, 8 * HIPPO_MIB);
            fclose($h);
            return $luks("luksFormat --type $type" . ($type === 'luks2' ? ' --luks2-metadata-size 16k --luks2-keyslots-size 1024k' : '') . ($uuid === null ? '' : " --uuid $uuid")) ? (string) file_get_contents($img, false, null, 0, 4 * HIPPO_MIB) : '';
        };
        hippoSetHeads(true);
        file_put_contents("{$b->tmp}/flash/file.json", '{}');
        $psize = 80 * HIPPO_MIB;                        // blkid looks for ZFS from 64 MiB on
        $b->md(1, 'sdc', 64 * 512, $psize);
        foreach (['luks2', 'luks1'] as $type) {
            $good = $made($type);
            file_put_contents($img, $good);
            $pass = $luks('luksAddKey --new-keyfile ' . escapeshellarg("{$b->tmp}/key-two")) ? (string) file_get_contents($img) : '';
            $uuid = (string) (hippoHead($good)['uuid'] ?? '');
            hippoHeadDrop('MODEL_SERIAL-disk1');
            array_map('unlink', ["{$b->tmp}/file.json", "{$b->tmp}/flash/file.json"]);          // a disk never seen before: what one of the two lost would come back from the other
            hippoSetHeads(true);
            $b->write('md1p1', 0, $good);
            $b->exam();
            $e = $b->entry('MODEL_SERIAL-disk1');
            same("hippo head block: $type: a header the real cryptsetup made is read and kept, a new password is another header with the same uuid", [36, $uuid, true, true], [strlen($uuid), $e['head']['uuid'] ?? null, $pass !== $good, ($x = hippoHead($pass)['uuid'] ?? null) === $uuid]);
            $three = array_map(fn (array $x): string => strtr($x[1], ["{$b->tmp}/heads" => "{$b->tmp}/heads", '/dev/' => "{$b->tmp}/dev/", '/proc/mdstat' => "{$b->tmp}/mdstat", '/boot/' => "$room/boot/", '/tmp/' => "$room/tmp/"]), hippoSheetHead($e));
            $gone = fn (int $at, int $n): string => substr_replace($good, str_repeat("\0", $n), $at, $n);
            $slot = (int) (hippoHead($good)['used'][1][0] ?? 0);
            $long = strlen($kept = (string) gzdecode((string) file_get_contents(hippoHeadFile('MODEL_SERIAL-disk1'))));             // what deleted key slots left behind is not in it
            $noise = implode('', array_map(fn (int $i): string => hash('sha512', "noise $i", true), range(1, 4 * HIPPO_MIB / 64)));
            $way = [['OK', 'OK', 'OK'], true, true, []];                    // asked for the disk: only to write · the header in its place (LUKS1: up to its last key slot) and nothing behind it, or the disk as it was · nothing left in /tmp
            $stop = [['OK', 'OK', 'STOP'], false, true, ['header']];
            foreach (['as it is' => [$good, $way], 'a new password since' => [$pass, $way], 'its beginning gone' => [$gone(0, 2 * HIPPO_MIB), $way], 'only the key slots gone' => [$gone($slot, 65536), $way], 'its first 4 KiB gone' => [$gone(0, 4096), $way],
                'its beginning gone, the mark written before it all the same (blkid calls it encrypted, without a uuid): the sheet sends straight to the header' => [array_reduce($e['marks'], fn (string $x, array $m): string => substr_replace($x, (string) hex2bin($m[1]), $m[0], intdiv(strlen($m[1]), 2)), $gone(0, 2 * HIPPO_MIB)), $stop], 'noise all over it' => [$noise, $way],
                'the second copy broken' => [$gone(16384, 4096), $way], 'encrypted anew under the same uuid' => [$made($type, $uuid), $stop], 'another disk\'s' => [$made($type), $stop],
                ...array_combine(array_map(fn (string $f): string => "formatted since: $f", ['xfs', 'btrfs', 'zfs', 'ext4']), array_map(fn (string $f): array => [str_pad(str_repeat("\0", hippoMade($f)[0]) . hippoMade($f)[1], 4 * HIPPO_MIB, "\0"), $stop], ['xfs', 'btrfs', 'zfs', 'ext4'])),
                'an xfs that wrote over its beginning only' => [substr_replace($good, substr(hippoMade('xfs')[1], 0, 4096), 0, 4096), $stop]] as $what => [$bytes, $want]) {
                exec('rm -rf ' . escapeshellarg($room));
                mkdir("$room/boot", 0700, true);
                mkdir("$room/tmp", 0700, true);
                @unlink("{$b->tmp}/asked");
                $h = fopen($part, 'w');
                fwrite($h, $bytes);
                ftruncate($h, $psize);
                fclose($h);
                $was = hash_file('xxh3', $part);
                $text = implode("\n", $three);
                if (preg_match('#/dev/|/proc/|/mnt/|/boot\b|(?<![\w$/])/tmp/#', str_replace(["$room/boot/", "$room/tmp/", "{$b->tmp}/"], '', $text)) || count($three) !== 3 || strlen($bytes) !== 4 * HIPPO_MIB) {
                    check("hippo head block: $type, $what: nothing outside of the test's folder is named", false);
                    continue;
                }
                $out = hippoPaste($text, $b->tmp, $dir);
                $asked = array_values(preg_grep('#/md1p1#', explode("\n", (string) @file_get_contents("{$b->tmp}/asked"))));
                same("hippo head block: $type, $what: " . ($want === $way ? 'it fits: given back' : 'STOP, cryptsetup gets no question to ask') . '; asked about the disk before: never', $want,
                    [array_values(array_intersect($out, ['OK', 'STOP'])), count($asked) === 1 && str_starts_with($asked[0], 'luksHeaderRestore '), $want === $way ? file_get_contents($part, false, null, 0, $long - 4096) === substr($kept, 0, $long - 4096) && file_get_contents($part, false, null, $long, 4 * HIPPO_MIB - $long) === substr($bytes, $long) : hash_file('xxh3', $part) === $was && !$asked, array_map(fn (string $f): string => substr((string) strrchr($f, '-'), 1), glob("$room/tmp/*"))]);
            }
            // what he says of such a header
            $is = function (string $bytes) use ($b, $ini): ?string {
                $b->write('md1p1', 0, $bytes);
                $b->exam();
                return hippoFileNow(hippoFile(), $ini, time(), "{$b->tmp}/lab/block")['disk1']['head'];
            };
            same("hippo head block: $type: what he says: its first 4 KiB gone, the key slots gone, all of it gone, whole again", [$type === 'luks2' ? 'half' : 'gone', 'gone', 'gone', null], array_map($is, [$gone(0, 4096), $gone($slot, 65536), $gone(0, 2 * HIPPO_MIB), $good]));
            $bare = array_reduce($e['marks'], fn (string $x, array $m): string => substr_replace($x, str_repeat("\0", intdiv(strlen($m[1]), 2)), $m[0], intdiv(strlen($m[1]), 2)), $good);
            same("hippo head block: $type: … only its mark gone, with or without a header kept: no broken header, the mark is what is missing", [$type === 'luks2' ? 2 : 1, null, true, null, true],
                [count($e['marks']), $is($bare), is_array($b->entry('MODEL_SERIAL-disk1')['mark'] ?? null), (function () use ($is, $good, $bare): ?string { hippoSetHeads(false); $is($good); $x = $is($bare); return $x; })(), is_array($b->entry('MODEL_SERIAL-disk1')['mark'] ?? null)]);
        }
    } finally {
        $b->close();
    }
}

/**
 * The accident nobody noticed, then a restart: the disk can't be mounted, no examination has seen it since. The examination is the first step on the board, it is not held back by that alone, it finds the
 * cause — and takes nothing good out of the file, however long the disk stays shut
 */
function testHippoAfterRestart(): void
{
    $u = '12345678-1234-1234-1234-123456789abc';
    $disk = 'MODEL_SERIAL-disk1';
    $wrong = 'Unmountable: wrong or no file system';
    // examined an hour ago with all well; $do gets: the bench, its disks, look(ini) — his patients with this very look —, exam(ini) — the examination after it, as hippoExamJob() is started —, keys(patient)
    $lab = function (array $over, callable $do, array $without = [], ?callable $first = null): void {
        $b = new HippoBench(hardeningTmp('hippo-restart'));
        try {
            $ini = array_diff_key(hippoBenchServer($b, $over), array_flip($without));
            $first === null || $first($b);
            $b->ini($ini);
            $zpool = watchDisksPool('ok');
            $b->lab->look($ini, time() - 7200, $zpool);
            $b->exam();
            hippoFileChange(fn (array $f): array => ['disks' => array_map(fn (array $e): array => ['seen' => time() - 3600] + $e, $f['disks'])] + $f);
            $GLOBALS['hippoBoot'] = 'boot-2';
            $look = function (array $ini) use ($b, $zpool): array {
                return array_column($b->lab->look($ini, time(), array_filter($zpool, fn (string $n): bool => ($ini[$n]['fsStatus'] ?? '') === 'Mounted', ARRAY_FILTER_USE_KEY)), null, 'name');
            };
            $exam = function (array $ini) use ($b, $look): array {
                $p = $look($ini);
                $b->ini($ini);
                $b->exam([], array_values($p));
                return $look($ini);
            };
            $keys = fn (array $p): array => array_map(fn (array $c): string => $c['sit'] . ': ' . implode(' ', array_column($c['board']['parts'] ?? [], 0)), $p['cases']);
            $do($b, $ini, $look, $exam, $keys);
        } finally {
            $b->close();
        }
    };
    $page = fn (HippoBench $b, array $ini, array $p): array => array_column(hippoFilePage(hippoFile(), hippoFileNow(hippoFile(), $ini, time(), "{$b->tmp}/lab/block"), hippoExamIll($ini, array_values($p), "{$b->tmp}/lab/block", hippoFile()['disks']), [])['disks'], null, 'name');
    $good = function (string $id): array {
        $e = hippoFile()['disks'][$id];
        return ['key' => $e['table']['key'], 'raw' => $e['table']['raw'], 'uuid' => $e['uuid'], 'marks' => $e['marks'], 'fs' => $e['fs'], 'luks' => $e['luks'], 'part' => $e['part'], 'mates' => $e['mates']];
    };
    $today = 'lost: diag lost check emptied zero format always';

    // the mark is gone
    $lab([], function (HippoBench $b, array $ini, callable $look, callable $exam, callable $keys) use ($disk, $wrong, $page, $good, $today): void {
        $was = $good($disk);
        $b->write('md1p1', 0, "\0\0\0\0");
        $shut = array_replace_recursive($ini, ['disk1' => ['fsStatus' => $wrong]]);
        $b->asked = [];
        $p = $look($shut);
        $x = $page($b, $shut, $p)['disk1'];
        same('hippo restart: not examined since it can\'t be mounted: that first, before Unraid\'s check, one sentence for the diagnostics, nothing else changed', [str_replace(': diag ', ': @exam_first @diag_too ', $today)], $keys($p['disk1']));
        same('hippo restart: … nothing was read for that; the examination won\'t leave it out', [[], false], [$b->asked, $x['skip']]);
        $p = $exam($shut);
        same('hippo restart: … examined: the record\'s board, the only one, and the sheet has the mark\'s blocks', [['mark_gone: @format @sheet @diag_too always'], true, true], [$keys($p['disk1']), $p['disk1']['cases'][0]['p']['shut'] ?? null, $page($b, $shut, $p)['disk1']['way']['marks']]);
        same('hippo restart: … read, not left out; the good mark and the good table as they were', [true, [], $was], [in_array('start sdc', $b->asked, true), hippoFile()['last']['skipped'], $good($disk)]);
        $exam($shut);
        same('hippo restart: … and after the next one', $was, $good($disk));
        // Unraid may name no file system for it any more
        $exam(array_replace_recursive($shut, ['disk1' => ['fsType' => 'auto']]));
        same('hippo restart: … Unraid says «auto»: the record still knows which file system it was', $was, $good($disk));
        // written back, and it mounts: over
        $b->write('md1p1', 0, 'XFSB');
        same('hippo restart: … written back: nothing', [], $keys($exam($ini)['disk1']));
    });

    // nothing the record would know better
    $lab([], function (HippoBench $b, array $ini, callable $look, callable $exam, callable $keys) use ($wrong, $today): void {
        $shut = array_replace_recursive($ini, ['disk1' => ['fsStatus' => $wrong]]);
        $look($shut);
        same('hippo restart: examined, and nothing is other than in the record: today\'s advice behind «Investigate», and no second examination', [str_replace(': diag ', ': @why_first @diag_too ', $today)], $keys($exam($shut)['disk1']));
        same('hippo restart: … mounted for a while, then shut again: examine it once more', [str_replace(': diag ', ': @exam_first @diag_too ', $today)], (function () use ($b, $ini, $shut, $look, $keys): array {
            hippoFileChange(fn (array $f): array => ['disks' => array_map(fn (array $e): array => ['seen' => time() - 60] + $e, $f['disks'])] + $f);
            $look($ini);
            return $keys($look($shut)['disk1']);
        })());
        // whom it leaves out, it isn't recommended for: nobody is sent to a button that does nothing
        $said = function (array $more) use ($b, $shut, $look): array {
            $p = $look(array_replace_recursive($shut, ['disk1' => $more]));
            $b->ini($i = array_replace_recursive($shut, ['disk1' => $more]));
            $b->exam([], array_values($p));
            return [str_contains((string) json_encode($p['disk1']['cases']), 'exam_first'), in_array('disk1', hippoFile()['last']['skipped'], true), (bool) preg_grep('/ (?:sdc|md1p1)$/', $b->asked)];
        };
        same('hippo restart: … read errors, out of service: left in peace as before, and no word of an examination', [[false, true, false], [false, true, false]], [$said(['numErrors' => '3']), $said(['status' => 'DISK_DSBL'])]);
        // each reason by itself, whatever else his judgement makes of such a disk
        $case = ['sit' => 'lost', 'level' => 'bad', 'p' => ['name' => 'disk1', 'id' => 'MODEL_SERIAL-disk1'], 'board' => ['calm' => false, 'parts' => [['diag', 'n'], ['check', 's']]]];
        $first = function (array $more = [], array $cases = []) use ($b, $shut, $case): bool {
            $i = array_replace_recursive($shut, ['disk1' => $more]);
            $f = ['now' => time() + 5, 'shut' => [], 'file' => hippoFileNow(hippoFile(), $i, time(), "{$b->tmp}/lab/block"), 'paths' => ['block' => "{$b->tmp}/lab/block"]];
            return hippoExamFirst($f, [$case, ...$cases], ['disk1' => $i['disk1']])[0]['board']['parts'][0][0] === '@exam_first';
        };
        same('hippo restart: … it alone: the examination first; read errors, out of service, another red case beside it: not', [true, false, false, false], [$first(), $first(['numErrors' => '3']), $first(['status' => 'DISK_DSBL']), $first([], [['sit' => 'wear', 'level' => 'bad'] + $case])]);
        same('hippo restart: … Unraid\'s own word on a disk', [false, true, true], [hippoExamOut($shut['disk1']), hippoExamOut(['numErrors' => '3'] + $shut['disk1']), hippoExamOut(['status' => 'DISK_DSBL'] + $shut['disk1'])]);
        exec('mv ' . escapeshellarg("{$b->tmp}/lab/block/sdc") . ' ' . escapeshellarg("{$b->tmp}/sdc-away"));
        same('hippo restart: … gone from the server: the same', [[false, true, false], false], [$said([]), $first()]);
    });
    $shutCase = fn (string $sit, string $level = 'bad'): array => ['sit' => $sit, 'level' => $level];
    same('hippo restart: what holds an examination back: another red case beside it, reads, a pool that is gone; never what the record says, nor that it can\'t be mounted alone', ['shut', 'shut', 'shut', 'shut', 'ill', 'ill', 'ill', 'ill', null, null],
        array_map('hippoExamBar', [[$shutCase('lost')], [$shutCase('lost_place')], [$shutCase('unsure')], [$shutCase('locked'), $shutCase('table_gone')], [$shutCase('gone')], [$shutCase('lost'), $shutCase('wear')], [$shutCase('lost'), $shutCase('reads', 'look')],
            [$shutCase('emulated')], [$shutCase('mark_gone')], [$shutCase('unsure', 'look')]]));

    // the table
    $lab([], function (HippoBench $b, array $ini, callable $look, callable $exam, callable $keys) use ($disk, $wrong, $page, $good): void {
        $was = $good($disk);
        $shut = array_replace_recursive($ini, ['disk1' => ['fsStatus' => $wrong]]);
        $other = hippoMakeMbr(64, 100000, 'oth3');
        $b->write('sdc', 0, substr($other[0], 0, 512));
        same('hippo restart: another table: before the examination nobody can know', true, str_starts_with($keys($look($shut)['disk1'])[0], 'lost: @exam_first '));
        same('hippo restart: … examined: something else stands there, so nothing is written back', ['table_changed: @format @diag_too @ask'], $keys($exam($shut)['disk1']));
        hippoFileChange(function (array $f) use ($disk): array { $f['disks'][$disk]['new']['t'] -= 40 * 86400; return $f; });
        $p = $exam($shut);
        $x = $page($b, $shut, $p)['disk1'];
        same('hippo restart: … forty days later, the disk still shut: the good table stays the good one, it is still said, and the page promises nothing else', [$was, ['table_changed: @format @diag_too @ask'], ['changed', true, false]],
            [$good($disk), $keys($p['disk1']), [$x['state'], $x['shut'], $x['way']['table']]]);
        $b->write('sdc', 0, str_repeat("\0", 32768));
        $b->kernel('sdc', []);
        same('hippo restart: the table gone, no partition found: said at once, the examination finds the same, the good one stays', [['table_gone: @format @diag_too @ask @hope'], ['table_gone: @format @diag_too @ask @hope'], $was],
            [$keys($look($shut)['disk1']), $keys($exam($shut)['disk1']), $good($disk)]);
    });

    // an encrypted disk's header, kept or not
    foreach (['LUKS1' => hippoMakeLuks1($u), 'LUKS2' => hippoMakeLuks2($u)] as $v => $luks) {
        foreach ([true, false] as $keep) {
            $on = "$v, " . ($keep ? 'its header kept' : 'none kept');
            $lab(['disk1' => ['fsType' => 'luks:xfs']], function (HippoBench $b, array $ini, callable $look, callable $exam, callable $keys) use ($disk, $on, $v, $keep, $luks, $page, $good, $u): void {
                $sum = fn (bool $before = false): ?string => is_file($f = hippoHeadFile($disk, $before)) ? md5((string) file_get_contents($f)) : null;
                unlink("{$b->tmp}/lab/block/md1p1/holders/dm-0/dm/uuid");
                [$was, $kept] = [$good($disk), $sum()];
                $b->write('md1p1', 0, str_repeat("\0", 40960));
                foreach (['Unmountable: Volume not encrypted', 'Unmountable: Wrong encryption key'] as $i => $says) {
                    $shut = array_replace_recursive($ini, ['disk1' => ['fsStatus' => $says]]);
                    same("hippo restart: $on: its beginning gone, «{$says}»: the examination first", [true, false], [str_contains($keys($look($shut)['disk1'])[0], ': @exam_first '), $page($b, $shut, $look($shut))['disk1']['skip']]);
                    if ($i === 0) {
                        $look($ini);
                    }
                }
                foreach (['luks:xfs', 'auto'] as $fs) {
                    $shut['disk1']['fsType'] = $fs;
                    $p = $exam($shut);
                    same("hippo restart: $on: … examined, Unraid says «{$fs}»: the header is broken; the record's table, mark and header as they were", [[$keep ? 'head_gone: @format @head @diag_too always' : 'head_lost: @format @diag_too @ask'], $was, $kept, null, $keep],
                        [$keys($p['disk1']), $good($disk), $sum(), $sum(true), $page($b, $shut, $p)['disk1']['way']['head']]);
                }
                if (!$keep) {
                    return;
                }
                // a whole header stands there, with the same uuid, and it isn't the kept one: shut, nothing proves it
                $b->write('md1p1', 0, $v === 'LUKS1' ? substr_replace($luks, "\7", 208 + 9, 1) : hippoMakeLuks2($u, 'x', 4));
                $exam($shut);
                $exam($shut);
                same("hippo restart: $on: … another whole one of the same disk (a new password): not taken while the disk is shut, nothing put aside, nothing said", [$kept, null, null, $was], [$sum(), $sum(true), $b->entry($disk)['torn'], $good($disk)]);
                if ($v === 'LUKS1') {
                    $b->write('md1p1', 0, substr_replace($luks, "\7", 120, 1));
                    same("hippo restart: $on: … one with another main key: another header, said so, no block for it, the kept one stays", [['head_other: @format @head_only @diag_too @ask'], $kept, null], [$keys($exam($shut)['disk1']), $sum(), $sum(true)]);
                }
                // it opens with the new one: from then on as ever
                $b->write('md1p1', 0, $v === 'LUKS1' ? substr_replace($luks, "\7", 208 + 9, 1) : hippoMakeLuks2($u, 'x', 4));
                file_put_contents("{$b->tmp}/lab/block/md1p1/holders/dm-0/dm/uuid", "CRYPT-$v-" . str_replace('-', '', $u) . "-md1p1\n");
                $exam($ini);
                same("hippo restart: $on: … the disk opens with the new password: now it is taken, the one before it put aside", [true, $kept], [!in_array($sum(), [null, $kept], true), $sum(true)]);
            }, [], function (HippoBench $b) use ($luks, $v, $u, $keep): void {
                $b->write('md1p1', 0, $luks);
                @mkdir("{$b->tmp}/lab/block/md1p1/holders/dm-0/dm", 0700, true);
                file_put_contents("{$b->tmp}/lab/block/md1p1/holders/dm-0/dm/uuid", "CRYPT-$v-" . str_replace('-', '', $u) . "-md1p1\n");
                hippoSetHeads($keep);
            });
        }
    }

    // a ZFS pool of one disk, and a mirror
    foreach (['one disk' => ['tank2'], 'two disks' => []] as $what => $without) {
        $lab([], function (HippoBench $b, array $ini, callable $look, callable $exam, callable $keys) use ($what, $without, $page, $good): void {
            $tank = 'MODEL_SERIAL-tank';
            $was = $good($tank);
            $b->write('sdh1', 126976, str_repeat("\0", 8));
            $shut = array_replace_recursive($ini, ['tank' => ['fsStatus' => 'Unmountable: unsupported or no file system']]);
            $p = $look($shut);
            same("hippo restart: a ZFS pool of $what, shut, a mark gone: the examination first", [true, false], [str_contains($keys($p['tank'])[0], ': @exam_first '), $page($b, $shut, $p)['tank']['skip']]);
            $p = $exam($shut);
            same("hippo restart: … examined: " . ($without ? 'the way back is on the sheet' : 'no block for a mirror, the forum'), [[$without ? 'mark_gone: @format @sheet @diag_too always' : 'mark_gone: @format @diag_too @ask'], (bool) $without, $was],
                [$keys($p['tank']), $page($b, $shut, $p)['tank']['way']['marks'], $good($tank)]);
            if (!$without) {
                unset($shut['tank2']);
                $p = $exam($shut);
                same('hippo restart: … its other half not assigned any more: still a mirror\'s half, no block', [2, false], [$b->entry($tank)['mates'], $page($b, $shut, $p)['tank']['way']['marks']]);
            }
        }, $without);
    }

    // another disk at the place, one he has no table of
    $lab([], function (HippoBench $b, array $ini, callable $look, callable $exam, callable $keys) use ($disk, $wrong, $good, $page): void {
        $was = $good($disk);
        $b->disk('sdx', hippoMakeMbr(64, 131008, 'frgn'), [[1, 64 * 512, HIPPO_T_SIZE - 64 * 512]], 'ata-MODEL_SERIAL-foreign');
        $shut = array_replace_recursive($ini, ['disk1' => ['device' => 'sdx', 'id' => 'MODEL_SERIAL-foreign', 'idSb' => 'MODEL_SERIAL-foreign', 'fsStatus' => $wrong]]);
        $p = $look($shut);
        same('hippo restart: a foreign disk at the place, not in the record: the board as ever, and the examination leaves it out', [false, true], [str_contains((string) json_encode($p['disk1']['cases']), 'exam_first'), $page($b, $shut, $p)['disk1']['skip']]);
        $exam($shut);
        same('hippo restart: … nothing on it is taken for good, and the record of the disk that was there stays', [[], null, $was], [array_values(preg_grep('/ sdx1?$/', $b->asked)), $b->entry('MODEL_SERIAL-foreign'), $good($disk)]);
    });

    // the same disk at another place
    $lab([], function (HippoBench $b, array $ini, callable $look, callable $exam, callable $keys) use ($disk, $wrong, $good, $page): void {
        $was = $good($disk);
        unset($ini['disk1']);
        $ini['disk2'] = ['name' => 'disk2', 'device' => 'sdc', 'id' => $disk, 'idSb' => $disk, 'deviceSb' => 'sdc1', 'size' => '65536', 'rotational' => '1', 'spundown' => '0', 'status' => 'DISK_OK', 'numErrors' => '0', 'type' => 'Data', 'transport' => 'ata', 'fsType' => 'xfs', 'fsStatus' => $wrong];
        $b->md(2, 'sdc', 64 * 512, HIPPO_T_SIZE - 64 * 512);
        $b->marks['md2p1'] = $b->marks['md1p1'];
        $b->write('md2p1', 0, "\0\0\0\0");
        $p = $look($ini);
        $x = $page($b, $ini, $p)['disk2'];
        same('hippo restart: moved to another place, and shut there: no block yet, the examination first, and it isn\'t left out', ['moved', true, false], [$x['sheet']['no'], str_contains($keys($p['disk2'])[0], ': @exam_first '), $x['skip']]);
        $p = $exam($ini);
        $x = $page($b, $ini, $p)['disk2'];
        same('hippo restart: … examined: a new sheet, for the place it is at now; the good mark and table as they were', [null, true, true, ['disk2', 'md2p1'], ['mark_gone: @format @sheet @diag_too always'], $was],
            [$x['sheet']['no'], $x['way']['marks'], str_contains((string) json_encode($x['sheet']['marks']), 'N=2 '), [$b->entry($disk)['name'], $b->entry($disk)['md']], $keys($p['disk2']), $good($disk)]);
    });

    // a mirror's half, now alone at a place of the array
    $lab([], function (HippoBench $b, array $ini, callable $look, callable $exam, callable $keys) use ($good, $page): void {
        $half = 'MODEL_SERIAL-tank2';
        $was = $good($half);
        unset($ini['tank2'], $ini['disk1']);
        $ini['disk2'] = ['name' => 'disk2', 'device' => 'sdi', 'id' => $half, 'idSb' => $half, 'deviceSb' => 'sdi1', 'size' => '65536', 'rotational' => '1', 'spundown' => '0', 'status' => 'DISK_OK', 'numErrors' => '0', 'type' => 'Data', 'transport' => 'ata', 'fsType' => 'zfs',
            'fsStatus' => 'Unmountable: unsupported or no file system'];
        $b->md(2, 'sdi', 2048 * 512, HIPPO_T_SIZE - 4096 * 512);
        $b->marks['md2p1'] = $b->marks['sdi1'];
        $b->write('md2p1', 126976, str_repeat("\0", 8));
        $p = $exam($ini);
        $x = $page($b, $ini, $p)['disk2'];
        same('hippo restart: a mirror\'s half at a place of the array, shut, its mark gone: no block there either, the forum', ['pool', [[], [], []], ['mark_gone: @format @diag_too @ask'], $was],
            [$x['sheet']['no'], [$x['sheet']['table'], $x['sheet']['marks'], $x['sheet']['head']], $keys($p['disk2']), $good($half)]);
        $b->write('md2p1', 126976, "\x0c\xb1\xba\0\0\0\0\0");
        $ini['disk2']['fsStatus'] = 'Mounted';
        $x = $page($b, $ini, $exam($ini))['disk2'];
        same('hippo restart: … it runs there by itself, and was examined: a disk like any other, the blocks are back', [null, 1, true, true], [$x['sheet']['no'], $b->entry($half)['mates'], $x['way']['table'], $x['way']['marks']]);
    });

    // marks beside the good one, or in the place of one of two: from a shut disk none gets into the record
    $lab([], function (HippoBench $b, array $ini, callable $look, callable $exam) use ($disk, $wrong): void {
        $own = '11111111-2222-3333-4444-555555555555';
        $marks = fn (string $id): array => array_column($b->entry($id)['marks'], 0);
        $shut = array_replace_recursive($ini, ['disk1' => ['fsStatus' => $wrong]]);
        $b->write('md1p1', 8192, 'ALIE');
        $b->marks['md1p1'] = [[0, 4, $own], [8192, 4, 'aaaaaaaa-0001-4000-8000-000000000001']];
        $exam($shut);
        same('hippo restart: a foreign mark beside the good one, the disk shut: the record keeps its own', [0], $marks($disk));
        $b->write('md1p1', 8192, "\0\0\0\0");
        $b->write('md1p1', 4096, 'XFSB');
        $b->marks['md1p1'] = [[0, 4, $own], [4096, 4, $own]];
        $exam($ini);
        $two = $marks($disk);
        $b->write('md1p1', 4096, "\0\0\0\0");
        $b->write('md1p1', 8192, 'ALIE');
        $b->marks['md1p1'] = [[0, 4, $own], [8192, 4, 'aaaaaaaa-0001-4000-8000-000000000001']];
        $exam($shut);
        same('hippo restart: … two of its own, one gone and a foreign one there instead: both stay', [[0, 4096], [0, 4096]], [$two, $marks($disk)]);
        // ZFS moves its marks as it writes: a pool that is mounted is taken at its word, as ever
        $b->write('sdh1', 126976, str_repeat("\0", 8));
        $b->write('sdh1', 258048, "\x0c\xb1\xba\0\0\0\0\0");
        $b->marks['sdh1'] = [[258048, 8, '7777777777777777777']];
        $exam($ini);
        same('hippo restart: … a mounted ZFS pool whose marks have moved: the new places', [258048], $marks('MODEL_SERIAL-tank'));
    });

    // no mark is in the record: one read on a disk that can't be mounted isn't the good one
    $lab([], function (HippoBench $b, array $ini, callable $look, callable $exam) use ($disk, $wrong): void {
        hippoFileChange(function (array $f) use ($disk): array { $f['disks'][$disk] = ['uuid' => '', 'marks' => []] + $f['disks'][$disk]; return $f; });
        $mark = fn (): array => [$b->entry($disk)['uuid'], $b->entry($disk)['marks'], $b->entry($disk)['mark']];
        $exam(array_replace_recursive($ini, ['disk1' => ['fsStatus' => $wrong]]));
        $a = $mark();
        $exam($ini);
        same('hippo restart: no mark in the record, one on a shut disk: not taken for the good one; mounted: taken', [['', [], null], ['11111111-2222-3333-4444-555555555555', [[0, bin2hex('XFSB')]], null]], [$a, $mark()]);
    });

    // the page: the button under that very step, and the sentence that fits a disk that is shut
    $js = (string) file_get_contents(OFFICE_WEB . '/desks/hippocrash/desk.js');
    same('hippo restart: the button stands under the step that asks for it; the record says no «after 30 days» of a disk that is shut', [1, 1], [substr_count($js, "under('@exam_first', whyButton(p, c) || examButton('small'), "), substr_count($js, "d.shut ? 'file.changed_shut' : 'file.changed_text'")]);
}

/** What stands in the file: his judgement, its boards, and the page's words for it. A board as its keys: one order on all of them */
function testHippoFileCases(): void
{
    $b = new HippoBench(hardeningTmp('hippo-filecases'));
    $zpool = watchDisksPool('ok');
    $now = time();
    $all = fn (HippoBench $b, array $ini, int $t): array => array_column($b->lab->look($ini, $t, $zpool), 'cases', 'name');
    $keys = fn (array $c): string => str_replace('@', '', implode(' ', array_column($c['board']['parts'] ?? [], 0)));
    $see = fn (HippoBench $b, array $ini): array => array_map(fn (array $cases): array => array_map(fn (array $c): array => [$c['sit'], $c['level'], !empty($c['p']['after']), $keys($c)],
        array_values(array_filter($cases, fn ($c) => in_array($c['sit'], [...HIPPO_FILE_CASES, 'selftest'], true)))), $all($b, $ini, $now));
    try {
        $ini = hippoBenchServer($b);
        $b->ini($ini);
        $b->exam();
        $x = $see($b, $ini);
        same('hippo file cases: examined, all well: nothing', [[], [], []], [$x['parity'], $x['disk1'], $x['tank']]);
        // wiped while the server runs: the pool's disk goes on from the kernel's memory
        $b->write('sdh', 0, str_repeat("\0", HIPPO_MIB));
        same('hippo file cases: a table is gone, nobody examined it yet: he can\'t know, and says nothing', [], $see($b, $ini)['tank']);
        $b->exam();
        same('hippo file cases: … examined: red, the server still runs; a pool of two has no way back on the sheet: copy, and ask', [['table_gone', 'bad', false, 'stay format diag_too copy ask']], $see($b, $ini)['tank']);
        $b->kernel('sdh', []);
        $GLOBALS['hippoBoot'] = 'boot-2';
        same('hippo file cases: … restarted, no partition found: red, and what to do now; nothing of what is lost, for it is one of two', [['table_gone', 'bad', true, 'format diag_too ask']], $see($b, $ini)['tank']);
        // an array disk: the kernel's partition goes with the table, the disk goes on through md
        $b->write('sdc', 0, str_repeat("\0", 32768));
        $b->kernel('sdc', []);
        same('hippo file cases: an array disk without its table that still runs, and nothing of its file system at its place: copy, and ask', [['table_gone', 'bad', false, 'stay format diag_too copy ask']], $see($b, $ini)['disk1']);
        $shut = array_replace_recursive($ini, ['disk1' => ['fsStatus' => 'Unmountable: wrong or no file system']]);
        same('hippo file cases: … not mounted any more: what to do now', [['table_gone', 'bad', true, 'format diag_too ask hope']], $see($b, $shut)['disk1']);
        $x = $all($b, $shut, $now + 60)['disk1'];
        same('hippo file cases: … one advice: that it can\'t be mounted is a sentence there, no board of its own', [[], true], [array_values(array_intersect(array_column($x, 'sit'), HIPPO_SHUT)), $x[0]['p']['shut'] ?? null]);
        same('hippo file cases: … asleep: said all the same', 'table_gone', $see($b, array_replace_recursive($ini, ['disk1' => ['spundown' => '1']]))['disk1'][0][0] ?? null);
        // another one
        $ends = hippoMakeMbr(64, 100000, 'oth3');
        $b->write('sdb', 0, substr($ends[0], 0, 512));
        $b->exam();
        same('hippo file cases: another table on a parity disk: a suspicion, not an alarm; there are no files to save', [['table_changed', 'look', false, 'diag table_parity always']], $see($b, $ini)['parity']);
        $page = hippoFilePage(hippoFile(), hippoFileNow(hippoFile(), $ini, $now, "{$b->tmp}/lab/block"), [], []);
        same('hippo file cases: … the second disk of a pool with the pool\'s file system, as Unraid names it at the first', ['zfs', 'zfs'], array_column(array_slice($page['disks'], 2), 'fs'));
        same('hippo file cases: … the page shows both', [['parity', 'changed', 1], ['disk1', 'gone', 0], ['tank', 'gone', 0], ['tank2', 'ok', 0]], array_map(fn (array $d): array => [$d['name'], $d['state'], count($d['was'])], $page['disks']));
        same('hippo file cases: … and which of them has a way back on the sheet', [false, true, false, false], array_column(array_column($page['disks'], 'way'), 'table'));
        hippoMine('parity');
        same('hippo file cases: … «That was me»: over', [], $see($b, $ini)['parity']);
        // a self-test that failed
        file_put_contents("{$b->tmp}/tests.json", jsonEncode(['v' => 1, 'disks' => ['MODEL_SERIAL-tank2' => ['asked' => $now, 'last' => ['kind' => 'short', 'how' => 'ok', 'at' => $now], 'bad' => ['kind' => 'long', 'how' => 'failed', 'at' => $now]], 'MODEL_SERIAL-parity' => ['asked' => $now, 'bad' => ['kind' => 'short', 'how' => 'failed', 'at' => $now]]]]));
        $x = $see($b, $ini);
        same('hippo file cases: a self-test found errors: a suspicion; a parity disk\'s board has no files to save', ['diag selftest always', 'diag selftest_parity always'], [end($x['tank'])[3] ?? null, end($x['parity'])[3] ?? null]);
    } finally {
        $b->close();
    }

    // a data disk whose table changed, and its mark
    $b = new HippoBench(hardeningTmp('hippo-filecases2'));
    try {
        $ini = hippoBenchServer($b);
        $b->ini($ini);
        $b->exam();
        $b->marks['md1p1'] = [];
        $b->write('md1p1', 0, "\0\0\0\0");
        $b->exam();
        same('hippo file cases: the file system\'s mark is missing, the disk still mounted: the sheet has the way back', [['mark_gone', 'bad', false, 'stay format sheet diag_too copy back always']], $see($b, $ini)['disk1']);
        $b->write('md1p1', 0, 'LUKS');
        $b->marks['md1p1'] = [[0, 4, '99999999-2222-3333-4444-555555555555']];
        $b->exam();
        same('hippo file cases: … another file system\'s stands there: a suspicion, and no way back: it would write over the new one', [['mark_changed', 'look', false, 'diag mark_changed always']], $see($b, $ini)['disk1']);
        $shut = array_replace_recursive($ini, ['disk1' => ['fsStatus' => 'Unmountable: wrong or no file system']]);
        same('hippo file cases: … and it can\'t be mounted: red, ask', [['mark_changed', 'bad', true, 'format diag_too ask']], $see($b, $shut)['disk1']);
        $b->write('md1p1', 0, 'XFSB');
        $b->marks['md1p1'] = [[0, 4, '11111111-2222-3333-4444-555555555555']];
        $b->write('sdc', 0, substr(hippoMakeMbr(64, 100000, 'oth3')[0], 0, 512));
        $b->exam();
        same('hippo file cases: another table on a data disk that runs: a suspicion', [['table_changed', 'look', false, 'diag table_changed always']], $see($b, $ini)['disk1']);
        same('hippo file cases: … not mounted with it: red, and nothing is written back', [['table_changed', 'bad', true, 'format diag_too ask']], $see($b, $shut)['disk1']);
    } finally {
        $b->close();
    }

    // the table was gone before he ever saw the disk
    $b = new HippoBench(hardeningTmp('hippo-filecases3'));
    try {
        $ini = hippoBenchServer($b);
        $b->ini($ini);
        $b->write('sdc', 0, str_repeat("\0", 32768));
        $b->exam();
        $c = array_values(array_filter($all($b, $ini, $now)['disk1'], fn (array $c): bool => $c['sit'] === 'table_lost'))[0] ?? [];
        same('hippo file cases: gone before he ever saw it: he has no copy, and says so — red, where the partition began and how long it was', ['bad', false, 'stay format diag_too copy ask', 64 * 512, HIPPO_T_SIZE - 64 * 512],
            [$c['level'] ?? null, !empty($c['p']['after']), $keys($c), $c['p']['at'] ?? null, $c['p']['bytes'] ?? null]);
        $page = array_column(hippoFilePage(hippoFile(), hippoFileNow(hippoFile(), $ini, $now, "{$b->tmp}/lab/block"), [], [])['disks'], null, 'name')['disk1'];
        same('hippo file cases: … the page too, and it promises no way back', [['at' => 64 * 512, 'bytes' => HIPPO_T_SIZE - 64 * 512], false], [$page['lost'], $page['way']['table']]);
    } finally {
        $b->close();
    }

    // an encrypted disk's header
    $u = '12345678-1234-1234-1234-123456789abc';
    $b = new HippoBench(hardeningTmp('hippo-filecases4'));
    try {
        $ini = hippoBenchServer($b, ['disk1' => ['fsType' => 'luks:xfs']]);
        $b->ini($ini);
        $dm = "{$b->tmp}/lab/block/md1p1/holders/dm-0/dm";
        @mkdir($dm, 0700, true);
        file_put_contents("$dm/uuid", 'CRYPT-LUKS2-' . str_replace('-', '', $u) . "-md1p1\n");
        $zero = str_repeat("\0", 40960);
        $b->write('md1p1', 0, hippoMakeLuks2($u));
        $b->exam();
        same('hippo file cases: an encrypted disk, all well', [], $see($b, $ini)['disk1']);
        $b->write('md1p1', 0, $zero);
        $b->exam();
        same('hippo file cases: its header is broken and none is kept: red all the same, and no way back', [['head_lost', 'bad', false, 'stay format diag_too copy ask']], $see($b, $ini)['disk1']);
        $b->write('md1p1', 0, hippoMakeLuks2($u));
        hippoSetHeads(true);
        $b->exam();
        $b->write('md1p1', 0, $zero);
        $b->exam();
        $b->write('md1p1', 0, substr_replace(hippoMakeLuks2($u), str_repeat("\0", 4096), 0, 4096));
        $b->exam();
        $x = $all($b, $ini, $now)['disk1'];
        same('hippo file cases: … one of its two copies is broken: no alarm, the good one onto another computer and a copy of what matters', [[['head_half', 'look', false, 'head_calm copy']], true], [$see($b, $ini)['disk1'], $x[0]['board']['calm'] ?? null]);
        $b->write('md1p1', 0, $zero);
        $b->exam();
        same('hippo file cases: … a good one is kept: header and sheet at once, then copy, only then write back', [['head_gone', 'bad', false, 'stay format head diag_too copy back always']], $see($b, $ini)['disk1']);
        $shut = array_replace_recursive($ini, ['disk1' => ['fsStatus' => 'Unmountable: Wrong encryption key']]);
        rename("$dm/uuid", "{$b->tmp}/open");
        same('hippo file cases: … closed: it says so once, whatever Unraid calls it', [['head_gone', 'bad', true, 'format head diag_too always']], $see($b, $shut)['disk1']);
        same('hippo file cases: … no second board that calls the key wrong', [], array_values(array_intersect(array_column($all($b, $shut, $now + 60)['disk1'], 'sit'), HIPPO_SHUT)));
        // the table too: one board, the header a sentence in it
        $b->write('sdc', 0, str_repeat("\0", 32768));
        $b->kernel('sdc', []);
        $x = $all($b, $shut, $now)['disk1'];
        same('hippo file cases: … the table is gone as well: one board, the header a sentence there', [['table_gone'], 'gone'], [array_values(array_intersect(array_column($x, 'sit'), HIPPO_FILE_CASES)), $x[0]['p']['head'] ?? null]);
    } finally {
        $b->close();
    }

    // `wipefs` on an encrypted disk: a few bytes at the beginning of a header that is whole behind them — the way back is the mark's, whether a header is kept or not
    foreach (['LUKS1' => hippoMakeLuks1($u), 'LUKS2' => hippoMakeLuks2($u)] as $v => $luks) {
        foreach ([false, true] as $keep) {
            $b = new HippoBench(hardeningTmp('hippo-filecases6'));
            try {
                $on = "$v, " . ($keep ? 'its header kept' : 'none kept');
                $ini = hippoBenchServer($b, ['disk1' => ['fsType' => 'luks:xfs']]);
                $b->ini($ini);
                $dm = "{$b->tmp}/lab/block/md1p1/holders/dm-0/dm";
                @mkdir($dm, 0700, true);
                file_put_contents("$dm/uuid", "CRYPT-$v-" . str_replace('-', '', $u) . "-md1p1\n");
                hippoSetHeads($keep);
                $b->write('md1p1', 0, $luks);
                $b->exam();
                $id = 'MODEL_SERIAL-disk1';
                $file = fn (): string => (string) @file_get_contents(hippoHeadFile($id));
                $good = $file();
                $zero = fn (string $x, int ...$at): string => array_reduce($at, fn (string $x, int $o): string => substr_replace($x, str_repeat("\0", 6), $o, 6), $x);
                $b->write('md1p1', 0, $bare = $v === 'LUKS1' ? $zero($luks, 0) : $zero($luks, 0, 16384));
                $b->exam();
                $gone = [['mark_gone', 'bad', false, 'stay format sheet diag_too copy back always']];
                same("hippo file cases: $on: only its mark gone: the mark's case, with the sheet — not «the header is broken»", [$gone, null, 1, $good, $keep], [$see($b, $ini)['disk1'], $b->entry($id)['torn'], count(hippoSheetMarks($b->entry($id))), $file(), $good !== '']);
                $b->exam();
                same("hippo file cases: $on: … after the next examination too", $gone, $see($b, $ini)['disk1']);
                $shut = array_replace_recursive($ini, ['disk1' => ['fsStatus' => 'Unmountable: Volume not encrypted']]);
                rename("$dm/uuid", "{$b->tmp}/open");
                $GLOBALS['hippoBoot'] = 'boot-2';
                $b->ini($shut);
                $b->exam();
                same("hippo file cases: $on: … the server started since, the disk stays shut: the same way back", [['mark_gone', 'bad', true, 'format sheet diag_too always']], $see($b, $shut)['disk1']);
                rename("{$b->tmp}/open", "$dm/uuid");
                $b->ini($ini);
                if ($v === 'LUKS2') {
                    foreach ([0, 16384] as $at) {
                        $b->write('md1p1', 0, $zero($luks, $at));
                        $b->exam();
                        same("hippo file cases: $on: only the one of the two marks at $at gone: the disk still opens by the other copy, no alarm", [['head_half', 'look', false, $keep ? 'head_calm copy' : 'copy']], $see($b, $ini)['disk1']);
                    }
                }
                // more than the mark
                $worse = $v === 'LUKS1' ? substr_replace($bare, str_repeat("\0", 586), 6, 586) : substr_replace(substr_replace($bare, 'x', 5000, 1), 'x', 16384 + 5000, 1);
                $b->write('md1p1', 0, $worse);
                $b->exam();
                same("hippo file cases: $on: the mark gone and the header behind it broken: broken", [$keep ? ['head_gone', 'bad', false, 'stay format head diag_too copy back always'] : ['head_lost', 'bad', false, 'stay format diag_too copy ask']], $see($b, $ini)['disk1']);
                $b->write('md1p1', 0, $bare);
                $b->write('md1p1', 0, 'XFSB');
                $b->exam();
                same("hippo file cases: $on: something else stands where the mark was, the disk still open: the header's case, and no block would write there", [$keep ? 'head_gone' : 'head_lost', []], [$see($b, $ini)['disk1'][0][0] ?? null,
                    array_filter(array_diff_key(hippoSheetOf($b->entry($id), 'disk1', hippoFileDisks($ini)['disk1']), ['no' => 1]))]);
                // only what the sheet's block would give back counts as «only the mark»
                $b->marks['md1p1'] = [];
                $b->write('md1p1', 0, "\1");
                $b->exam();
                same("hippo file cases: $on: a byte that has no name where the mark was: the block writes on zeros only, so it is the header's case", $keep ? 'head_gone' : 'head_lost', $see($b, $ini)['disk1'][0][0] ?? null);
                if ($v === 'LUKS2') {
                    $b->write('md1p1', 0, $bare);
                    $b->write('md1p1', 126976, "\x0c\xb1\xba\0\0\0\0\0");
                    $b->marks['md1p1'] = [[126976, 8, '7777777777777777777']];
                    $b->exam();
                    same("hippo file cases: $on: the mark gone and another name further in: no block would write there, so it is the header's case", $keep ? 'head_gone' : 'head_lost', $see($b, $ini)['disk1'][0][0] ?? null);
                    $b->marks['md1p1'] = [];
                }
                if (!$keep) {
                    rename("$dm/uuid", "{$b->tmp}/open");
                    $strange = $v === 'LUKS1' ? hippoMakeLuks1('ffffffff-1234-1234-1234-123456789abc') : hippoMakeLuks2('ffffffff-1234-1234-1234-123456789abc');
                    $b->write('md1p1', 0, $v === 'LUKS1' ? $zero($strange, 0) : $zero($strange, 0, 16384));
                    $b->exam();
                    same("hippo file cases: $on: the header behind the missing mark is another disk's: not «only the mark»", 'head_lost', $see($b, $ini)['disk1'][0][0] ?? null);
                    rename("{$b->tmp}/open", "$dm/uuid");
                }
                if ($v === 'LUKS1') {
                    // no checksum covers its header: what no new password changes (here the main key's checksum) tells a broken one from a changed one, if one is kept
                    foreach ([120 => $keep ? 'head_gone' : 'mark_gone', 217 => 'mark_gone'] as $at => $is) {
                        $b->write('md1p1', 0, substr_replace($bare, 'x', $at, 1));
                        $b->exam();
                        same("hippo file cases: $on: the mark gone and byte $at of the header another: $is", [$is, $good], [$see($b, $ini)['disk1'][0][0] ?? null, $file()]);
                    }
                    $b->write('md1p1', 0, $luks);
                    $b->exam();
                    same("hippo file cases: $on: … the sum that says so stands in no entry", false, str_contains((string) json_encode($b->entry($id)), '"mk"'));
                    $f = (string) @file_get_contents(hippoFilePath());
                    @unlink(hippoFilePath());
                    same("hippo file cases: $on: … nor in one made out of the flash and the folder", [$keep, false], [isset(hippoFile()['disks'][$id]['head']['core']), str_contains((string) json_encode(hippoFile()), '"mk"')]);
                    file_put_contents(hippoFilePath(), $f);
                }
                if ($keep && $v === 'LUKS2') {
                    $slot = substr_replace($bare, str_repeat("\0", 8192), 40000, 8192);
                    $b->write('md1p1', 0, $slot);
                    $b->exam();
                    same("hippo file cases: $on: the mark gone and a key slot behind it, as the kept one shows: the header's case", 'head_gone', $see($b, $ini)['disk1'][0][0] ?? null);
                }
                $b->write('md1p1', 0, $luks);
                $b->exam();
                same("hippo file cases: $on: all of it back: nothing to say, the kept one as it was", [[], $good], [$see($b, $ini)['disk1'], $file()]);
            } finally {
                $b->close();
            }
        }
    }
    $b = new HippoBench(hardeningTmp('hippo-filecases5'));
    try {
        $ini = hippoBenchServer($b, ['disk1' => ['fsType' => 'luks:xfs']]);
        $b->ini($ini);
        $dm = "{$b->tmp}/lab/block/md1p1/holders/dm-0/dm";
        @mkdir($dm, 0700, true);
        file_put_contents("$dm/uuid", 'CRYPT-LUKS2-' . str_replace('-', '', $u) . "-md1p1\n");
        $b->write('md1p1', 0, hippoMakeLuks2($u));
        hippoSetHeads(true);
        $b->exam();
        $b->write('md1p1', 0, hippoMakeLuks2('ffffffff-1234-1234-1234-123456789abc'));
        $b->exam();
        same('hippo file cases: a whole header, but another one, while the disk is open with the old: red, and never written over', [['head_other', 'bad', false, 'stay format head_only diag_too copy ask']], $see($b, $ini)['disk1']);
        @unlink("$dm/uuid");
        same('hippo file cases: … closed: perhaps the user\'s own doing: a suspicion', [['head_other', 'look', true, 'format head_only diag_too ask']], $see($b, $ini)['disk1']);
    } finally {
        $b->close();
    }

    // one advice a disk
    $case = fn (string $sit, string $name, string $pool, string $level = 'bad'): array => ['sit' => $sit, 'level' => $level, 'p' => ['name' => $name, 'pool' => $pool], 'board' => ['calm' => $level !== 'bad', 'parts' => []]];
    $one = fn (array ...$c): array => array_map(fn (array $c): array => [$c['sit'], $c['level'], $c['p']['cause'] ?? null, $c['p']['shut'] ?? null], hippoOneAdvice($c));
    same('hippo file cases: a pool goes on without this one: its own board says what to do, the cause is a sentence there', [['last', 'bad', 'table', null]], $one($case('table_gone', 'tank2', 'tank'), $case('last', 'tank2', 'tank')));
    same('hippo file cases: … another disk of it is missing: both stand', [['table_gone', 'bad', null, null], ['last', 'bad', null, null]], $one($case('table_gone', 'tank2', 'tank'), $case('last', 'tank', 'tank')));
    same('hippo file cases: … the whole pool is away because of it: a sentence with the cause, as red as it was', [['table_changed', 'bad', null, true]], $one($case('table_changed', 'tank', 'tank', 'look'), $case('gone', 'tank', 'tank')));
    same('hippo file cases: … one of the header\'s two copies broken is no cause: the advice for what is really wrong stands alone, the disk record says the rest', [[['locked', 'look', null, null]], [['last', 'bad', null, null]], [['head_half', 'look', null, null], ['crc', 'look', null, null]]],
        [$one($case('head_half', 'disk1', 'disk1', 'look'), $case('locked', 'disk1', 'disk1', 'look')), $one($case('last', 'tank2', 'tank'), $case('head_half', 'tank2', 'tank', 'look')), $one($case('head_half', 'disk1', 'disk1', 'look'), $case('crc', 'disk1', 'disk1', 'look'))]);
    same('hippo file cases: … what has nothing to do with it stays', [['table_gone', 'bad', null, null], ['crc', 'look', null, null]], $one($case('table_gone', 'disk1', 'disk1'), $case('crc', 'disk1', 'disk1', 'look')));

    foreach (['en', 'de', 'it', 'fr', 'es'] as $c) {
        $l = langFile(OFFICE_WEB . "/desks/hippocrash/lang/$c.json");
        $want = ['why.table_gone_array', 'why.selftest', 'why.shut', 'why.partition', ...array_map(fn ($k) => "why.and_head_$k", ['gone', 'lost', 'other']), ...array_map(fn ($k) => "why.cause_$k", ['table', 'mark', 'head'])];
        foreach (HIPPO_FILE_CASES as $sit) {
            $want = [...$want, "case.$sit", "why.$sit", ...(str_ends_with($sit, '_changed') || in_array($sit, ['head_half', 'table_lag', 'table_asked', 'table_less'], true) ? [] : ["why.{$sit}_after"])];
        }
        same("hippo file cases: every one has its title and its reason ($c)", [], array_values(array_filter($want, fn ($k) => !isset($l[$k]))));
        // what the lab saw on one version is no promise for this server, and the lab is nothing the user has to know of
        check("hippo file cases: an array disk's reason promises nothing about a restart ($c)",
            preg_match('/can\'t promise|nicht versprechen|non posso promettere|ne peux pas promettre|no puedo prometer/u', $l['why.table_gone_array']) === 1);
    }
}

/** SMART in words anybody understands: every value as it was read, what is left of an SSD, what was written — and nothing made up */
function testHippoSmartView(): void
{
    $b = new HippoBench(hardeningTmp('hippo-smartview'));
    try {
        $line = fn (int $id, string $name, int $value, string $raw): string => sprintf("%3d %-23s 0x0032   %03d   %03d   000    Old_age   Always       -       %s\n", $id, $name, $value, $value, $raw);
        $head = "=== START OF READ SMART DATA SECTION ===\nID# ATTRIBUTE_NAME          FLAG     VALUE WORST THRESH TYPE      UPDATED  WHEN_FAILED RAW_VALUE\n";
        $nvme = "=== START OF SMART DATA SECTION ===\nSMART/Health Information (NVMe Log 0x02)\nCritical Warning:                   0x00\nTemperature:                        41 Celsius\nAvailable Spare:                    100%\nPercentage Used:                    7%\n"
              . "Data Units Written:                 2,000,000 [1.02 TB]\nPower On Hours:                     1,234\nMedia and Data Integrity Errors:    0\n";
        $ini = hippoBenchServer($b, ['parity' => ['spundown' => '1', 'temp' => '*'], 'disk1' => ['temp' => '36'], 'tank' => ['rotational' => '0', 'temp' => '40'], 'tank2' => ['transport' => 'usb', 'rotational' => '0']]);
        $ini['fast'] = ['name' => 'fast', 'device' => 'nvme0n1', 'id' => 'NV_1', 'idSb' => 'NV_1', 'deviceSb' => 'nvme0n1p1', 'transport' => 'nvme', 'fsType' => 'xfs', 'fsStatus' => 'Mounted', 'uuid' => ''] + $ini['tank'];
        $b->kernel('nvme0n1', [[1, 1048576, 1000]]);
        $s = "{$b->tmp}/lab/smart";
        file_put_contents("$s/disk1", $head . $line(5, 'Reallocated_Sector_Ct', 100, '0') . $line(9, 'Power_On_Hours', 60, '35040') . $line(194, 'Temperature_Celsius', 114, '36 (Min/Max 20/50)') . $line(197, 'Current_Pending_Sector', 100, '0') . $line(199, 'UDMA_CRC_Error_Count', 200, '2'));
        file_put_contents("$s/tank", $head . $line(9, 'Power_On_Hours', 99, '100') . $line(231, 'SSD_Life_Left', 93, '93') . $line(241, 'Total_LBAs_Written', 99, '2000000000'));
        file_put_contents("$s/tank2", "smartctl 7.4\n/dev/sdi: Unknown USB bridge [0x1234:0x5678]\nPlease specify device type with the -d option.\n");
        file_put_contents("$s/fast", $nvme);
        file_put_contents("{$b->tmp}/dynamix.cfg", "[display]\nhot=\"44\"\nmax=\"54\"\nhotssd=\"61\"\nmaxssd=\"71\"\n");
        file_put_contents("{$b->tmp}/config/smart-one.cfg", "[\"MODEL_SERIAL-disk1\"]\nhotTemp=\"47\"\n");
        $now = time();
        $b->lab->look($ini, $now, watchDisksPool('ok'));
        $f = $b->lab->facts;
        $f['paths'] = $b->paths();
        $v = array_column(hippoSmartView($f, array_values($b->lab->before), $b->paths()), null, 'name');
        same('hippo smart: what each of them is', ['parity' => 'hdd', 'disk1' => 'hdd', 'tank' => 'ssd', 'tank2' => 'usb', 'fast' => 'nvme'], array_map(fn (array $x): string => $x['kind'], $v));
        same('hippo smart: how long it ran, what is left, what was written', [[35040, null, null], [100, 93, 1024000000000], [1234, 93, 1024000000000]], array_map(fn (string $n): array => [$v[$n]['hours'], $v[$n]['left'], $v[$n]['written']], ['disk1', 'tank', 'fast']));
        same('hippo smart: its model and its serial apart; the temperature limits as Unraid has them, a disk\'s own first', [['MODEL', 'SERIAL-disk1'], [36, 47, 54], [40, 61, 71]],
            [[$v['disk1']['model'], $v['disk1']['serial']], [$v['disk1']['temp'], $v['disk1']['hot'], $v['disk1']['max']], [$v['tank']['temp'], $v['tank']['hot'], $v['tank']['max']]]);
        same('hippo smart: no reading there; a USB enclosure that reports none: said, each for itself — and no value', [['unread', [], null], ['none', [], null]], [[$v['parity']['why'], $v['parity']['rows'], $v['parity']['hours']], [$v['tank2']['why'], $v['tank2']['rows'], $v['tank2']['hours']]]);
        same('hippo smart: every value for whoever wants them all, as smartctl wrote them', [5, [199, 'UDMA_CRC_Error_Count', '2', 200, 200, 0], ['', 'Percentage Used', '7%']], [count($v['disk1']['rows']), end($v['disk1']['rows']), $v['fast']['rows'][3] ?? null]);
        same('hippo smart: a count that stands since he looks: no growth', [['199', 2, 0]], array_values(array_filter(array_map(fn (array $c): array => [$c['a'], $c['n'], $c['grew']], $v['disk1']['counts']), fn ($c) => $c[1] > 0)));
        file_put_contents("$s/disk1", str_replace($line(199, 'UDMA_CRC_Error_Count', 200, '2'), $line(199, 'UDMA_CRC_Error_Count', 200, '9'), (string) file_get_contents("$s/disk1")));
        $b->lab->look($ini, $now + 900, watchDisksPool('ok'));
        $v = array_column(hippoSmartView($b->lab->facts, array_values($b->lab->before), $b->paths()), null, 'name');
        same('hippo smart: … grown: by how much, and the disk is marked as his judgement has it', [7, 'look'], [max(array_column($v['disk1']['counts'], 'grew')), $v['disk1']['level']]);
        // his own reading is newer than Unraid's: that one; older: Unraid's
        $own = hippoSmartOwn('MODEL_SERIAL-disk1');
        @mkdir(dirname($own), 0700, true);
        file_put_contents($own, $head . $line(9, 'Power_On_Hours', 60, '35100'));
        touch("$s/disk1", $now - 500);
        touch($own, $now);
        clearstatcache();
        $new = hippoHours($b->paths(), 'disk1', 'MODEL_SERIAL-disk1');
        touch($own, $now - 900);
        clearstatcache();
        // attribute 230 has the name of what is left on many an SSD of WD and SanDisk, and stands at 1 when it is new
        file_put_contents("$s/tank", $head . $line(9, 'Power_On_Hours', 99, '100') . $line(230, 'Media_Wearout_Indicator', 1, '0x0012001a0012'));
        file_put_contents("{$b->tmp}/config/smart-one.cfg", "[\"NV_1\"]\nhotTemp=\"66\"\nmaxTemp=\"77\"\n");
        $w = array_column(hippoSmartView($b->lab->facts, array_values($b->lab->before), $b->paths()), null, 'name');
        same('hippo smart: Media_Wearout_Indicator as attribute 230: no «1 % left»', null, $w['tank']['left']);
        same('hippo smart: an NVMe goes by its own limits in Unraid: none is named before an examination asked it; with one the user set: that', [[null, null], [66, 77]], [[$v['fast']['hot'], $v['fast']['max']], [$w['fast']['hot'], $w['fast']['max']]]);
        hippoTestsChange(fn (array $t): array => ['NV_1' => hippoTestSeen([], hippoTestRead(['nvme_composite_temperature_threshold' => ['warning' => 84, 'critical' => 88]]), null, $now)] + $t);
        $limits = function () use ($b): array { $x = array_column(hippoSmartView($b->lab->facts, array_values($b->lab->before), $b->paths()), null, 'name')['fast']; return [$x['hot'], $x['max']]; };
        $both = $limits();
        unlink("{$b->tmp}/config/smart-one.cfg");
        clearstatcache();
        same('hippo smart: … it was asked: its own word, as Unraid warns by it — the user\'s limit still comes first', [[66, 77], [84, 88]], [$both, $limits()]);
        same('hippo smart: the newer reading counts, his own or Unraid\'s', [35100, 35040], [$new, hippoHours($b->paths(), 'disk1', 'MODEL_SERIAL-disk1')]);
        same('hippo smart: hours nobody could believe are none', null, (function () use ($b, $s, $head, $line): ?int { file_put_contents("$s/parity", $head . $line(9, 'Power_On_Hours', 1, '99999999')); return hippoHours($b->paths(), 'parity', 'x'); })());
    } finally {
        $b->close();
    }
}

/** Disks without a place (Unraid's «Unassigned Devices»): their values and self-tests, nothing else — and never another disk's under a name that was given anew */
function testHippoFree(): void
{
    $b = new HippoBench(hardeningTmp('hippo-free'));
    try {
        $dev = fn (string $name, string $id, string $sd, array $more = []): array => $more + ['name' => $name, 'id' => $id, 'device' => $sd, 'transport' => 'ata', 'sectors' => '31251759104', 'sector_size' => '512', 'rotational' => '1', 'removable' => '0', 'spundown' => '0', 'temp' => '35'];
        // plugged in: Unraid's list, the kernel's device and the names udev gives it
        $devs = fn (array ...$d) => file_put_contents("{$b->tmp}/lab/devs.ini", diskstateIniText(array_column($d, null, 'name')));
        $plug = function (array $d) use ($b): void {
            $b->kernel($d['device'], []);
            foreach (glob("{$b->tmp}/byid/*") ?: [] as $l) {
                basename((string) readlink($l)) === $d['device'] && unlink($l);
            }
            @unlink($l = "{$b->tmp}/byid/{$d['transport']}-{$d['id']}");
            symlink("../../{$d['device']}", $l);
        };
        $text = function (array $raw) use ($b): string {
            $b->lab->smart('scratch', $raw);
            $t = "=== START OF READ SMART DATA SECTION ===\n" . file_get_contents("{$b->tmp}/lab/smart/scratch");
            unlink("{$b->tmp}/lab/smart/scratch");
            return $t;
        };
        $own = function (string $id, int $hours, int $crc, int $at) use ($text): void {
            @mkdir(dirname(hippoSmartOwn($id)), 0700, true);
            file_put_contents(hippoSmartOwn($id), $text([9 => $hours, 197 => 0, 199 => $crc]));
            touch(hippoSmartOwn($id), $at);
            clearstatcache();
        };
        $now = time() - 40 * 86400;
        $ini = hippoBenchServer($b);
        $see = function (int $t) use ($b, &$ini): array {
            $all = $b->lab->look($ini, $t, watchDisksPool('ok'));
            return [array_column(hippoSmartView($b->lab->facts, array_values($b->lab->before), $b->paths()), null, 'name'), $all];
        };
        [$a, $stick] = [$dev('dev1', 'NEW_A', 'sdx'), $dev('dev2', 'STICK_B', 'sdy', ['transport' => 'usb', 'removable' => '1', 'sectors' => '1000', 'temp' => '*'])];
        array_map($plug, [$a, $stick]);
        $devs($a, $stick, $dev('dev3', 'MOVED_C', $ini['disk1']['device']), $dev('dev4', '', 'sdq'), $dev('disk1', 'NEW_C', 'sdr'));
        same('hippo free: those with a serial, without the ones that have a place — by their device or by name; how big: from their sectors', [['dev1', 'NEW_A', 16000900661248, true], ['dev2', 'STICK_B', 512000, true]],
            array_map(fn (array $d): array => [$d['name'], $d['id'], $d['bytes'], $d['sure']], array_values(hippoFreeDisks($b->paths(), $ini))));
        same('hippo free: without Unraid\'s list, or with an older Unraid that has none: no such disk', [[], []], [hippoFreeDisks(['devs_ini' => "{$b->tmp}/none"], $ini), hippoFreeDisks([], $ini)]);

        // Unraid's reading bears only the name: never taken, however new it is
        $b->lab->smart('dev1', [9 => 9999, 197 => 3, 199 => 200]);
        [$v, $all] = $see($now);
        same('hippo free: Unraid\'s reading under this name may be another disk\'s: none yet', ['unread', [], null, ''], [$v['dev1']['why'], $v['dev1']['counts'], $v['dev1']['hours'], $v['dev1']['level']]);
        same('hippo free: no patient, and nothing about it in the disk file', [false, false], [isset($all['dev1']), in_array('dev1', array_column(hippoFilePage(hippoFile(), hippoFileNow(hippoFile(), $ini, $now), [], [], $ini)['disks'], 'name'), true)]);
        $own('NEW_A', 62, 2, $now + 600);
        [$v] = $see($now + 900);
        same('hippo free: read by himself: its values, its kind, its size, Unraid\'s limits — and no size of a replacement', ['free', 'hdd', 16000900661248, 62, 45, null, '', null], [$v['dev1']['place'], $v['dev1']['kind'], $v['dev1']['size'], $v['dev1']['hours'], $v['dev1']['hot'], $v['dev1']['need'], $v['dev1']['level'], $v['dev1']['why']]);
        same('hippo free: a stick is one', 'stick', $v['dev2']['kind']);
        $own('NEW_A', 63, 9, $now + 2 * 86400);
        [$v, $all] = $see($now + 2 * 86400 + 60);
        same('hippo free: a counter that grows is marked as on any other disk', ['look', 7], [$v['dev1']['level'], max(array_column($v['dev1']['counts'], 'grew'))]);
        same('hippo free: … and no patient of his changes for it', [], array_keys(array_filter($all, fn (array $p): bool => $p['verdict'] === 'look')));
        file_put_contents(hippoSmartOwn('NEW_A'), "=== START OF READ SMART DATA SECTION ===\nID# ATTRIBUTE_NAME          FLAG     VALUE WORST THRESH TYPE      UPDATED  WHEN_FAILED RAW_VALUE\n  5 Reallocated_Sector_Ct   0x0033   001   001   010    Pre-fail  Always   FAILING_NOW 9000\n");
        touch(hippoSmartOwn('NEW_A'), $now + 2 * 86400 + 90);
        clearstatcache();
        [$v] = $see($now + 2 * 86400 + 120);
        same('hippo free: it warns by itself: which value says so goes to the page, for no case does', ['look', ['Reallocated_Sector_Ct'], 0], [$v['dev1']['level'], $v['dev1']['failing'], $v['dev1']['errors']]);

        // two USB disks in turn under one name, and back again
        $d = $dev('dev1', 'NEW_D', 'sdx');
        $plug($d);
        $devs($d);
        [$v] = $see($now + 3 * 86400);
        same('hippo free: another disk under the same name: not the values of the one before', ['NEW_D', 'unread', '', []], [$v['dev1']['id'], $v['dev1']['why'], $v['dev1']['level'], $v['dev1']['counts']]);
        $own('NEW_D', 5, 400, $now + 3 * 86400 + 600);
        [$v] = $see($now + 3 * 86400 + 900);
        same('hippo free: … its own first reading: no growth from the other one\'s to it', [5, 0, ''], [$v['dev1']['hours'], max(array_column($v['dev1']['counts'], 'grew')), $v['dev1']['level']]);
        $own('NEW_A', 64, 9, $now + 2 * 86400 + 200);
        $plug($a);
        $devs($a);
        [$v] = $see($now + 3 * 86400 + 1200);
        same('hippo free: … and the first one back: its own again, nothing of the other\'s 400', [64, 7], [$v['dev1']['hours'], max(array_column($v['dev1']['counts'], 'grew'))]);
        // it gets a place: what he knows of it goes with it
        $devs();
        $ini['disk2'] = ['name' => 'disk2', 'id' => 'NEW_D', 'idSb' => 'NEW_D', 'device' => 'sdx'] + $ini['disk1'];
        $b->lab->smart('disk2', [9 => 6, 197 => 0, 199 => 401]);
        [$v] = $see($now + 4 * 86400 + 60);
        same('hippo free: it moves into the array: listed there, and what grew since goes with it', [false, 'data', 1], [isset($v['dev1']), $v['disk2']['place'], max(array_column($v['disk2']['counts'], 'grew'))]);

        // which disk it is he must be sure of
        $ini = hippoBenchServer($b);
        $b->ini($ini);
        [$one, $two] = [$dev('dev1', 'DOCK_0123456789', 'sdx', ['transport' => 'usb']), $dev('dev2', 'DOCK_0123456789', 'sdy', ['transport' => 'usb'])];
        array_map($plug, [$one, $two]);
        $own('DOCK_0123456789', 70, 1, $now);
        $devs($one, $two, $dev('dev5', diskstateId($ini['disk1']), 'sdw'));
        [$v] = $see($now + 5 * 86400);
        same('hippo free: two in a dock with one serial, and one with the serial of an array disk: listed, but no value of one is shown as the other\'s', array_fill(0, 3, ['unsure', [], null, '']),
            array_map(fn (string $n): array => [$v[$n]['why'], $v[$n]['counts'], $v[$n]['hours'], $v[$n]['level']], ['dev1', 'dev2', 'dev5']));
        same('hippo free: … and none of them can be asked', [], array_intersect(['dev1', 'dev2', 'dev5'], array_keys(hippoAskable($b->paths()))));
        $devs($a);
        $plug($dev('dev1', 'OTHER_Z', 'sdx'));
        same('hippo free: pulled out, another one plugged in under its letter, and Unraid\'s list is older than that: left alone', [false, false], [hippoFreeDisks($b->paths(), $ini)['dev1']['sure'], isset(hippoAskable($b->paths())['dev1'])]);

        // read fresh and tested on a click, read in an examination
        $a['spundown'] = '1';
        $plug($a);
        $devs($a);
        @unlink(hippoSmartOwn('NEW_A'));
        $said = $text([9 => 64, 197 => 0, 199 => 9]);
        $can = ['ata_smart_data' => ['self_test' => ['status' => ['value' => 0], 'polling_minutes' => ['short' => 2, 'extended' => 900]], 'capabilities' => ['self_tests_supported' => true]]];
        $b->say['sdx'] = ['values' => [0, $said], 'calm' => [0, $said], 'about' => [0, (string) json_encode($can)]];
        $of = fn (string $sd = 'sdx'): array => array_values(array_filter($b->asked, fn (string $q): bool => str_ends_with($q, " $sd")));
        $did = null;
        $begin = function (array $args) use (&$did): void { $did = $args; };
        hippoExamine(true, 'dev1', $begin);
        same('hippo free: «read fresh» is taken, with its serial', ['wake', 'read', 'dev1', 'NEW_A'], $did);
        $b->exam(['wake', 'read', 'dev1', 'NEW_OTHER']);
        same('hippo free: … and does nothing when Unraid gave the name to another one since', [], $b->asked);
        $b->exam($did);
        same('hippo free: … it alone is asked, for its values and for what it knows of self-tests: no examination comes by it', [['values sdx', 'about sdx'], true, 900], [$b->asked, is_file(hippoSmartOwn('NEW_A')), hippoTests()['NEW_A']['long'] ?? null]);
        $b->exam();
        same('hippo free: an examination on schedule lets it sleep, and makes no fuss about it', [[], false], [$of(), in_array('dev1', hippoFile()['last']['slept'], true)]);
        $b->exam(['wake']);
        same('hippo free: … one that may wake reads its values, never its table or a header', [['values sdx', 'about sdx'], null], [$of(), $b->entry('NEW_A')]);
        $a['spundown'] = '0';
        $devs($a, $stick);
        $plug($stick);
        $b->say['sdy'] = array_fill_keys(['values', 'calm'], [1, "smartctl 7.5\n\n/dev/sdy: Unknown USB bridge [0x04e8:0x6300 (0x1100)]\nPlease specify device type with the -d option.\n"]) + ['about' => [1, '{"smartctl":{"exit_status":1}}']];
        $b->exam();
        same('hippo free: … awake it is asked by the question that wakes none', ['calm sdx', 'about sdx'], $of());
        [$v] = $see(time());
        same('hippo free: a stick that passes nothing on: it has none, not «none yet» — and it doesn\'t say whether it knows a self-test', ['none', true, null], [$v['dev2']['why'], hippoTestPage(hippoTests()['STICK_B'], false, null)['asked'], hippoTests()['STICK_B']['can']]);
        $b->say['sdy']['calm'] = [2, "smartctl 7.5\n\nSmartctl open device: /dev/sdy failed: No such device\n"];
        unlink(hippoSmartOwn('STICK_B'));
        $b->exam();
        same('hippo free: … one that didn\'t answer says nothing about that', false, is_file(hippoSmartOwn('STICK_B')));

        hippoTestAsk('start', 'dev1', 'long', $begin);
        same('hippo free: a self-test begins on it, with its serial …', ['start', 'dev1', 'long', 'NEW_A'], $did);
        hippoTestAsk('stop', 'dev1', '', $begin);
        same('hippo free: … and is stopped so', ['stop', 'dev1', '', 'NEW_A'], $did);
        $no = function (callable $f): string { try { $f(); return ''; } catch (Problem $e) { return $e->getMessage(); } };
        same('hippo free: none on a disk that isn\'t there', 'not_there', $no(fn () => hippoTestAsk('start', 'dev9', 'short', $begin)));
        $b->asked = [];
        same('hippo free: … nor on another one that has the name since the click', [1, []], [hippoTestJob(['start', 'dev1', 'long', 'NEW_OTHER'], $b->paths()), $b->asked]);
        $b->lab->smart('dev1', [9 => 9999]);
        $b->say['sdx']['about'] = [0, (string) json_encode($can + ['ata_smart_self_test_log' => ['standard' => ['table' => [['type' => ['value' => 1], 'status' => ['value' => 0], 'lifetime_hours' => 60]]]]])];
        hippoTestJob(['start', 'dev1', 'long', 'NEW_A'], $b->paths());
        same('hippo free: it runs; the one before was 4 hours of its own running ago, not of the disk\'s that Unraid read under this name', ['long', 4], [hippoTests()['NEW_A']['run']['kind'] ?? null, hippoTests()['NEW_A']['last']['ago'] ?? null]);
        // pulled out while it runs
        file_put_contents("{$b->tmp}/lab/disks.ini", '');
        $devs();
        hippoTestJob(['look'], $b->paths(), time() + 600);
        same('hippo free: … a look at a server whose lists can\'t be read ends nothing', true, !empty(hippoTests()['NEW_A']['run']));
        $b->ini($ini);
        $b->asked = [];
        hippoTestJob(['look'], $b->paths(), time() + 600);
        same('hippo free: … pulled out while it runs: nobody follows it any more, and nothing is asked every minute', [null, true, false, []], [hippoTests()['NEW_A']['run'], hippoTests()['NEW_A']['open'] ?? null, is_file(hippoTesting()), $b->asked]);
        $devs($a);
        same('hippo free: a button counts for the disk the page showed, not for another one under its name', ['dev1', 'not_there'], [hippoMeant(['disk' => 'dev1', 'id' => 'NEW_A']), $no(fn () => hippoMeant(['disk' => 'dev1', 'id' => 'NEW_D']))]);
        same('hippo free: «That was me» and the header are for disks in the file only', 'not_there', $no(fn () => hippoMine('dev1')));
    } finally {
        array_map(fn (string $id) => @unlink(hippoSmartOwn($id)), ['NEW_A', 'NEW_D', 'STICK_B', 'DOCK_0123456789']);
        $b->close();
    }
}

/** How big a replacement has to be: Unraid's rules, in bytes — and «I do not know» where one of the disks can't be measured */
function testHippoNeed(): void
{
    $d = fn (string $type, string $dev = 'sdx'): array => ['type' => $type, 'device' => $dev, 'id' => $dev, 'idSb' => $dev];
    $disks = ['parity' => $d('Parity', 'a'), 'parity2' => $d('Parity', 'b'), 'disk1' => $d('Data', 'c'), 'disk2' => $d('Data', 'd'), 'tank' => ['fsStatus' => 'Mounted'] + $d('Cache', 'e')];
    $size = array_map(fn (int $n): array => ['size' => $n], ['parity' => 14, 'parity2' => 12, 'disk1' => 8, 'disk2' => 10, 'tank' => 2]);
    same('hippo need: a data disk at least like the one before it, at most like the smaller parity; a parity disk like the biggest data disk; a pool\'s disk like the one that goes',
        ['parity' => ['min' => 10, 'max' => null], 'parity2' => ['min' => 10, 'max' => null], 'disk1' => ['min' => 8, 'max' => 12], 'disk2' => ['min' => 10, 'max' => 12], 'tank' => ['min' => 2, 'max' => null]], hippoNeed($disks, $size));
    $n = hippoNeed($disks, ['disk2' => null] + $size);
    same('hippo need: a data disk isn\'t there: its own not known, nor how big a parity disk has to be', [null, null, ['min' => 8, 'max' => 12]], [$n['disk2'], $n['parity'], $n['disk1']]);
    // a disk that isn't there: by its record, for that is when somebody wants to know
    $dead = ['disk2' => ['device' => '', 'id' => '', 'idSb' => 'd', 'status' => 'DISK_NP_DSBL'] + $disks['disk2']] + $disks;
    $file = ['d' => ['name' => 'disk2', 'place' => 'data', 'size' => 10], 'a' => ['name' => 'parity', 'place' => 'parity', 'size' => 14]];
    same('hippo need: a dead data disk: its size out of the record, by its serial', ['min' => 10, 'max' => 12], hippoNeed($dead, ['disk2' => null] + $size, $file)['disk2']);
    $mib = 1048576;
    $big = array_map(fn (array $k): array => ['size' => $k['size'] * 100 * $mib], $size);
    $nameless = ['disk2' => ['device' => '', 'id' => '', 'idSb' => '', 'sizeSb' => (string) (1000 * 1024 - 32), 'status' => 'DISK_NP_DSBL'] + $disks['disk2']] + $disks;
    $was = fn (int $size, string $name = 'disk2'): array => ['d' => ['name' => $name, 'place' => 'data', 'size' => $size * $mib]];
    same('hippo need: … Unraid has lost its serial: by its place, only while the size Unraid still knows fits; another disk that once stood there isn\'t taken for it', [['min' => 1000 * $mib, 'max' => 1200 * $mib], null, null],
        [hippoNeed($nameless, ['disk2' => null] + $big, $was(1000))['disk2'], hippoNeed($nameless, ['disk2' => null] + $big, $was(800))['disk2'], hippoNeed($nameless, ['disk2' => null] + $big, $was(1000, 'disk7'))['disk2']]);
    same('hippo need: a dead parity disk: like the biggest data disk, whether it is there or not; its own size sets no limit any more when nobody knows it', [['min' => 10, 'max' => null], null],
        (function () use ($disks, $size): array { $n = hippoNeed(['parity' => ['device' => '', 'id' => '', 'idSb' => 'gone', 'status' => 'DISK_NP_DSBL'] + $disks['parity']] + $disks, ['parity' => null] + $size); return [$n['parity'], $n['disk1']['max']]; })());
    same('hippo need: without parity no upper limit', ['min' => 8, 'max' => null], hippoNeed(array_diff_key($disks, ['parity' => 1, 'parity2' => 1]), $size)['disk1']);
}

/** What smartctl says of self-tests, by kind of disk; when one ended — never a date made up from running hours */
function testHippoSelftest(): void
{
    $ata = function (int $status, array $log = [], ?bool $can = true): array {
        $row = fn (array $x): array => ['type' => ['value' => $x[0], 'string' => '…'], 'status' => ['value' => $x[1], 'string' => '…'] + ($x[1] >> 4 === 0 ? ['passed' => true] : []), 'lifetime_hours' => $x[2]] + (isset($x[3]) ? ['lba' => $x[3]] : []);
        return ['ata_smart_data' => ['self_test' => ['status' => ['value' => $status, 'string' => '…'], 'polling_minutes' => ['short' => 2, 'extended' => 754, 'conveyance' => 5]], 'capabilities' => ['self_tests_supported' => $can]],
                'ata_smart_self_test_log' => ['standard' => ['revision' => 1, 'table' => array_map($row, $log), 'count' => count($log)]]];
    };
    same('hippo selftest: ATA, never one: it can, how long it takes', ['can' => true, 'heat' => null, 'short' => 2, 'long' => 754, 'run' => null, 'last' => null, 'bad' => null, 'top' => md5('[]')], hippoTestRead($ata(0)));
    same('hippo selftest: … passed; cancelled by the user (1), by a reset (2); errors, with the first place it couldn\'t read', [['short', 'ok', null], ['long', 'aborted', null], ['short', 'aborted', null], ['long', 'failed', 123456]],
        array_map(fn (array $row): array => (fn (array $l): array => [$l['kind'], $l['how'], $l['lba']])(hippoTestRead($ata(0, [$row]))['last']), [[1, 0, 100], [2, 0x19, 100], [1, 0x29, 100], [2, 0x79, 100, 123456]]));
    same('hippo selftest: … status 7 is a place it couldn\'t read; any other failure is the disk\'s own parts, and isn\'t called that', ['read', null, null], array_map(fn (int $s): ?string => hippoTestRead($ata(0, [[2, $s << 4, 100]]))['last']['what'] ?? null, [7, 4, 3]));
    $bad = fn (array $log): mixed => (fn (mixed $x): mixed => is_array($x) ? [$x['kind'], $x['hours']] : $x)(hippoTestRead($ata(0, $log))['bad']);
    same('hippo selftest: … errors found stand until a thorough one passes after them: neither a short nor a cancelled one takes them back', [['long', 100], ['long', 100], false, ['short', 300], null],
        [$bad([[1, 0, 200], [2, 0x79, 100]]), $bad([[2, 0x19, 200], [2, 0x79, 100]]), $bad([[2, 0, 200], [2, 0x79, 100]]), $bad([[1, 0x79, 300], [2, 0, 200], [2, 0x79, 100]]), $bad([[1, 0, 100]])]);
    same('hippo selftest: … one runs: 100 less what is left of it, and the one before it', [['kind' => 'long', 'percent' => 30], 'ok'], (fn (array $x): array => [$x['run'], $x['last']['how'] ?? null])(hippoTestRead($ata(0xF7, [[2, 0xF7, 200], [1, 0, 100]]))));
    same('hippo selftest: … its own offline collection and a conveyance test are none', null, hippoTestRead($ata(0, [[0, 0, 100], [3, 0, 100]]))['last']);
    same('hippo selftest: … it says that it can\'t; «255 minutes» is no answer', [false, null], [hippoTestRead($ata(0, [], false))['can'], hippoMinutes(255)]);
    $nvme = fn (int $op, int $pc, array $log): array => ['nvme_optional_admin_commands' => ['self_test' => true], 'nvme_self_test_log' => ['nsid' => -1, 'current_self_test_operation' => ['value' => $op, 'string' => '…'], 'current_self_test_completion_percent' => $pc,
        'table' => array_map(fn (array $x): array => ['self_test_code' => ['value' => $x[0], 'string' => '…'], 'self_test_result' => ['value' => $x[1], 'string' => '…'], 'power_on_hours' => $x[2]] + (isset($x[3]) ? ['lba' => $x[3]] : []), $log)]];
    same('hippo selftest: NVMe: passed; cancelled by a reset; errors with a place; one runs', [['short', 'ok', null], ['long', 'aborted', null], ['long', 'failed', 77], ['kind' => 'short', 'percent' => 40]],
        [...array_map(fn (array $row): array => (fn (array $l): array => [$l['kind'], $l['how'], $l['lba']])(hippoTestRead($nvme(0, 0, [$row]))['last']), [[1, 0, 9], [2, 2, 9], [2, 7, 9, 77]]), hippoTestRead($nvme(1, 40, []))['run']]);
    same('hippo selftest: … an NVMe without them; no answer at all, as from many a USB enclosure', [false, null], [hippoTestRead(['nvme_optional_admin_commands' => ['self_test' => false]])['can'], hippoTestRead(['smartctl' => ['exit_status' => 1]])['can']]);
    $heat = fn (mixed $w, mixed $c): ?array => hippoTestRead(['nvme_composite_temperature_threshold' => ['warning' => $w, 'critical' => $c]])['heat'];
    same('hippo selftest: an NVMe\'s own temperature limits, in the same answer; zeros, one missing or the wrong way round: none', [[84, 88], null, null, null, null], [$heat(84, 88), $heat(0, 0), $heat(84, null), $heat(88, 84), hippoTestRead([])['heat']]);
    same('hippo selftest: … an answer without them doesn\'t take the known ones away', [84, 88], hippoTestSeen(['heat' => [84, 88]], ['can' => true, 'short' => null, 'long' => null, 'run' => null, 'last' => null, 'bad' => null, 'top' => ''], null, 1800000000)['heat']);
    same('hippo selftest: SAS: how long a thorough one takes, and the last one', [true, 100, ['long', 'failed']], (fn (array $x): array => [$x['can'], $x['long'], [$x['last']['kind'], $x['last']['how']]])(hippoTestRead(['scsi_extended_self_test_seconds' => 5999,
        'scsi_self_test_0' => ['code' => ['value' => 2], 'result' => ['value' => 3], 'power_on_time' => ['hours' => 10]]])));

    // when it was
    $now = 1800000000;
    $x = fn (?array $last, ?array $run = null): array => ['can' => true, 'short' => 2, 'long' => 754, 'run' => $run, 'last' => $last, 'bad' => ($last['how'] ?? '') === 'failed' ? $last : null, 'top' => md5((string) json_encode($last))];
    $done = ['kind' => 'short', 'how' => 'ok', 'hours' => 100, 'lba' => null];
    $e = hippoTestSeen([], $x($done), 350, $now);
    same('hippo selftest: one from before he came: so many running hours ago, no date', [null, 250], [$e['last']['at'], $e['last']['ago']]);
    same('hippo selftest: … on a disk older than ATA counts (65535 hours)', 64, hippoTestSeen([], $x(['hours' => 0] + $done), 65600, $now)['last']['ago']);
    same('hippo selftest: … its hours not known: no number', null, hippoTestSeen([], $x($done), null, $now)['last']['ago']);
    $run = ['run' => ['kind' => 'short', 'start' => $now - 120, 'percent' => 50, 'expect' => 2]];
    $e = hippoTestSeen($run, $x($done), 100, $now);
    same('hippo selftest: the one he followed: its day', [$now, null], [$e['last']['at'], $e['run']]);
    same('hippo selftest: … still that day at the next examination', $now, hippoTestSeen($e, $x($done), 900, $now + 86400)['last']['at']);
    same('hippo selftest: … how far it is never goes back', 50, hippoTestSeen($run, $x(null, ['kind' => 'short', 'percent' => 40]), 100, $now)['run']['percent']);
    same('hippo selftest: the disk lost its log: nothing is claimed', null, hippoTestSeen($e, $x(null), 900, $now)['last']);
    // the log says what it said before the test: that isn't this one's result, whatever it looks like
    $same = ['run' => ['kind' => 'short', 'start' => $now - 900, 'percent' => 0, 'expect' => 2, 'top' => $x($done)['top']], 'last' => ['at' => null, 'ago' => 5] + $done];
    $e = hippoTestSeen($same, $x($done), 100, $now);
    same('hippo selftest: the disk wrote nothing about it: the one before stays as it was, and it is said', [null, null, true], [$e['run'], $e['last']['at'], $e['unseen'] ?? null]);
    same('hippo selftest: … a thorough one was begun, the newest line is another short one: not its result', [null, true], (fn (array $e): array => [$e['last']['at'], $e['unseen'] ?? null])(hippoTestSeen(['run' => ['kind' => 'long', 'top' => 'x'] + $same['run']], $x($done), 100, $now)));
    same('hippo selftest: … said until the next answer', false, isset(hippoTestSeen($e, $x($done), 100, $now + 60)['unseen']));
    same('hippo selftest: in its first minute a disk may not know of it yet: still running', $same['run']['kind'], hippoTestSeen(['run' => ['start' => $now - 30] + $same['run']] + $same, $x($done), 100, $now)['run']['kind'] ?? null);
    $sick = ['kind' => 'long', 'how' => 'failed', 'what' => 'read', 'hours' => 90, 'lba' => 7];
    $e = hippoTestSeen([], $x($sick), 100, $now);
    same('hippo selftest: errors found: kept, also when the disk forgets its log; a thorough one that passes ends it', [90, 90, null], [$e['bad']['hours'] ?? null, hippoTestSeen($e, $x(null), 100, $now)['bad']['hours'] ?? null, hippoTestSeen($e, ['bad' => false] + $x($done), 100, $now)['bad']]);
    same('hippo selftest: … the page has it once: as the last one, or as the one before', [null, 90], [hippoTestPage($e, false, null)['bad'], hippoTestPage(hippoTestSeen($e, ['bad' => $sick] + $x($done), 100, $now), false, null)['bad']['hours'] ?? null]);
    // does Unraid put it to sleep in the middle of it
    same('hippo selftest: a disk that falls asleep: by its own delay, else the server\'s; «Never» and SSDs not', [true, false, true, false, false], [hippoSleepy(['spindownDelay' => '30'], ['spindownDelay' => '0']), hippoSleepy(['spindownDelay' => '0'], ['spindownDelay' => '30']),
        hippoSleepy(['spindownDelay' => '-1'], ['spindownDelay' => '15']), hippoSleepy(['spindownDelay' => '-1'], ['spindownDelay' => '0']), hippoSleepy(['rotational' => '0', 'spindownDelay' => '15'], [])]);
}

/** A self-test from the click to its end: asked first, begun once, followed without waking the disk, and forgotten when nobody can follow it any more */
function testHippoSelftestRuns(): void
{
    $b = new HippoBench(hardeningTmp('hippo-selftest'));
    try {
        $ini = hippoBenchServer($b);
        $b->ini($ini);
        $now = time();
        $can = fn (int $status, array $rows = []): array => [0, (string) json_encode(['ata_smart_data' => ['self_test' => ['status' => ['value' => $status], 'polling_minutes' => ['short' => 2, 'extended' => 600]], 'capabilities' => ['self_tests_supported' => true]],
            'ata_smart_self_test_log' => ['standard' => ['table' => $rows]]])];
        $id = 'MODEL_SERIAL-disk1';
        $of = fn (): array => hippoTests()[$id] ?? [];
        $job = function (array $args, int $at) use ($b): array { $b->asked = []; hippoTestJob($args, $b->paths(), $at); return $b->asked; };
        same('hippo selftest runs: nothing runs: his tick asks nothing', 0, (function (): int { $n = 0; $GLOBALS['hippoTestNext'] = 0; hippoTestTick(function () use (&$n): void { $n++; }); return $n; })());
        $b->say['sdc'] = ['about' => $can(0)];
        same('hippo selftest runs: begun: asked whether it can, then told once', ['about sdc', 'test_long sdc'], $job(['start', 'disk1', 'long'], $now));
        same('hippo selftest runs: … known, with how long it takes', ['kind' => 'long', 'start' => $now, 'percent' => 0, 'expect' => 600], array_diff_key($of()['run'], ['top' => 1]));
        same('hippo selftest runs: … now his tick looks', 1, (function (): int { $n = 0; $GLOBALS['hippoTestNext'] = 0; hippoTestTick(function () use (&$n): void { $n++; }); return $n; })());
        same('hippo selftest runs: … not in its first minute: some disks still tell of the one before then', [], $job(['look'], $now + 30));
        $b->say['sdc'] = ['progress' => $can(0xF6)];
        same('hippo selftest runs: a look: only the disk it runs on, by the question that never wakes one', ['progress sdc'], $job(['look'], $now + 300));
        same('hippo selftest runs: … how far', 40, $of()['run']['percent']);
        $b->say['sdc'] = ['about' => $can(0xF6)];
        same('hippo selftest runs: one runs already: no second one', ['about sdc'], $job(['start', 'disk1', 'short'], $now + 400));
        $b->say['sdc'] = ['progress' => $can(0, [['type' => ['value' => 2], 'status' => ['value' => 0x79], 'lifetime_hours' => 10, 'lba' => 5]])];
        $job(['look'], $now + 600);
        same('hippo selftest runs: over: its result with the day, and nothing more is looked at', [['long', 'failed', $now + 600], null, false], [[$of()['last']['kind'], $of()['last']['how'], $of()['last']['at']], $of()['run'], is_file(hippoTesting())]);

        // its log is the old one still: the test that was begun never ran, or left no word
        $row = ['type' => ['value' => 2], 'status' => ['value' => 0x79], 'lifetime_hours' => 10, 'lba' => 5];
        $b->say['sdc'] = ['about' => $can(0, [$row]), 'progress' => $can(0, [$row])];
        $job(['start', 'disk1', 'long'], $now + 620);
        $job(['look'], $now + 690);
        same('hippo selftest runs: nothing new in the disk\'s log: no result with today\'s day, and said', [null, $now + 600, true], [$of()['run'], $of()['last']['at'], hippoTestPage($of(), false, null)['unseen']]);
        $b->ini($ini);
        same('hippo selftest runs: errors found: a suspicion about the disk, with what it was', [['selftest', 'look', true, $now + 600]], array_values(array_map(fn (array $c): array => [$c['sit'], $c['level'], $c['p']['read'] ?? null, $c['p']['since'] ?? null],
            array_filter(hippoFiled(['tests' => hippoTests(), 'file' => ['disks' => []]], 'disk1', $ini['disk1'], 'disk1', 'data'), fn (array $c): bool => $c['sit'] === 'selftest'))));

        // it won't, it can't, it is stopped
        $b->say['sdc'] = ['about' => $can(0), 'test_short' => [4, '']];
        $job(['start', 'disk1', 'short'], $now + 700);
        same('hippo selftest runs: the disk doesn\'t take it: said, and none is shown as running', [true, null], [!empty($of()['refused']), $of()['run'] ?? null]);
        $b->say['sdc'] = ['about' => [2, '{"smartctl":{"exit_status":2}}']];
        same('hippo selftest runs: a disk that says nothing of self-tests: none is begun', ['about sdc'], $job(['start', 'disk1', 'short'], $now + 800));
        same('hippo selftest runs: … the page knows that it can\'t, not that it never did', [null, true], [$of()['can'], hippoTestPage($of(), false, null)['asked']]);
        $b->say['sdc'] = ['about' => $can(0)];
        $job(['start', 'disk1', 'short'], $now + 900);
        $b->say['sdc'] = ['about' => $can(0, [['type' => ['value' => 1], 'status' => ['value' => 0x18], 'lifetime_hours' => 11]])];
        same('hippo selftest runs: cancelled by the user', [['test_stop sdc', 'about sdc'], 'aborted', null], [$job(['stop', 'disk1'], $now + 950), $of()['last']['how'], $of()['run']]);

        // it fell asleep, the server was restarted
        $b->say['sdc'] = ['about' => $can(0)];
        $job(['start', 'disk1', 'long'], $now + 1000);
        $b->say['sdc'] = ['progress' => [2, '{}']];
        $job(['look'], $now + 1300);
        same('hippo selftest runs: the disk sleeps: the test is over, what became of it isn\'t known — and isn\'t said', [null, null, false], [$of()['run'], $of()['last'], hippoTestPage($of(), false, null)['asked']]);
        $b->say['sdc'] = ['about' => $can(0)];
        $job(['start', 'disk1', 'long'], $now + 2000);
        unlink(hippoTesting());                 // RAM: gone with a start of the server
        same('hippo selftest runs: … the server was started anew: the same', [null, null], [$of()['run'], $of()['last']]);

        // the button
        $try = function (array $var, string $what, string $name) use ($b, $ini): string {
            $b->ini($ini, $var);
            try {
                hippoTestAsk($what, $name, $what === 'start' ? 'short' : '', fn () => null);
                return 'began';
            } catch (Problem $p) {
                return $p->getMessage();
            }
        };
        $sync = ['mdResyncPos' => '10', 'mdResync' => '100', 'mdResyncSize' => '100', 'mdResyncDt' => '1', 'mdResyncDb' => '1', 'mdResyncAction' => 'check P'];
        same('hippo selftest runs: the button: begins; not while parity is checked — stopping one always; no such disk', ['began', 'not_now_parity', 'began', 'not_there'], [$try([], 'start', 'disk1'), $try($sync, 'start', 'disk1'), $try($sync, 'stop', 'disk1'), $try([], 'start', 'flash')]);
    } finally {
        $b->close();
    }
}

/** «Where the record lies»: what is true on this server, for each of the two copies and for the headers */
function testHippoHome(): void
{
    $tmp = hardeningTmp('hippo-home');
    file_put_contents("$tmp/appdata.cfg", "shareUseCache=\"only\"\nshareCachePool=\"cache\"\n");
    file_put_contents("$tmp/data.cfg", "shareUseCache=\"yes\"\nshareCachePool=\"cache\"\n");
    $disks = ['flash' => ['type' => 'Flash', 'device' => 'sda'], 'cache' => ['name' => 'cache', 'type' => 'Cache', 'device' => 'nvme0n1', 'fsStatus' => 'Mounted'], 'disk1' => ['name' => 'disk1', 'type' => 'Data', 'device' => 'sdb']];
    $boot = ['boot' => ['name' => 'boot', 'type' => 'Boot', 'device' => 'nvme0n1p1']] + array_diff_key($disks, ['flash' => 1]);
    $home = fn (array $d, string $dir, array $s = []): array => hippoHome($s, null, [], $d, $dir, $tmp);
    $x = $home($disks, '/mnt/user/appdata/office');
    same('hippo home: a stick; the pool the data folder lies on; no backup set up', ['stick', false, false, 'cache', false], [$x['boot'], $x['same'], $x['saved'], $x['on'], $x['away']]);
    same('hippo home: Unraid 7.3\'s boot drive on the pool the data folder is on: both copies on one disk', ['disk', true], (fn ($y) => [$y['boot'], $y['same']])($home($boot, '/mnt/user/appdata/office')));
    same('hippo home: … on another one: not', ['disk', false], (fn ($y) => [$y['boot'], $y['same']])($home(['boot' => ['device' => 'sdz1'] + $boot['boot']] + $boot, '/mnt/user/appdata/office')));
    same('hippo home: a share that may lie on the array too, a folder that is none of /mnt: where, isn\'t known', [null, null], [$home($disks, '/mnt/user/data/office')['on'], $home($disks, '/tmp/x')['on']]);
    $set = fn (string $mode): array => ['general' => ['dumps_share' => ['x']], 'kopia' => ['enabled' => ['yes']], 'share|appdata' => ['mode' => [$mode]]];
    same('hippo home: only snapshots of the data folder: they lie on the same pool, so it is in no backup; with Kopia it is', [false, true],
        [$home($disks, '/mnt/user/appdata/office', $set('snapshot'))['away'], $home($disks, '/mnt/user/appdata/office', $set('kopia'))['away']]);
    same('hippo home: no backup set up at Mr. Backupsy\'s: whether the record is in one isn\'t known; set up, he says it', [true, false], [$x['unset'] ?? null, $home($disks, '/mnt/user/appdata/office', $set('snapshot'))['unset'] ?? null]);
    same('hippo home: written with the pool\'s own path', 'cache', $home($disks, '/mnt/cache/appdata/office')['on']);
    $js = (string) file_get_contents(OFFICE_WEB . '/desks/hippocrash/desk.js');
    $keys = array_values(array_filter(array_keys(langFile(OFFICE_WEB . '/desks/hippocrash/lang/de.json')), fn (string $k): bool => str_starts_with($k, 'home.')));
    same('hippo home: every sentence of the box is used by the page', [], array_values(array_filter($keys, fn (string $k): bool => !preg_match("/['`](?:heads_)?" . preg_quote((string) preg_replace('/^home\.(?:heads_)?|\.(?:stick|disk)$/', '', $k), '/') . "(?:'|\\.\\$\\{)/", $js) && !str_contains($js, "'$k'"))));
    hardeningRm($tmp);
}

/** A sheet from 2.1.0 to 2.1.3 may lie about: said where one can, until the user knows — never to anybody else */
function testHippoOldSheet(): void
{
    $was = fn (string ...$v): array => array_map(fn (string $x, int $i): array => ['version' => $x, 'at' => 1000 + 100 * $i], $v, array_keys($v));
    $e = fn (int $table, int $seen, array $more = []): array => $more + ['table' => ['t' => $table, 'last' => $seen], 'was' => [], 'seen' => $seen];
    $say = fn (array $disks, array $history, array $file = [], ?array $here = null): ?string => hippoOldSheet($file + ['disks' => $disks], array_map(fn (?array $x): array => ['e' => $x], $here ?? $disks), $history);
    $ran = $was('2.0.4', '2.1.0', '2.1.1');                          // 2.1.1 ended at 1200
    same('hippo old sheet: not examined since: examine first; one disk of two: still; both: download', ['examine', 'examine', 'download'],
        [$say(['A' => $e(1110, 1150)], $ran), $say(['A' => $e(1110, 1300), 'B' => $e(1110, 1150)], $ran), $say(['A' => $e(1110, 1300), 'B' => $e(1110, 1200)], $ran)]);
    same('hippo old sheet: 2.1.0 alone, 2.1.1 alone, and later versions after them', ['examine', 'examine', 'examine', 'download'],
        [$say(['A' => $e(1050, 1060)], $was('2.0.4', '2.1.0')), $say(['A' => $e(900, 950)], $was('2.1.1')), $say(['A' => $e(1050, 1250)], $was('2.0.4', '2.1.1', '2.1.2', '2.1.3')), $say(['A' => $e(1050, 9000)], $was('2.0.4', '2.1.1', '2.1.2', '2.1.3'))]);
    same('hippo old sheet: installed later, never such a version, no history: nothing', [null, null, null],
        [$say(['A' => $e(1110, 1150)], []), $say(['A' => $e(1110, 1150)], $was('2.0.4', '2.2.0')), $say(['A' => $e(1110, 1150)], $was('2.1.10', '12.1.0'))]);
    same('hippo old sheet: 2.1.2 alone and 2.1.3 alone had one to replace too', ['examine', 'download'], [$say(['A' => $e(900, 950)], $was('2.1.2')), $say(['A' => $e(900, 1000)], $was('2.1.3'))]);
    same('hippo old sheet: no record, or the first examination after that version: there was no sheet', [null, null], [$say([], $ran), $say(['A' => $e(1200, 1300)], $ran)]);
    same('hippo old sheet: the table changed since, the one before it is from then; an entry that knows no time: said', ['download', 'examine'],
        [$say(['A' => $e(1250, 1300, ['was' => [['t' => 1110]]])], $ran), $say(['A' => ['table' => null, 'seen' => 1150]], $ran)]);
    same('hippo old sheet: a disk that is gone, or not in the record yet, holds nothing up; one read back from the flash wasn\'t examined', ['download', 'download', 'examine'],
        [$say(['A' => $e(1110, 1300), 'B' => $e(1110, 1150)], $ran, [], ['A' => $e(1110, 1300)]), $say(['A' => $e(1110, 1300)], $ran, [], ['A' => $e(1110, 1300), 'C' => null]), $say(['A' => $e(1110, 1300, ['flash' => true])], $ran)]);
    $knew = $was('2.1.1', '2.1.2', '2.1.3');                          // 2.1.3 ended at 1200
    same('hippo old sheet: «I know» as 2.1.3 wrote it counts for 2.1.0 and 2.1.1, not for a sheet of 2.1.2 or 2.1.3', [null, 'examine', 'examine'],
        [$say(['A' => $e(1110, 1150)], $ran, ['sheet_known' => true]), $say(['A' => $e(900, 950)], $knew, ['sheet_known' => true]), $say(['A' => $e(900, 950)], $was('2.1.3'), ['sheet_known' => true])]);
    same('hippo old sheet: … said after the last of them ended: known; said before: not', [null, null, 'examine'],
        array_map(fn (int $at): ?string => $say(['A' => $e(900, 950)], $knew, ['sheet_known' => $at]), [1201, 1200, 1199]));
    $b = new HippoBench(hardeningTmp('hippo-oldsheet'));
    try {
        hippoFileKeep(['at' => 1150, 'last' => null, 'wake' => true, 'heads' => false, 'disks' => ['A' => ['name' => 'disk1', 'table' => ['t' => 1110, 'parts' => [], 'key' => 'k']] + $e(1110, 1150)]]);
        hippoFileChange(fn (array $x): array => ['sheet_known' => true] + $x);        // as 2.1.3 left it
        $disks = hippoFile()['disks'];
        $before = time();
        same('hippo old sheet: the record holds its disk', ['A'], array_keys($disks));
        same('hippo old sheet: known in 2.1.3, and 2.1.3 was replaced: said again', 'examine', hippoOldSheet(hippoFile(), [['e' => $disks['A']]], [['version' => '2.1.3', 'at' => $before]]));
        hippoSheetKnows();
        $f = hippoFile();
        $said = $f['sheet_known'] ?? null;
        same('hippo old sheet: «I know, thanks» is kept with its time, and everything else as it was', [true, 1150, true, $disks], [is_int($said) && $said >= $before && $said <= time(), $f['at'], $f['wake'], $f['disks']]);
        same('hippo old sheet: … and now it is known', null, hippoOldSheet($f, [['e' => $disks['A']]], [['version' => '2.1.3', 'at' => $before]]));
        hippoFileChange(fn (array $x): array => ['wake' => false] + $x);
        same('hippo old sheet: … and outlives what is written after it', [$said, false], [hippoFile()['sheet_known'] ?? null, hippoFile()['wake']]);
    } finally {
        $b->close();
    }
}

/** Let go: his file, its headers, his notes and the copy on the flash go; a report never takes any of it along */
function testHippoFileGoes(): void
{
    $b = new HippoBench(hardeningTmp('hippo-filegoes'));
    try {
        $b->ini(hippoBenchServer($b));
        $b->exam();
        hippoDue();
        $files = (desks()['hippocrash']['letgo']['files'])();
        same('hippo file goes: the copy on the flash and what is in RAM are his to clear', [true, true, true], [in_array("{$b->tmp}/flash/file.json", $files, true), in_array(hippoDueFile(), $files, true), in_array(RUN_DIR . '/' . HIPPO_SMART_OWN, $files, true)]);
        $GLOBALS['hippoFlashFile'] = null;
        same('hippo file goes: … the real one lies in the office\'s own folder on the flash', LETGO_FLASH . '/' . HIPPO_FILE, hippoFlashFile());
        $GLOBALS['hippoFlashFile'] = "{$b->tmp}/flash/file.json";
        same('hippo file goes: in the data folder: the file, the headers, the notes', true, !array_diff([HIPPO_FILE, HIPPO_HEADS, HIPPO_TESTS, HIPPO_MAP, HIPPO_MEMORY], (function (): array {
            $t = hardeningTmp('hippo-letgo2');
            array_map(fn ($f) => file_put_contents("$t/$f", '{}'), [HIPPO_FILE, HIPPO_TESTS, HIPPO_MAP, HIPPO_MEMORY]);
            mkdir("$t/" . HIPPO_HEADS);
            $l = array_map('basename', letGoDataPaths('hippocrash', $t));
            hardeningRm($t);
            return $l;
        })()));
        $report = php_strip_whitespace(OFFICE_DIR . '/agent/lib/report.php');
        check('hippo file goes: a report reads none of his files, and he logs no serial', !preg_match('/HIPPO_|hippo[A-Z]|hippocrash-/', $report) && !preg_match('/logLine\([^;]*(?:\$id\b|byid|serial|diskstateId)/', implode('', array_map('php_strip_whitespace', glob(OFFICE_DIR . '/agent/desks/hippocrash*.php') ?: []))));
    } finally {
        $b->close();
    }
}
