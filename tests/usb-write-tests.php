<?php
declare(strict_types=1);

/*
 * The unencrypted USB disk is written (backup/lib/files.sh, engine 2.93): every test here runs the engine's step on a real XFS with
 * reflinks in a loop file (tests/usb-write-night.sh) - what a kill, a power cut or a full disk leaves is the filesystem's, not a
 * stand-in's. Failures first: each step killed, cut off, stalled, refused, short of room; after each the older states are
 * compared as a whole (names, modes, owners, times, links, xattrs, content) and the next night must be right. Part `usbwrite`.
 * Root, mkfs.xfs, losetup and unshare needed - elsewhere only the calculations run.
 */

/** What the tests need of the server: '' = everything, else what is missing */
function usbWriteNeeds(string ...$more): string
{
    if (posix_getuid() !== 0) {
        return 'root only';
    }
    foreach (['mkfs.xfs', 'xfs_io', 'losetup', 'unshare', 'rsync', 'jq', 'getfattr', 'setfattr', ...$more] as $b) {
        if (trim((string) shell_exec('command -v ' . shellQuote($b))) === '') {
            return "no $b";
        }
    }
    return '';
}

/**
 * A test's own device-mapper disk is never left on the server: everything mounted below $tmp, the loop devices on top of the
 * table $dm, the table and the loop devices of files in $tmp. The returned function takes it all down ('' = gone, else what is
 * left): again for up to 20 s, because blkid or udev may hold a device for a moment (a table that was busy then stayed on Tower
 * on 2026-12-14). Should this process end without it (a killed test, a stopped run), a shell of its own does the same then;
 * it goes by itself when $tmp is gone. $tmp: a folder only this test uses.
 */
function testsDmGuard(string $tmp, string $dm): Closure
{
    $sh = <<<'SH'
        cd / || exit 1
        left() {
            awk -v t="$T/" 'index($2, t) == 1 { print "mounted: " $2 }' /proc/mounts
            losetup -n -O NAME,BACK-FILE | awk -v t="$T/" -v d="/dev/mapper/$DM" -v n="$(readlink -f "/dev/mapper/$DM")" '$2 == d || $2 == n || index($2, t) == 1 { print "loop: " $1 " " $2 }'
            ! dmsetup info "$DM" >/dev/null 2>&1 || echo "table: $DM"
        }
        down() {
            local i l
            for ((i = 0; i < 100; i++)); do
                l=$(left)
                [[ -n "$l" ]] || return 0
                while read -r what a b; do
                    case "$what" in
                        mounted:) umount "$a" ;;
                        loop:) [[ "$b" == "$T/"* && "$l" == *"table: "* ]] || losetup -d "$a" ;;       # a file's loop device under the table: after the table
                        table:) dmsetup remove "$a" ;;
                    esac
                done <<<"$l" >/dev/null 2>&1
                sleep 0.2
            done
            left
        }
        if [[ "$1" == wait ]]; then
            while kill -0 "$OF" 2>/dev/null; do
                [[ -d "$T" ]] && (( SECONDS < 10800 )) || exit 0
                sleep 1
            done
        fi
        down
        SH;
    $cmd = 'T=' . shellQuote((string) realpath($tmp)) . ' DM=' . shellQuote($dm) . ' OF=' . getmypid();
    exec("$cmd setsid bash -c " . shellQuote($sh) . ' dmguard wait </dev/null >/dev/null 2>&1 &');
    return fn (): string => trim((string) shell_exec("$cmd bash -c " . shellQuote($sh) . ' dmguard now 2>&1'));
}

final class UsbWrite
{
    public const ID = 'a0000001';
    public string $t;
    public string $dev = '';
    public string $log = '';
    /** @var array<string, string|int> given to every night */
    public array $env = [];
    private int $clock;

    /** @param array<string, string> $targets further keys of the target */
    public function __construct(string $name, int $mb = 400, array $targets = [], string $settings = '')
    {
        $this->t = (string) realpath(sys_get_temp_dir()) . "/office-tests-usbwrite-$name-" . getmypid();
        exec('rm -rf ' . shellQuote($this->t));
        foreach (['bin', 'data/state', 'data/logs', 'mnt', 'stage', 'by-uuid', 'by-id', 'targets', 'shares', 'boot', 'src/maple', 'ref', 'look', 'sys', 'dev', 'udev'] as $d) {
            mkdir("{$this->t}/$d", 0755, true);
        }
        $q = shellQuote("{$this->t}/disk.img");
        exec("truncate -s {$mb}M $q && mkfs.xfs -q -f " . implode(' ', FORMAT_XFS_OPTS) . " $q 2>&1", $o, $rc);
        $this->dev = trim((string) shell_exec("losetup -f --show $q"));
        if ($rc !== 0 || $this->dev === '') {
            throw new RuntimeException('no test disk: ' . implode(' ', $o));
        }
        $this->plug();
        file_put_contents("{$this->t}/var.ini", "mdState=\"STARTED\"\nfsState=\"Started\"\nregGUID=\"1234-5678-abcd-0123456789AB\"\n");
        $this->disks([]);
        $this->target($targets);
        $this->settings($settings ?: "[share \"Fotos\"]\nmode = kopia\n");
        $this->disk('printf %s ' . shellQuote((string) json_encode(['v' => 1, 'id' => self::ID, 'mode' => 'files', 'server_id' => $this->server(), 'server_name' => 'Test', 'folder' => 'Test', 'created' => '2026-12-07T14:02'])) . ' >' . TARGET_MARKER);
        // every writer's arguments, for close(): none is ever given a dated path to write to
        foreach (['cp', 'mv', 'rm', 'rsync', 'touch', 'tee', 'truncate', 'chmod', 'chown', 'setfattr', 'ln'] as $b) {
            $real = trim((string) shell_exec("command -v $b"));
            file_put_contents("{$this->t}/bin/$b", "#!/bin/bash\n{ printf '%s\\x1f' $b \"\$@\"; echo; } >>{$this->t}/argv\nexec $real \"\$@\"\n");
            chmod("{$this->t}/bin/$b", 0755);
        }
        $this->clock = (int) strtotime('2026-11-02 03:00');
    }

    /** The disk as udev and the kernel show it - also again after a test pulled it */
    public function plug(): void
    {
        @symlink($this->dev, "{$this->t}/by-uuid/aaaa-0001");
        @symlink('/sys/class/block/' . basename($this->dev), "{$this->t}/sys/" . basename($this->dev));
    }

    public function server(): string
    {
        return substr(hash('sha256', 'uso-target:1234-5678-ABCD-0123456789AB'), 0, 16);
    }

    public function target(array $more = []): void
    {
        $ini = "[target \"" . self::ID . "\"]\nkind = usb\nmode = files\nname = Open disk\nfs_uuid = aaaa-0001\nfolder = Test\n";
        foreach ($more as $k => $v) {
            $ini .= "$k = $v\n";
        }
        file_put_contents("{$this->t}/data/targets.ini", $ini);
        chmod("{$this->t}/data/targets.ini", 0600);
    }

    public function settings(string $more, string $kopia = ''): void
    {
        file_put_contents("{$this->t}/data/settings.ini", "[general]\nserver = Test\nsnap_prefix = uso-backup-\nmin_free_gb = 0\n" . (str_contains($more, 'UnraidSecretaryOffice') ? "dumps_share = UnraidSecretaryOffice\n" : '')
            . "[zfs]\nretention = 1 0 0\n[kopia]\nenabled = no\n$kopia$more");
    }

    /**
     * disks.ini as a real server has it (USOTest4, 2026-12-08): an array disk has a deviceSb and no uuid, a pool both (the uuid: a ZFS pool's guid), the empty
     * second parity says DISK_NP_DSBL. maple mounted, and these as given (name => fsStatus, or ['fsStatus' => ..., further keys; null: not there])
     */
    public function disks(array $more): void
    {
        $ini = "[\"parity2\"]\nname=\"parity2\"\ndevice=\"\"\nid=\"\"\nstatus=\"DISK_NP_DSBL\"\ntype=\"Parity\"\n";
        foreach (['maple' => 'Mounted'] + $more as $n => $st) {
            $array = (bool) preg_match('/^disk(\d+)$/', $n, $m);
            $keys = ['name' => $n, 'device' => "uso-$n", 'id' => "USO_TEST_$n", 'status' => 'DISK_OK', 'rotational' => '1', 'spundown' => '0', 'type' => $array ? 'Data' : 'Cache', 'fsType' => $array ? 'xfs' : 'zfs']
                + ($array ? ['deviceSb' => "md{$m[1]}p1"] : ['deviceSb' => "nvme-{$n}p1", 'uuid' => '1105628310' . sprintf('%010d', crc32($n))]);
            $ini .= "[\"$n\"]\n";
            foreach (array_filter(array_merge($keys, is_array($st) ? $st : ['fsStatus' => $st]), fn ($v) => $v !== null) as $k => $v) {
                $ini .= "$k=\"$v\"\n";
            }
        }
        file_put_contents("{$this->t}/disks.ini", $ini);
    }

    /** An array disk's device: what udev noted of it (null: nothing), and the device itself ('' = not there) */
    public function md(string $name, ?string $udev, string $device = ''): void
    {
        @mkdir("{$this->t}/sys/$name");
        $n = crc32($name) % 1000;
        file_put_contents("{$this->t}/sys/$name/dev", "9:$n\n");
        file_put_contents("{$this->t}/udev/b9:$n", "S:disk/by-x\nE:ID_FS_TYPE=xfs\n" . ($udev === null ? '' : "E:ID_FS_UUID=$udev\nE:ID_FS_UUID_ENC=$udev\n"));
        @unlink("{$this->t}/dev/$name");
        if ($device !== '') {
            symlink($device, "{$this->t}/dev/$name");
        }
    }

    /** A script in the source's folder of a share */
    public function src(string $script, string $share = 'maple/Fotos'): string
    {
        $d = "{$this->t}/src/$share";
        @mkdir($d, 0755, true);
        return (string) shell_exec('cd ' . shellQuote($d) . " && { $script\n} 2>&1");
    }

    /** A script on the disk, mounted in a place of its own for that moment */
    public function disk(string $script): string
    {
        $o = 'noatime,nodev,nosuid,noexec,nosymfollow';
        // a run cut off a moment ago may still hold its mount: a second one would be the same file system, shut down
        $gone = 'for ((i = 0; i < 50; i++)); do [[ -e /sys/fs/xfs/' . basename($this->dev) . ' ]] || break; sleep 0.1; done';
        return (string) shell_exec('unshare -m --propagation private bash -c ' . shellQuote("$gone; mount -t xfs -o $o {$this->dev} {$this->t}/look && cd {$this->t}/look && { $script\n}; cd /; umount {$this->t}/look") . ' 2>&1');
    }

    /**
     * One night. $pre: bash read after the engine's libraries; $env: name => value
     * @return array{out: string, result: string, why: string, codes: list<string>, run: string, state: string, left: int}
     */
    public function night(string $pre = '', array $env = [], string $shares = 'Fotos|maple|single', int $days = 1): array
    {
        $this->clock = (int) strtotime("+$days day", $this->clock);
        $run = date('Ymd-Hi', $this->clock);
        file_put_contents("{$this->t}/pre.sh", $pre);
        @unlink("{$this->t}/log");
        $e = "T={$this->t} RUN=$run ENGINE_DIR=" . shellQuote(getenv('USB_WRITE_ENGINE') ?: OFFICE_DIR . '/backup') . ' SHARES=' . shellQuote($shares);
        foreach ($env + $this->env as $k => $v) {
            $e .= " $k=" . shellQuote((string) $v);
        }
        $out = (string) shell_exec("$e timeout -k 5 600 unshare -m --propagation private bash " . shellQuote(OFFICE_DIR . '/tests/usb-write-night.sh') . ' </dev/null 2>&1');
        $this->log = $out . "\n-- log\n" . substr((string) @file_get_contents("{$this->t}/log"), -3000);
        $last = preg_match('/^result=(\S*) why=(\S*) codes=(\S*) left=(\d+)/m', $out, $m) ? $m : ['', '', '', '', '9'];
        return ['out' => $out, 'result' => $last[1], 'why' => $last[2], 'codes' => array_values(array_filter(explode(';', $last[3]))), 'left' => (int) $last[4],
                'run' => $run, 'state' => date('Y-m-d_Hi', $this->clock)];
    }

    /** Every dated folder with everything that can be told of it: path => hash. Links are read, not followed */
    public function sums(string $kind = '*'): array
    {
        $out = $this->disk('for d in Test/' . $kind . '/*/[0-9]*-*_* Test/Flash/[0-9]*-*_*; do [ -d "$d" ] || continue; printf "%s " "${d// /%}"; ( cd "$d"; find . -printf "%P %y %m %U %G %s %T@ %l %n\n" | LC_ALL=C sort; '
            . 'find . -type f -print0 | LC_ALL=C sort -z | xargs -0r sha256sum; find . -print0 | LC_ALL=C sort -z | xargs -0r getfattr -h -d -m - -e hex 2>/dev/null; cat "../.uso/${d##*/}.json" 2>/dev/null ) | sha256sum; done');
        $r = [];
        foreach (array_filter(explode("\n", $out)) as $l) {
            [$d, $h] = explode(' ', $l) + [1 => '?'];
            $r[substr($d, 5)] = $h;
        }
        return $r;
    }

    /** '' = a state is exactly that folder of the source (content, times, owners, modes, links, hardlinks, ACLs, xattrs) */
    public function diff(string $state, string $src): string
    {
        $real = trim((string) shell_exec('command -v rsync'));
        return trim($this->disk("$real -aHAXnci --delete --modify-window=-1 --filter='-x trusted.SGI_ACL_*' " . shellQuote("{$this->t}/src/$src/") . ' ' . shellQuote("Test/$state/") . ' 2>&1'));
    }

    /** The dated folders of a unit, its records, and whatever else lies in .uso */
    public function unit(string $unit): array
    {
        $l = explode("\n", trim($this->disk("cd 'Test/$unit' 2>/dev/null && { ls -1; echo =; ls -1A .uso; }")));
        $i = (int) array_search('=', $l, true);
        $uso = array_slice($l, $i + 1);
        return ['states' => array_slice($l, 0, $i), 'records' => array_map(fn ($x) => substr($x, 0, -5), array_values(preg_grep('/^\d.*\.json$/', $uso) ?: [])), 'rest' => array_values(preg_grep('/^\d.*\.json$/', $uso, PREG_GREP_INVERT) ?: [])];
    }

    public function record(string $unit, string $state): array
    {
        return json_decode($this->disk("cat 'Test/$unit/.uso/$state.json'"), true) ?: [];
    }

    public function json(string $file): array
    {
        return json_decode((string) @file_get_contents("{$this->t}/data/state/target-" . self::ID . "/$file"), true) ?: [];
    }

    /** The older states untouched: $before (sums) is still there as it was, but for what $gone (retention) took */
    public function same(string $what, array $before, array $gone = []): void
    {
        $now = $this->sums();
        $bad = [];
        foreach ($before as $d => $h) {
            if (!in_array($d, $gone, true) && ($now[$d] ?? 'gone') !== $h) {
                $bad[] = "$d: " . (isset($now[$d]) ? 'changed' : 'gone');
            }
        }
        check("$what: every older state is as it was, by its checksums (" . count($before) . ')', $bad === [], implode('; ', $bad) . $this->log);
    }

    /** Whatever the tests did: no writer was ever given a dated path but the commit's and the deleter's rename */
    public function close(string $what): void
    {
        $bad = [];
        foreach (@file("{$this->t}/argv", FILE_IGNORE_NEW_LINES) ?: [] as $l) {
            $a = array_slice(explode("\x1f", $l), 0, -1);
            $dated = fn (string $p) => (bool) preg_match('#/(targets|look)/.*/\d{4}-\d\d-\d\d_\d{4}(/|$)#', $p) && !str_contains($p, '/.uso/');
            $to = array_values(array_filter(array_slice($a, 1), fn ($x) => !str_starts_with($x, '-')));
            $last = (string) end($to);
            $hit = in_array($a[0] ?? '', ['cp', 'rsync', 'ln'], true) ? $dated($last)
                : (($a[0] ?? '') === 'mv' ? $dated($last) && !str_ends_with($to[count($to) - 2] ?? '', '/.uso/neu') || ($dated($to[count($to) - 2] ?? '') && !str_contains($last, '/.uso/weg-'))
                : (bool) array_filter($to, $dated));
            if ($hit) {
                $bad[] = implode(' ', $a);
            }
        }
        check("$what: no writer was ever given a dated path", $bad === [] && is_file("{$this->t}/argv"), implode("\n", array_slice($bad, 0, 5)));
        $this->gone();
    }

    public function gone(): void
    {
        for ($i = 0; $i < 50 && $this->dev !== ''; $i++) {       // a process of a test still on its way out
            exec('losetup -d ' . shellQuote($this->dev) . ' 2>/dev/null');
            if (!str_contains((string) shell_exec('losetup -a'), "{$this->t}/")) {
                break;
            }
            usleep(200000);
        }
        check('usb write: its loop device is let go', !str_contains((string) shell_exec('losetup -a'), "{$this->t}/"));
        exec('rm -rf ' . shellQuote($this->t));
    }
}

/**
 * A stand-in for how Kopia 0.23.1 reads ignore rules, ported from its source (internal/wcmatch, fs/ignorefs, snapshot/policy)
 * and compared with real snapshots (2026-12-07): ONE list counts - the source's own, or the inherited one while that is
 * empty. Tests that only compare rules as text can't see what a rule does. ASCII, no classes ([[:alpha:]]).
 */
final class UsbKopiaRule
{
    public bool $neg;
    private bool $dir;
    private array $t = [];

    public function __construct(string $rule)
    {
        $this->neg = str_starts_with($rule, '!');
        $x = $this->neg ? substr($rule, 1) : $rule;
        $slash = strpos($x, '/');
        if ($slash !== 0 && $x !== '**') {
            $this->t = $slash === false || $slash === strlen($x) - 1 ? [['*', true], ['/']] : [['/']];
        }
        $this->dir = str_ends_with($x, '/');
        $x = $this->dir ? substr($x, 0, -1) : $x;
        for ($i = 0, $n = strlen($x); $i < $n;) {
            $c = $x[$i++];
            if ($c === '\\') {
                if ($i >= $n) {
                    throw new RuntimeException("invalid pattern $rule");
                }
                $this->t[] = ['c', $x[$i++]];
            } elseif ($c === '*') {
                $before = $i >= 2 ? $x[$i - 2] : ($this->neg ? '!' : '');
                $two = ($x[$i] ?? '') === '*';
                $i += strspn($x, '*', $i);
                $this->t[] = ['*', $two && ($before === '' || ($before === '/' && ($i >= $n || $x[$i] === '/')))];
            } elseif ($c === '[') {
                $read = function () use ($x, $n, $rule, &$i): string {
                    return $i < $n ? $x[$i++] : throw new RuntimeException("invalid pattern $rule");
                };
                $c = $read();
                if ($not = $c === '!') {
                    $c = $read();
                }
                for ($set = []; $c !== ']'; $c = $read()) {
                    $c = $c === '\\' ? $read() : $c;
                    $to = $c;
                    if (($x[$i] ?? '') === '-' && !in_array($x[$i + 1] ?? ']', [']'], true)) {
                        $i++;
                        $to = $read();
                        $to = $to === '\\' ? $read() : $to;
                    }
                    $set[] = [$c, $to];
                }
                $this->t[] = ['s', $set, $not];
            } else {
                $this->t[] = in_array($c, ['/', '?'], true) ? [$c] : ['c', $c];
            }
        }
    }

    public function fits(string $path, bool $dir): bool
    {
        return ($this->dir && !$dir) ? $this->neg : ($this->match(0, "/$path") === 'yes') !== $this->neg;
    }

    /** doMatch(): 'yes', 'no', 'end' (the text is over) or 'up' (back to the last «**») */
    private function match(int $from, string $x): string
    {
        $pos = 0;
        $n = strlen($x);
        $last = count($this->t) - 1;
        for ($p = $from; $p <= $last; $p++, $pos += $pos >= 0 && $pos < $n ? 1 : 0) {
            [$what, $a] = $this->t[$p] + [1 => null];
            $c = $pos >= 0 && $pos < $n ? $x[$pos] : '';
            if ($pos >= $n && $what !== '*') {
                return 'end';
            }
            if (($what === 'c' && $c !== $a) || ($what === '/' && $c !== '/') || ($what === '?' && $c === '/')) {
                return 'no';
            }
            if ($what === 's' && (bool) array_filter($a, fn ($r) => $c >= $r[0] && $c <= $r[1]) === $this->t[$p][2]) {
                return 'no';
            }
            if ($what !== '*') {
                continue;
            }
            if ($p === $last) {
                return !$a && str_contains(substr($x, $pos), '/') ? 'no' : 'yes';
            }
            $slash = $this->t[$p + 1][0] === '/';
            if ($a && $slash && $p + 2 <= $last && $this->match($p + 2, substr($x, $pos)) === 'yes') {
                return 'yes';
            }
            if (!$a && $slash) {
                $s = strpos($x, '/', $pos);
                if ($s === false) {
                    return 'no';
                }
                $pos = $s - 1;
                continue;
            }
            for (; $pos < $n; $c = $x[$pos++]) {            // $c lags one behind: «*» gets over one slash
                $r = $this->match($p + 1, substr($x, $pos));
                if ($r !== 'no' && (!$a || $r !== 'up')) {
                    return $r;
                }
                if ($r === 'no' && !$a && $c === '/') {
                    return 'up';
                }
            }
            return 'end';
        }
        return $pos >= $n ? 'yes' : 'no';
    }

    /**
     * What a source's snapshot has of these files (paths below it); null: Kopia can't read a rule, every upload ends with an error
     * @param list<string> $own
     * @param list<string> $inherited
     * @param list<string> $files
     * @return list<string>|null
     */
    public static function taken(array $own, array $inherited, array $files): ?array
    {
        $list = $own ?: $inherited;
        sort($list, SORT_STRING);                           // as `kopia policy set` keeps them: a negation comes first and does nothing
        try {
            $rules = array_map(fn ($r) => new self($r), $list);
        } catch (RuntimeException) {
            return null;
        }
        $out = function (string $path, bool $dir) use ($rules): bool {
            $no = false;
            foreach ($rules as $r) {
                $no = $no === $r->neg ? $r->fits($path, $dir) : $no;
            }
            return $no;
        };
        return array_values(array_filter($files, function (string $f) use ($out): bool {
            for ($i = strpos($f, '/'); $i !== false; $i = strpos($f, '/', $i + 1)) {
                if ($out(substr($f, 0, $i), true)) {
                    return false;
                }
            }
            return !$out($f, false);
        }));
    }
}

/** What the disk keeps and lets go, as a calculation (files.sh UB_FILES_JUDGE) - no disk needed */
function testUsbWriteJudge(): void
{
    if (!preg_match("/^UB_FILES_JUDGE='(.*?)'$/ms", (string) file_get_contents(OFFICE_DIR . '/backup/lib/files.sh'), $m) || trim((string) shell_exec('command -v jq')) === '') {
        check('usb judge: the calculation is in files.sh, and jq there', false);
        return;
    }
    $tmp = usbFilesTmp('judge');
    $me = str_repeat('a', 16);
    $rec = fn (string $st, int $seq, array $more = []) => $more + ['v' => 1, 'state' => $st, 'seq' => $seq, 'unit' => ['kind' => 'share', 'name' => 'x', 'place' => false], 'run' => "r$seq", 'started' => 1, 'copy_from' => 1,
        'finished' => 2, 'source_time' => 1, 'files' => 10, 'bytes' => 10, 'parts' => [], 'empty' => [], 'bases' => ['maple'], 'missed' => [], 'vanished' => 0, 'live' => [], 'suspect' => null, 'confirmed' => null,
        'server_id' => $me, 'complete' => true];
    $judge = function (array $recs, string $keep = '7 4 6', array $o = [], array $lines = []) use ($tmp, $m, $me): array {
        $dir = $o['dir'] ?? 'Shares/x';
        $list = "U\t$dir\t\n" . implode('', $lines);
        $js = '';
        foreach ($recs as $r) {
            $list .= "D\t$dir\t{$r['state']}\nJ\t$dir\t{$r['state']}\n";
            $js .= json_encode(['f' => "/r/$dir/.uso/{$r['state']}.json", 'j' => $r]) . "\n";
        }
        file_put_contents("$tmp/l", $list);
        file_put_contents("$tmp/j", $js . ($o['js'] ?? ''));
        file_put_contents("$tmp/p", $m[1]);
        $k = explode(' ', $keep);
        $a = ['jq', '-nc', '--rawfile', 'list', "$tmp/l", '--slurpfile', 'js', "$tmp/j", '--arg', 'root', '/r', '--argjson', 'ids', json_encode($o['ids'] ?? [$me]), '--arg', 'run', $o['run'] ?? 'now',
              '--argjson', 'd', $k[0], '--argjson', 'w', $k[1], '--argjson', 'm', $k[2], '--argjson', 'n', (string) ($o['n'] ?? 2), '--argjson', 'confirm', json_encode((object) ($o['confirm'] ?? [])),
              '--argjson', 'unclean', json_encode($o['unclean'] ?? []), '--argjson', 'norecord', json_encode($o['norecord'] ?? false), '-f', "$tmp/p"];
        return json_decode((string) shell_exec(implode(' ', array_map('shellQuote', $a)) . ' 2>&1'), true)[0] ?? [];
    };
    $kept = fn (array $u) => array_values(array_map(fn ($s) => $s['state'], array_filter($u['states'] ?? [], fn ($s) => !$s['drop'])));
    // 400 nights in a row, pruned each night (a retention that forgets would lose the months)
    $all = $cur = [];
    $want = [];
    for ($i = 0, $t = strtotime('2026-01-01 03:00'); $i < 400; $i++, $t = strtotime('+1 day', $t)) {
        $all[] = $cur[] = $rec(date('Y-m-d_Hi', $t), $i + 1);
        if ($i % 5 === 4 || $i > 380) {                                  // every fifth night is enough - and each of the last ones
            $k = $kept($judge($cur));
            $cur = array_values(array_filter($cur, fn ($r) => in_array($r['state'], $k, true)));
        }
    }
    $want = ['2027-02-04', '2027-02-03', '2027-02-02', '2027-02-01', '2027-01-31', '2027-01-30', '2027-01-29', '2027-01-24', '2027-01-17', '2026-12-31', '2026-11-30', '2026-10-31', '2026-09-30'];
    $days = fn (array $l) => array_map(fn ($s) => substr($s, 0, 10), $l);
    same('usb judge: 7 days, 4 weeks, 6 months - of 400 nights, at the year\'s end, in one go', $want, $days($kept($judge($all))));
    $u = $judge($cur);
    check('usb judge: ... pruned again and again: the months stay', array_slice($days($kept($u)), 0, 7) === array_slice($want, 0, 7) && count($kept($u)) >= 12 && count($kept($u)) <= 17, json_encode($days($kept($u))));
    // a VM: its newest full copies, whatever the days say; of the kind before 2.99.6 (clones) it keeps what the days, weeks and months had kept
    $vm = fn (string $st, int $seq, bool $full = true, array $more = []) => $rec($st, $seq, $more + ['unit' => ['kind' => 'vm', 'name' => 'x', 'place' => false]] + ($full ? ['full' => true, 'room' => 5] : []));
    $night = fn (int $i) => date('Y-m-d_Hi', (int) strtotime("2026-01-01 03:00 +$i day"));
    $ten = array_map(fn ($i) => $vm($night($i), $i), range(1, 10));
    same('usb judge: full copies of a VM - the newest two, five, one; of this very run too (committed after a sync that went well: the older go right then)',
        [[10, 9], [10, 9, 8, 7, 6], [10], [10], [10, 9]],
        array_map(fn ($x) => array_column(array_filter($x['states'], fn ($y) => !$y['drop']), 'seq'), [$judge($ten, '7 4 6', ['dir' => 'VMs/x']), $judge($ten, '7 4 6', ['dir' => 'VMs/x', 'n' => 5]),
            $judge($ten, '7 4 6', ['dir' => 'VMs/x', 'n' => 1]), $judge($ten, '7 4 6', ['dir' => 'VMs/x', 'n' => 1, 'run' => 'r10']), $judge($ten, '7 4 6', ['dir' => 'VMs/x', 'run' => 'r10'])]));
    $ten[7]['suspect'] = ['why' => ['bytes']];
    same('usb judge: ... a loss nobody confirmed keeps every copy before it, as with a share, and the one that says so', [10, 8, 7, 6, 5, 4, 3, 2, 1], array_column(array_filter($judge($ten, '7 4 6', ['dir' => 'VMs/x', 'n' => 1])['states'], fn ($y) => !$y['drop']), 'seq'));
    // 200 nights the old way, then the new one: the older ones age as they would have, none for ever - beside two full copies they would count as «the last seven days that have states»
    $cur = $left = [];
    for ($i = 1; $i <= 420; $i++) {
        $cur[] = $vm($night($i), $i, $i > 200);
        if ($i >= 195) {
            $u = $judge($cur, '7 4 6', ['dir' => 'VMs/x', 'run' => "r$i"]);
            $k = $kept($u);
            $cur = array_values(array_filter($cur, fn ($r) => in_array($r['state'], $k, true)));
            $left[$i] = [count(array_filter($cur, fn ($r) => !isset($r['full']))), count(array_filter($cur, fn ($r) => isset($r['full'])))];
        }
    }
    same('usb judge: ... states of the old kind after 200 nights, then full copies: all there at first, six days later the weeks and months, half a year later none; two full copies all the time',
        [true, true, true, 0, [2, 2, 2]], [$left[201][0] >= $left[200][0] - 1, $left[208][0] < $left[201][0] && $left[208][0] >= 7, $left[260][0] >= 3 && $left[260][0] <= 5, $left[420][0], [$left[208][1], $left[300][1], $left[420][1]]], json_encode($left));
    $weekly = array_map(fn ($i) => $vm($night($i * 7), $i, $i < 8), range(1, 8));
    $weekly = array_map(fn ($r) => $r['seq'] < 8 ? array_diff_key($r, ['full' => 1, 'room' => 1]) : $r + ['full' => true], $weekly);
    same('usb judge: ... a disk plugged in once a week: the first full copy takes one of its seven last days, not all that are older than a week', 7, count($kept($judge($weekly, '7 0 0', ['dir' => 'VMs/x']))));
    // only days that HAVE states count: a disk plugged in once a month keeps seven months by its days
    $m1 = [];
    for ($i = 0; $i < 12; $i++) {
        $m1[] = $rec(date('Y-m-d_Hi', (int) strtotime("2026-01-15 12:00 +$i month")), $i + 1);
    }
    same('usb judge: a disk plugged in once a month keeps its last seven nights, not only this week\'s', 7, count($kept($judge($m1))));
    // the number counts, never the date: a night with the clock in 2031
    $u = $judge([$rec('2031-01-01_0300', 1), $rec('2026-12-01_0300', 2), $rec('2026-12-02_0300', 3)]);
    same('usb judge: a night with the clock in 2031 is not «newest» for ever; the next number is the highest + 1', ['2026-12-02_0300', 4], [$u['newest'] ?? null, $u['next'] ?? null]);
    same('usb judge: the autumn hour twice (the next free minute took the second name) - two states of one day, the newer stays', ['2026-10-25_0201'],
        $kept($judge([$rec('2026-10-25_0200', 1), $rec('2026-10-25_0201', 2)], '1 0 0')));
    // numbers down to nothing: the newest stays; while it is in doubt, or made by this very run, the last one that is not stays too
    $five = array_map(fn ($i) => $rec("2026-11-0{$i}_0300", $i), range(1, 5));
    same('usb judge: «0 0 0» - the newest always stays; in doubt (an unclean end): back to the last one that is not; made by this run: the one before it too',
        [['2026-11-05_0300'], ['2026-11-05_0300', '2026-11-04_0300', '2026-11-03_0300'], ['2026-11-05_0300', '2026-11-04_0300'], ['2026-11-05_0300', '2026-11-04_0300']],
        [$kept($judge($five, '0 0 0')), $kept($judge($five, '0 0 0', ['unclean' => ['r4', 'r5']])), $kept($judge($five, '0 0 0', ['run' => 'r5'])), $kept($judge($five, '0 0 0', ['norecord' => true]))]);
    // round 4, N1 (the restore tester: «one state deleted after each take-over, while the same run says older states are kept»): several states of
    // one day are the newest of that day and nothing more - those of a server this one replaced (heir_of: its id among $ids) counted exactly like
    // its own; after a loss nobody confirmed only the states BEFORE the first such state are frozen, the later ones are thinned like any others
    $heir = str_repeat('b', 16);
    $day = fn (array $who) => array_map(fn ($i) => $rec(sprintf('2026-12-18_%02d00', 10 + $i), $i, ['server_id' => $who[$i - 1]]), range(1, count($who)));
    same('usb judge (round 4, N1): four states of one day - the newest of the day stays, the others go; a replaced server\'s states counted as this one\'s own',
        [['2026-12-18_1400'], ['2026-12-18_1400']], [$kept($judge($day([$me, $me, $me, $me]))), $kept($judge($day([$heir, $me, $heir, $me]), '7 4 6', ['ids' => [$me, $heir]]))]);
    // the tester's disk, Share uso-only on USOTest4 at 20:17: 1741 and 1757 of Tower, 1748 of USOTest4 with less (open), 2011 of Tower, 2017 of USOTest4 with less (this run)
    $t4 = [$rec('2026-12-18_1741', 1, ['server_id' => $heir]), $rec('2026-12-18_1748', 2, ['suspect' => ['why' => ['bytes']]]), $rec('2026-12-18_1757', 3, ['server_id' => $heir]),
           $rec('2026-12-18_2011', 4, ['server_id' => $heir]), $rec('2026-12-18_2017', 5, ['suspect' => ['why' => ['bytes']]])];
    $drop = fn (array $u) => array_values(array_map(fn ($s) => $s['state'], array_filter($u['states'] ?? [], fn ($s) => $s['drop'])));
    same('usb judge (round 4, N1): ... the tester\'s run - frozen only what is older than the first open loss (1741); 1757 after it, of the same day, thinned; '
        . 'while the inherited newest one (2011) is in doubt - no notes of it, as before round 3 and again - the one before it stays for this run',
        [['2026-12-18_1741'], ['2026-12-18_1757'], []],
        [array_values(array_map(fn ($s) => $s['state'], array_filter($judge($t4, '7 4 6', ['ids' => [$me, $heir], 'run' => 'r5'])['states'], fn ($s) => $s['frozen']))),
         $drop($judge($t4, '7 4 6', ['ids' => [$me, $heir], 'run' => 'r5'])), $drop($judge($t4, '7 4 6', ['ids' => [$me, $heir], 'run' => 'r5', 'unclean' => ['r4']]))]);
    // a loss nobody confirmed: everything older is frozen, what came after has its own retention
    $s = array_map(fn ($i) => $rec(sprintf('2026-11-%02d_0300', $i), $i), range(1, 30));
    $s[19]['suspect'] = ['why' => ['files']];
    $u = $judge($s);
    $frozen = count(array_filter($u['states'], fn ($x) => $x['frozen']));
    same('usb judge: a loss in night 20 - the 19 before it are frozen and stay whatever the numbers say; the last good one is night 19; the newer ones are thinned among themselves',
        [19, '2026-11-19_0300', 19, ['2026-11-21_0300', '2026-11-23_0300']],
        [$frozen, $u['good'], count(array_filter($kept($u), fn ($x) => $x < '2026-11-20')), array_values(array_reverse(array_map(fn ($x) => $x['state'], array_filter($u['states'], fn ($x) => $x['drop']))))]);
    // night after night until the summer, a second loss on the way: the retention must not take the state that says so - and with it the good ones
    $cur = array_slice($s, 0, 20);
    for ($i = 21, $t = strtotime('2026-11-21 03:00'); $i < 221; $i++, $t = strtotime('+1 day', $t)) {
        $cur[] = $rec(date('Y-m-d_Hi', $t), $i, $i === 60 ? ['suspect' => ['why' => ['bytes']]] : []);
        $k = $i % 4 === 0 || $i > 215 || $i < 70 ? $kept($judge($cur, '2 1 0')) : array_column($cur, 'state');
        $cur = array_values(array_filter($cur, fn ($r) => in_array($r['state'], $k, true)));
    }
    same('usb judge: ... two hundred nights later, nobody answered: all 19 are still there, with the states that say why, and no more than the numbers allow beside them', [19, [20, 60], true],
        [count(array_filter($cur, fn ($r) => $r['seq'] < 20)), array_column(array_filter($cur, fn ($r) => $r['suspect'] !== null), 'seq'), count($cur) <= 19 + 2 + 2 * 3], json_encode(array_column($cur, 'seq')));
    $s[24]['suspect'] = ['why' => ['bytes']];
    $u = $judge($s);
    same('usb judge: a second loss on top - still frozen from the first on, the good one is the one before the second', [19, '2026-11-24_0300'], [count(array_filter($u['states'], fn ($x) => $x['frozen'])), $u['good']]);
    $u = $judge($s, '7 4 6', ['confirm' => ['Shares/x' => 25]]);
    $u2 = $judge($s, '7 4 6', ['confirm' => ['Shares/x' => 20]]);
    same('usb judge: «that is right» up to night 25 - nothing is frozen any more; up to night 20 - what is older than the second one stays frozen', [0, null, 24],
        [count(array_filter($u['states'], fn ($x) => $x['frozen'])), $u['good'], count(array_filter($u2['states'], fn ($x) => $x['frozen']))]);
    $s[29]['confirmed'] = 25;
    same('usb judge: ... the word also counts from a newer state\'s record (the server\'s file lost)', 0, count(array_filter($judge($s)['states'], fn ($x) => $x['frozen'])));
    // records that are not ours, or not what they should be: never used, never deleted
    $bad = ['another server' => ['server_id' => str_repeat('f', 16)], 'a path out' => ['missed' => [['path' => '../etc/passwd', 'from' => null]]], 'an absolute path' => ['parts' => ['/etc']], 'not complete' => ['complete' => false],
            'another kind' => ['unit' => ['kind' => 'vm', 'name' => 'x', 'place' => false]], 'another date' => ['state' => '2026-01-01_0000'], 'no number' => ['seq' => '7'], 'a huge number' => ['seq' => 1e15], 'a later version' => ['v' => 2]];
    $seen = [];
    foreach ($bad as $why => $x) {
        $r = $rec('2026-12-02_0300', 9, $x);
        $u = $judge([$rec('2026-12-01_0300', 1)], '1 0 0', ['js' => json_encode(['f' => '/r/Shares/x/.uso/2026-12-02_0300.json', 'j' => $r]) . "\n"], ["D\tShares/x\t2026-12-02_0300\n", "J\tShares/x\t2026-12-02_0300\n"]);
        $seen[$why] = [$u['newest'] ?? null, $u['unclear'] ?? null, count($u['states'] ?? [])];
    }
    same('usb judge: a dated folder whose record is another server\'s or not in our shape is named «unclear»: no base, not offered, not deleted', array_fill_keys(array_keys($bad), ['2026-12-01_0300', ['2026-12-02_0300'], 1]), $seen);
    $u = $judge([$rec('2026-12-01_0300', 1)], '1 0 0', ['ids' => [$me, str_repeat('f', 16)], 'js' => json_encode(['f' => '/r/Shares/x/.uso/2026-12-02_0300.json', 'j' => $rec('2026-12-02_0300', 2, ['server_id' => str_repeat('f', 16)])]) . "\n"],
        ["D\tShares/x\t2026-12-02_0300\n", "J\tShares/x\t2026-12-02_0300\n"]);
    same('usb judge: a server this one replaces (the marker\'s heir_of): its states are ours, the retention goes on over both', ['2026-12-02_0300', ['2026-12-02_0300']], [$u['newest'], $kept($u)]);
    // a record without its folder goes only when its folder lies in .uso/neu or weg-
    $lone = ['js' => json_encode(['f' => '/r/Shares/x/.uso/2026-12-02_0300.json', 'j' => $rec('2026-12-02_0300', 2)]) . "\n"];
    same('usb judge: a record without its folder is removed when there is an unfinished copy or a half-deleted one of that date - never otherwise (a folder moved by hand may come back)', [[], ['2026-12-02_0300'], ['2026-12-02_0300'], []],
        array_map(fn ($l) => $judge([$rec('2026-12-01_0300', 1)], '7 4 6', $lone, ["J\tShares/x\t2026-12-02_0300\n", ...$l])['stale'] ?? null,
            [[], ["N\tShares/x\tneu\n"], ["W\tShares/x\tweg-2026-12-02_0300\n"], ["W\tShares/x\tweg-2026-12-01_0300\n"]]));
    // the copy being made: its run is what says whether it is in doubt
    $neu = ['v' => 1, 'phase' => 'copy', 'base' => null, 'run' => 'r1', 'seq' => 2, 'started' => 1, 'copy_from' => 1, 'checkpoint' => 1, 'clean' => true, 'tries' => 1, 'server_id' => $me];
    $phase = fn (array $n) => $judge([], '7 4 6', ['js' => json_encode(['f' => '/r/Shares/x/.uso/neu.json', 'j' => $n]) . "\n"], ["N\tShares/x\tneu\n", "J\tShares/x\tneu\n"])['neu']['phase'] ?? null;
    same('usb judge: a copy being made goes on only with a whole record, the run that made it among it', ['copy', 'unknown', 'unknown', 'unknown'],
        [$phase($neu), $phase(array_diff_key($neu, ['run' => 1])), $phase(['run' => 7] + $neu), $phase(['server_id' => str_repeat('f', 16)] + $neu)]);
    exec('rm -rf ' . shellQuote($tmp));
}

/** A few nights on a real disk: every state is its night, also with links, odd names, ACLs - and the older ones never change */
function testUsbWriteNights(): void
{
    if (($no = usbWriteNeeds('setfacl')) !== '') {
        check("usb write: nights - not run here ($no)", true);
        return;
    }
    $w = new UsbWrite('nights');
    $w->src(<<<'SH'
mkdir -p a/b "Zürich – 日本" empty $'odd\nname' && cd a
for i in 1 2 3 4 5 6; do echo "content $i" >f$i; done; head -c 3000000 /dev/urandom >big; cp big b/copy
echo one >h1; ln h1 h2; ln h1 b/h3; ln -s f1 link; ln -s /etc/passwd out; mkfifo pipe; mknod node c 1 3; truncate -s 20M sparse; echo x >>sparse
echo secret >mode; chmod 4711 mode; chown 99:100 f2; touch -d '1970-01-01 00:00:00 UTC' f3; touch -d '2031-05-05 10:00:00.123456789' f4; chmod 700 b; touch -d '2001-02-03 04:05:06' b
setfattr -n user.word -v hello f5; setfacl -m u:99:rwx f6; cd ..; echo n >$'odd\nname/in it '; echo ü >"Zürich – 日本/日.jpg"; echo t >"$(printf 'n%.0s' {1..250})"
SH);
    $n1 = $w->night();
    same('usb write: the first night - a state, its record, nothing half; the disk let go; said as ok', ['ok', 'yes', [], 0, [$n1['state']], [$n1['state']], []],
        [$n1['result'], $n1['why'], $n1['codes'], $n1['left'], ...array_values($w->unit('Shares/Fotos'))], $w->log);
    same('usb write: ... it is the share, to the last attribute', '', $w->diff("Shares/Fotos/{$n1['state']}", 'maple/Fotos'));
    $r = $w->record('Shares/Fotos', $n1['state']);
    $files = (int) trim($w->src('find . -type f -printf x | wc -c'));
    same('usb write: ... its record: the number 1, the unit, the server, how many files; nothing missed', [1, ['kind' => 'share', 'name' => 'Fotos', 'place' => false], $w->server(), $files, [], 0, [], null, ['maple'], true, $n1['run']],
        [$r['seq'] ?? null, $r['unit'] ?? null, $r['server_id'] ?? null, $r['files'] ?? null, $r['missed'] ?? null, $r['vanished'] ?? null, $r['live'] ?? null, $r['suspect'] ?? null, $r['bases'] ?? null, $r['complete'] ?? null, $r['run'] ?? null]);
    $readme = $w->disk("cat 'LIESMICH - README.txt'");
    check('usb write: the text on the disk, in German and English, with this server\'s folder', str_contains($readme, 'Jeder, der diese Disk hat') && str_contains($readme, 'Everybody who has this disk') && str_contains($readme, 'cd "/mnt/disks/uso/Test"'), $readme);
    $s1 = $w->sums();
    // the second night: changed, gone, new; the hardlinks broken, moved and added; a file written again in the same second with the same size
    $w->src('cd a; echo "changed!!" >f1; rm f2; echo new >n; printf X | dd of=big bs=1 seek=1500000 conv=notrunc 2>/dev/null; touch -r f3 .t; printf "CONTENT 3\n" >f3; touch -d "1970-01-01 00:00:00.5 UTC" f3; rm .t;'
        . ' rm h2; echo two >h2; ln h2 h4; rm b/h3; ln f5 b/h3; mv f6 b/; rm -r ../empty; setfattr -x user.word f5; chmod 600 mode; ln -sfn f5 link');
    $n2 = $w->night();
    same('usb write: the second night - ok and exactly the share of now', ['ok', ''], [$n2['result'], $w->diff("Shares/Fotos/{$n2['state']}", 'maple/Fotos')], $w->log);
    $w->same('usb write: after the second night', $s1);
    check('usb write: ... no file of it is a file of the first state (an inode of its own each)', trim($w->disk("cd Test/Shares/Fotos; comm -12 <(find {$n1['state']} -type f -printf '%i\\n' | sort -u) <(find {$n2['state']} -type f -printf '%i\\n' | sort -u)")) === '');
    check('usb write: ... and what did not change shares its blocks with it', (int) trim($w->disk("du -sm Test | cut -f1; df -m --output=used . | tail -1 | xargs") ?: '0') > (int) trim($w->disk('df -m --output=used . | tail -1 | xargs')) - 100);
    $s2 = $w->sums();
    $w->src('cd a; rm h1 h2 h4; echo three >h1; ln h1 h2; ln h1 h3; echo again >>f1');
    $n3 = $w->night();
    $w->night('', [], 'Fotos|maple|single', 1);
    same('usb write: the third night, its links new once more', ['ok', ''], [$n3['result'], $w->diff("Shares/Fotos/{$n3['state']}", 'maple/Fotos')], $w->log);
    $w->same('usb write: after the fourth night', $s2);
    $st = $w->json('states.json');
    $se = $w->json('session.json');
    same('usb write: states.json on the server - four states, the newest first, the numbers; the session closed after a real unmount', [[4, 3, 2, 1], 'Shares/Fotos', true, false, [], true],
        [array_column($st['units'][0]['states'] ?? [], 'seq'), $st['units'][0]['dir'] ?? null, $st['units'][0]['current'] ?? null, $se['open'] ?? null, $se['unclean'] ?? null, $w->json('disk.json')['safe_to_unplug'] ?? null]);
    $w->close('usb write: nights');
}

/** The blocks of a file as the disk has them: [first, last] of each extent (512 bytes) */
function usbWriteBlocks(UsbWrite $w, string $file): array
{
    preg_match_all('/^\s*\d+: \[\d+\.\.\d+\]:\s+(\d+)\.\.(\d+)\s/m', $w->disk('xfs_io -r -c "fiemap -v" ' . shellQuote("Test/$file")), $m);
    return array_map(null, array_map('intval', $m[1]), array_map('intval', $m[2]));
}

/** How many of these two files' blocks (512 bytes) are the same ones on the disk */
function usbWriteShared(UsbWrite $w, string $a, string $b): int
{
    $n = 0;
    $y = usbWriteBlocks($w, $b);
    foreach (usbWriteBlocks($w, $a) as [$f, $t]) {
        foreach ($y as [$g, $u]) {
            $n += max(0, min($t, $u) - max($f, $g) + 1);
        }
    }
    return $n;
}

const USB_WRITE_VM = "[share \"UnraidSecretaryOffice\"]\nmode = snapshot\n[share \"Fotos\"]\nmode = kopia\n[vm \"win\"]\nkopia = yes\nfolder = domains/win\n";
const USB_WRITE_VM_ALL = 'Fotos|maple|single UnraidSecretaryOffice|maple|single domains|maple|single';

/** 2.99.6: a VM's states are full copies of their own, also of a VM that did not change; of a share only what changed is written, and that as a whole */
function testUsbWriteWhole(): void
{
    if (($no = usbWriteNeeds()) !== '') {
        check("usb write: whole files - not run here ($no)", true);
        return;
    }
    $w = new UsbWrite('whole', 500, ['keep' => '60 0 0'], USB_WRITE_VM);
    $w->src('mkdir -p backup/vms/win; echo "{\"disks\": []}" >backup/vms/win/manifest.json', 'maple/UnraidSecretaryOffice');
    $w->src('mkdir win; truncate -s 90M win/vdisk1.img; head -c 9000000 /dev/urandom | dd of=win/vdisk1.img bs=1M seek=20 conv=notrunc iflag=fullblock status=none; head -c 3000000 /dev/urandom >win/vdisk2.img', 'maple/domains');
    $w->src('head -c 5000000 /dev/urandom >same; head -c 5000000 /dev/urandom >big');
    $n = [1 => $w->night('', [], USB_WRITE_VM_ALL)];
    $s = $w->sums();
    $w->src('printf X | dd of=big bs=1 seek=2500000 conv=notrunc status=none');
    $n[2] = $w->night('', [], USB_WRITE_VM_ALL);
    [$a, $b] = [$n[1]['state'], $n[2]['state']];
    same('usb write: two nights of a share and a VM - ok', ['ok', 'ok', ''], [$n[1]['result'], $n[2]['result'], $w->diff("Shares/Fotos/$b", 'maple/Fotos')], $w->log);
    same('usb write: the share\'s unchanged file lies on the disk once, the file with one byte changed has not one block of its older version', [true, 0],
        [usbWriteShared($w, "Shares/Fotos/$a/same", "Shares/Fotos/$b/same") >= 9760, usbWriteShared($w, "Shares/Fotos/$a/big", "Shares/Fotos/$b/big")], $w->log);
    $disks = ['domains/win/vdisk1.img', 'domains/win/vdisk2.img'];
    same('usb write: the VM did not change - its second state is a full copy all the same: not one block in common with the first', [[0, 0], true],
        [array_map(fn ($f) => usbWriteShared($w, "VMs/win/$a/$f", "VMs/win/$b/$f"), $disks), usbWriteShared($w, "VMs/win/$a/{$disks[1]}", "VMs/win/$a/{$disks[1]}") >= 5856]);
    $r = $w->record('VMs/win', $b);
    same('usb write: ... its record: a full copy, of no other state; what it takes on the disk, without its holes', [true, null, true, true], [$r['full'] ?? null, $r['base'] ?? null, ($r['room'] ?? 0) >= 12000000, ($r['room'] ?? 1e9) < 12500000], json_encode($r));
    $r = $w->record('Shares/Fotos', $b);
    same('usb write: ... the share\'s: cloned from the first state, no full copy', [$a, false], [$r['base'] ?? null, isset($r['full'])]);
    $w->same('usb write: whole files', $s);
    // two copies of the VM, every state of the share - until there are three
    $n[3] = $w->night('', [], USB_WRITE_VM_ALL);
    same('usb write: the third night - the VM keeps its two newest copies without a word of the user\'s, the share its days', [[$b, $n[3]['state']], 3], [$w->unit('VMs/win')['states'], count($w->unit('Shares/Fotos')['states'])], $w->log);
    $j = $w->json('states.json');
    $v = array_column($j['units'] ?? [], null, 'dir')['VMs/win'] ?? [];
    same('usb write: ... states.json has it: how many copies, each with what it takes', [2, '60 0 0', [true, true], true], [$j['keep_vms'] ?? null, $j['keep'] ?? null, array_column($v['states'] ?? [], 'full'), min(array_column($v['states'] ?? [['room' => 0]], 'room')) >= 12000000], json_encode($v));
    $w->target(['keep' => '1 0 0', 'keep_vms' => '4']);
    $w->night('', [], USB_WRITE_VM_ALL);
    $w->night('', [], USB_WRITE_VM_ALL);
    same('usb write: one day of shares, four copies of VMs: each has its own number', [4, 2], [count($w->unit('VMs/win')['states']), count($w->unit('Shares/Fotos')['states'])], $w->log);
    $w->close('usb write: whole files');
}

/** One copy of each VM: the older one goes right after the new one is complete, and not when the new one does not come about; two: after each run two */
function testUsbWriteVmOne(): void
{
    if (($no = usbWriteNeeds()) !== '') {
        check("usb write: one copy of a VM - not run here ($no)", true);
        return;
    }
    $w = new UsbWrite('vmone', 400, ['keep' => '60 0 0', 'keep_vms' => '1'], USB_WRITE_VM);
    $w->src('mkdir -p backup/vms/win; echo "{\"disks\": []}" >backup/vms/win/manifest.json', 'maple/UnraidSecretaryOffice');
    $w->src('mkdir win; head -c 3000000 /dev/urandom >win/vdisk1.img', 'maple/domains');
    $w->src('echo p >p');
    // what complete states there are the moment the VM is copied, and when a state is put away
    $spy = 'eval "$(declare -f files_pass | sed "1s/files_pass/_fp/")"; files_pass() { [[ "$FU_KIND" != vm ]] || echo "copying beside: $(cd "$FU_PATH" && echo [0-9]*)"; _fp; };'
         . ' eval "$(declare -f files_drop | sed "1s/files_drop/_fd/")"; files_drop() { [[ "$1" != VMs/* ]] || echo "dropped $2, there: $(cd "$FL_ROOT/$1" && echo [0-9]*)"; _fd "$@"; };';
    $said = fn (array $r, string $re) => preg_match_all($re, $r['out'], $m) ? $m[1] : [];
    $st = [];
    for ($i = 1; $i <= 4; $i++) {
        $w->src('printf ' . $i . ' | dd of=win/vdisk1.img bs=1 seek=1000 conv=notrunc status=none', 'maple/domains');
        $r = $w->night($spy, [], USB_WRITE_VM_ALL);
        $st[$i] = $r['state'];
        $beside = $said($r, '/^copying beside: (.*)$/m');
        $drops = $said($r, '/^(dropped .*)$/m');
        same("usb write: one copy of a VM, night $i: while it is copied the last complete one is there; it goes right after the new one is complete, never for the copy to come; after the run exactly one",
            ['ok', [$i === 1 ? '[0-9]*' : $st[$i - 1]], $i < 2 ? [] : ["dropped {$st[$i - 1]}, there: {$st[$i - 1]} {$st[$i]}"], [$st[$i]]],
            [$r['result'], $beside, $drops, $w->unit('VMs/win')['states']], $w->log);
    }
    // the new one does not come about, three nights long: the last complete one stays
    $s = $w->sums('VMs');
    for ($i = 1; $i <= 3; $i++) {
        $r = $w->night('rsync() { command rsync "$@" || return; [[ "$1" == -aAXn || "$*" != *VMs/win* ]] || { echo "rsync: something new" >&2; return 5; }; }', [], USB_WRITE_VM_ALL);
    }
    same('usb write: ... no new copy in three nights: the last complete one stays, alone', [true, [$st[4]], 'warnings'], [count($s) === 1, $w->unit('VMs/win')['states'], $r['result']], $w->log);
    $w->same('usb write: ... one copy', $s);
    // two copies (the default): after each run exactly two, while one is written three
    $w->target(['keep' => '60 0 0', 'keep_vms' => '2']);
    for ($i = 5; $i <= 7; $i++) {
        $w->src('printf ' . $i . ' | dd of=win/vdisk1.img bs=1 seek=1000 conv=notrunc status=none', 'maple/domains');
        $r = $w->night($spy, [], USB_WRITE_VM_ALL);
        $st[$i] = $r['state'];
        $beside = $said($r, '/^copying beside: (.*)$/m');
        $drops = $said($r, '/^(dropped .*)$/m');
        $before = $i === 5 ? [$st[4]] : [$st[$i - 2], $st[$i - 1]];
        same("usb write: two copies of a VM, night $i: the two complete ones are there while it is copied, after the run exactly two",
            ['ok', [implode(' ', $before)], $i === 5 ? [] : ["dropped {$st[$i - 2]}, there: {$st[$i - 2]} {$st[$i - 1]} {$st[$i]}"], [$st[$i - 1], $st[$i]]],
            [$r['result'], $beside, $drops, $w->unit('VMs/win')['states']], $w->log);
    }
    $w->close('usb write: one copy of a VM');
}

/** Cut off in the middle of a file: what was finished stays, the half one never has its name and begins again; a finished one damaged by the cut is found */
function testUsbWriteCutFile(): void
{
    if (($no = usbWriteNeeds()) !== '') {
        check("usb write: cut off in a file - not run here ($no)", true);
        return;
    }
    $w = new UsbWrite('cutfile', 600, ['keep' => '60 0 0', 'keep_vms' => '20'], USB_WRITE_VM);
    $w->src('mkdir -p backup/vms/win; echo "{\"disks\": []}" >backup/vms/win/manifest.json', 'maple/UnraidSecretaryOffice');
    $w->src('mkdir win', 'maple/domains');
    $w->src('echo p >p');
    $cut = fn (string $how, string $only, string $mid) => 'rsync() { if [[ "$1" == -aAXn || "$1" == -n || "$*" != *"' . $only . '/.uso/neu/" ]]; then command rsync "$@"; return; fi; local to="${@: -1}" i; command rsync --bwlimit=4000 "$@" & '
        . 'for ((i = 0; i < 200; i++)); do sleep 0.1; [[ -z "$(find "${to%neu/}weg-teil" -type f -name ".?-second*" -size +4000k 2>/dev/null)$(find "${to%neu/}weg-teil" -type f -name "*second*" -size +4000k 2>/dev/null)" ]] || break; done; ' . $mid . ' boom ' . $how . '; }';
    foreach (['kill', 'power'] as $how) {
        foreach (['VMs/win' => 'domains/win/', 'Shares/Fotos' => ''] as $unit => $in) {
            $w->src("head -c 5000000 /dev/urandom >win/a-first.img; head -c 30000000 /dev/urandom >win/b-second.img", 'maple/domains');
            $w->src('head -c 5000000 /dev/urandom >a-first; head -c 30000000 /dev/urandom >b-second');
            $s = $w->sums();
            $had = count($w->unit($unit)['states']);
            $ext = $in === '' ? '' : '.img';
            // (a power cut loses what was not synced: a checkpoint after the first file)
            $r = $w->night($cut($how, $unit, $how === 'power' ? 'sleep 3;' : ''), ['UB_FILES_CHECKPOINT' => 1], USB_WRITE_VM_ALL);
            // the disk as it is after the cut
            $look = trim($w->disk("cd 'Test/$unit/.uso'; stat -c '%s %i' neu/{$in}a-first$ext; [ -e neu/{$in}b-second$ext ] && { cmp -s neu/{$in}b-second$ext {$w->t}/src/maple/" . ($in ?: 'Fotos/') . "b-second$ext && echo whole || stat -c %s neu/{$in}b-second$ext; } || echo none; ls -A weg-teil | wc -l"));
            [$first, $second, $half] = explode("\n", $look) + ['', '', ''];
            $old = $in === '' && $had > 0 ? '30000000' : 'none';
            check("usb write: $unit cut off in a file ($how): the engine ended there; the first file is whole, the second not there under its name - or as the state before has it -, its half lies apart",
                !str_contains($r['out'], 'result=') && str_starts_with($first, '5000000 ') && $second === $old && (int) $half === 1, $look . $w->log);
            $w->same("usb write: ... $unit ($how)", $s);
            $r = $w->night('', [], USB_WRITE_VM_ALL);
            $src = $in === '' ? $w->diff("$unit/{$r['state']}", 'maple/Fotos') : trim($w->disk("cd '{$w->t}/src/maple/domains/win'; for f in *; do cmp \"\$f\" \"{$w->t}/look/Test/VMs/win/{$r['state']}/domains/win/\$f\"; done"));
            $u = $w->unit($unit);
            same("usb write: ... the next night goes on: the finished file stays the same one, the half one is copied from its start, nothing is left behind", ['ok', true, explode(' ', $first)[1] ?? '', '', $had + 1, []],
                [$r['result'], str_contains($r['out'], 'goes on where'), trim($w->disk("stat -c %i 'Test/$unit/{$r['state']}/{$in}a-first$ext'")), $src, count($u['states']), $u['rest']], $w->log);
        }
    }
    // a finished file that the cut damaged: right size, right time, other bytes
    $w->src('head -c 5000000 /dev/urandom >win/a-first.img; head -c 30000000 /dev/urandom >win/b-second.img', 'maple/domains');
    $bad = 'command dd if=/dev/zero of="${to}domains/win/a-first.img" bs=4096 count=9 seek=50 conv=notrunc status=none; command touch -r "$T/src/maple/domains/win/a-first.img" "${to}domains/win/a-first.img";';
    $w->night($cut('kill', 'VMs/win', $bad), [], USB_WRITE_VM_ALL);
    $r = $w->night('', [], USB_WRITE_VM_ALL);
    same('usb write: a finished file of the VM the cut damaged (its size and time are right): found, copied anew', ['ok', ''],
        [$r['result'], trim($w->disk("cmp {$w->t}/src/maple/domains/win/a-first.img Test/VMs/win/{$r['state']}/domains/win/a-first.img"))], $w->log);
    // cut off again and again: a VM's copy goes on however often, its finished file is never thrown away
    $w->src('head -c 5000000 /dev/urandom >win/a-first.img; head -c 30000000 /dev/urandom >win/b-second.img', 'maple/domains');
    $ino = [];
    for ($i = 0; $i < 5; $i++) {
        $w->night($cut('kill', 'VMs/win', ''), [], USB_WRITE_VM_ALL);
        $ino[] = trim($w->disk('stat -c %i Test/VMs/win/.uso/neu/domains/win/a-first.img'));
    }
    $r = $w->night('', [], USB_WRITE_VM_ALL);
    same('usb write: ... cut off five nights in a row: its finished file is copied once', [1, 'ok', $ino[0]], [count(array_unique($ino)), $r['result'], trim($w->disk("stat -c %i Test/VMs/win/{$r['state']}/domains/win/a-first.img"))], $w->log);
    // an unfinished copy of the kind before: cloned from a state, so with its blocks - never gone on with
    $w->night($cut('kill', 'VMs/win', ''), [], USB_WRITE_VM_ALL);
    $last = array_slice($w->unit('VMs/win')['states'], -1)[0] ?? '';
    $w->disk("cd Test/VMs/win/.uso && rm -rf neu weg-teil && cp -a --reflink=always ../$last neu && jq -c '.base = \"$last\"' neu.json >t && cat t >neu.json && rm t");
    $r = $w->night('', [], USB_WRITE_VM_ALL);
    same('usb write: an unfinished copy of a VM begun by an earlier version: dropped, the new state is a full copy', ['ok', true, 0, null],
        [$r['result'], str_contains($r['out'], 'begun anew as a full copy'), usbWriteShared($w, "VMs/win/$last/domains/win/a-first.img", "VMs/win/{$r['state']}/domains/win/a-first.img"), $w->record('VMs/win', $r['state'])['base'] ?? null], $w->log);
    $w->close('usb write: cut off in a file');
}

/** The room is looked at before a copy begins: a VM with all it takes, its holes not; a share with its changed files as a whole. Too little: no state goes for it */
function testUsbWriteRoomFirst(): void
{
    if (($no = usbWriteNeeds()) !== '') {
        check("usb write: the room first - not run here ($no)", true);
        return;
    }
    $w = new UsbWrite('roomfirst', 400, ['keep' => '60 0 0'], USB_WRITE_VM);
    $w->env = ['UB_FILES_ROOM' => 20000000];
    $w->src('mkdir -p backup/vms/win; echo "{\"disks\": []}" >backup/vms/win/manifest.json', 'maple/UnraidSecretaryOffice');
    $w->src('mkdir win; truncate -s 2G win/vdisk1.img; head -c 110000000 /dev/urandom | dd of=win/vdisk1.img bs=1M seek=700 conv=notrunc iflag=fullblock status=none', 'maple/domains');
    $w->src('echo 1 >p');
    $spy = 'eval "$(declare -f files_pass | sed "1s/files_pass/_fp/")"; files_pass() { echo "writes $FU_PATH"; _fp; }';
    $wrote = fn (array $r, string $unit): bool => (bool) preg_match('#^writes .*' . preg_quote($unit, '#') . '$#m', $r['out']);
    $n = [];
    foreach ([1, 2] as $i) {
        $n[$i] = $w->night($spy, [], USB_WRITE_VM_ALL);
    }
    same('usb write: a VM of 2 GB with 110 MB in it on a disk of 400 MB: its holes don\'t count, two copies fit', ['ok', 'ok', 2], [$n[1]['result'], $n[2]['result'], count($w->unit('VMs/win')['states'])], $w->log);
    $s = $w->sums();
    $w->src('echo 2 >p');
    $r = $w->night($spy, [], USB_WRITE_VM_ALL);
    preg_match('/item target_files_no_room .*unit=VMs\/win need=(\d+) free=(\d+)/', $r['out'], $m);
    same('usb write: the third copy does not fit beside the two: known before a byte of it is written, said with what it needs; no state goes for it, nothing half is left, the share is copied', ['warnings', ['target_files_no_room'], false, true, 2, [], ''],
        [$r['result'], $r['codes'], $wrote($r, 'VMs/win'), (int) ($m[1] ?? 0) >= 110000000 && (int) ($m[1] ?? 0) < 112000000, count($w->unit('VMs/win')['states']), $w->unit('VMs/win')['rest'], $w->diff("Shares/Fotos/{$r['state']}", 'maple/Fotos')], $w->log);
    $w->same('usb write: ... too little room for a VM', $s);
    $w->target(['keep' => '60 0 0', 'keep_vms' => '1']);
    $r = $w->night($spy, [], USB_WRITE_VM_ALL);
    same('usb write: ... one copy fewer, the user\'s word: the older one goes first, then it fits; the one before goes once the new one is complete', ['ok', 1, true], [$r['result'], count($w->unit('VMs/win')['states']), $wrote($r, 'VMs/win')], $w->log);
    $w->close('usb write: the room first, a VM');

    $w = new UsbWrite('roomshare', 300, ['keep' => '60 0 0']);
    $w->env = ['UB_FILES_ROOM' => 20000000];
    $w->src('head -c 120000000 /dev/urandom >image; head -c 50000000 /dev/urandom >still');
    $w->night($spy);
    $s = $w->sums();
    $w->src('printf X | dd of=image bs=1 seek=5000 conv=notrunc status=none');
    $r = $w->night($spy);
    preg_match('/item target_files_no_room .*unit=Shares\/Fotos need=(\d+)/', $r['out'], $m);
    same('usb write: one byte of a 120 MB file of a share changed, 100 MB free: it is written as a whole, so it does not fit - known before', [['target_files_no_room'], '120000000', false, 1], [$r['codes'], $m[1] ?? '', $wrote($r, 'Shares/Fotos'), count($w->unit('Shares/Fotos')['states'])], $w->log);
    $w->same('usb write: ... too little room for a share', $s);
    $w->close('usb write: the room first, a share');
}

/** Large files of a share that change every time are named, with how often in a row - and copied like everything else */
function testUsbWriteBig(): void
{
    if (($no = usbWriteNeeds()) !== '') {
        check("usb write: large files that change - not run here ($no)", true);
        return;
    }
    $w = new UsbWrite('bigfiles', 500, ['keep' => '60 0 0']);
    $w->env = ['UB_FILES_BIG' => 2000000];
    $w->src('mkdir db; head -c 3000000 /dev/urandom >"db/im age.img"; head -c 4000000 /dev/urandom >still; head -c 1000 /dev/urandom >small');
    $big = fn () => array_map(fn ($x) => [$x['path'] ?? null, $x['size'] ?? null, $x['n'] ?? null], $w->json('states.json')['units'][0]['big'] ?? []);
    $got = [];
    for ($i = 1; $i <= 4; $i++) {
        $r = $w->night();
        $got[] = [$big(), str_contains($r['out'], 'large files that change every time')];
        $w->src("printf '$i' | dd of='db/im age.img' bs=1 seek=1000 conv=notrunc status=none; echo $i >small; head -c 2500000 /dev/urandom >new$i");
    }
    $x = fn (int $n) => [['db/im age.img', 3000000, $n]];
    same('usb write: a large file that changes every time is counted, one that is new or stays is not; named from the third time on', [[[], false], [$x(1), false], [$x(2), false], [$x(3), true]], $got, $w->log);
    $w->night('rsync() { command rsync "$@"; [[ "$1" == -aAXn || "$1" == -n ]] || { sleep 1; boom kill; }; }');
    $r = $w->night();
    same('usb write: ... also when its copy was cut off and went on', [$x(4), 'ok', ''], [$big(), $r['result'], $w->diff("Shares/Fotos/{$r['state']}", 'maple/Fotos')], $w->log);
    $w->night();
    same('usb write: ... one night without a change: no longer named', [], $big(), $w->log);
    $w->close('usb write: large files that change');
}

/** Cut off (concept 4.4): the engine killed, or the power gone, at every step of a unit and of a delete - each time the older states are as they were and the next night is right */
function testUsbWriteCuts(): void
{
    if (($no = usbWriteNeeds()) !== '') {
        check("usb write: cuts - not run here ($no)", true);
        return;
    }
    $w = new UsbWrite('cuts', 500, ['keep' => '60 0 0']);
    $w->src('mkdir a z; for i in $(seq 1 40); do echo "a $i" >a/$i; echo "z $i" >z/$i; done; head -c 2000000 /dev/urandom >a/big; head -c 2000000 /dev/urandom >z/big; echo l >a/l1; ln a/l1 z/l2; ln a/l1 a/l3; touch -d "1970-01-01 UTC" a/7 z/7');
    // the copy in halves: «a» first, then - with a file damaged that has the right size and time, as a lost write leaves it - the cut
    $half = fn (string $how, string $mid = '') => 'rsync() { if [[ "$1" == -aAXn || "$1" == -n ]]; then command rsync "$@"; return; fi; local to="${@: -1}"; command rsync "${@:1:$#-2}" "--filter=- /z" "${@: -2}"; ' . $mid
        . ' dd if=/dev/zero of="${to}a/big" bs=1000 count=900 seek=500 conv=notrunc 2>/dev/null; command touch -r "$T/src/maple/Fotos/a/big" "${to}a/big"; printf "q 9\n" >"${to}a/9"; command touch -r "$T/src/maple/Fotos/a/9" "${to}a/9"; printf "x 7\n" >"${to}a/7"; command touch -d "1970-01-01 UTC" "${to}a/7"; boom ' . $how . '; }';
    $w->night();
    $n = 0;
    foreach (['kill', 'power'] as $how) {
        foreach ([
            'while it is cloned' => ['cp() { if [[ "$*" == *"/.uso/neu" ]]; then mkdir "${@: -1}"; command cp -a "${@: -2:1}/a" "${@: -1}/"; boom ' . $how . '; else command cp "$@"; fi; }', [], 0],
            'before the clone is called a copy' => ["files_sync() { [[ \"\$FL_PHASE\" == clone ]] && boom $how; return 1; }", [], 0],
            'while rsync writes, before a checkpoint' => [$half($how), [], 0],
            'while rsync writes, after a checkpoint' => [$half($how, 'sleep 4;'), ['UB_FILES_CHECKPOINT' => 1], 0],
            'after the sync, before its record' => ["cut_at _fl_commit _fl_put $how", [], 0],
            'its record there, not renamed' => ["cut_at _fl_commit 'mv -nT' $how", [], 0],
            'renamed, not synced' => ["cut_at _fl_commit 'sync -- \"' $how", [], 1],
            'made, the disk not let go' => ["cut_at files_unit 'files_look \"\$FU_DIR\" && files_prune' $how", [], 1],
        ] as $where => [$pre, $env, $made]) {
            $n++;
            $w->src("echo 'night $n' >a/night; echo 'z $n' >z/$n; rm -f z/l2; ln a/l3 z/l2; printf X | dd of=z/big bs=1 seek=$((RANDOM * 30)) conv=notrunc 2>/dev/null; head -c 1500000 /dev/urandom >a/big; echo 'q $n' >a/9");
            $s = $w->sums();
            $had = count($w->unit('Shares/Fotos')['states']);
            $r = $w->night($pre, $env);
            $u = $w->unit('Shares/Fotos');
            $now = count($u['states']);
            check("usb write: cut off ($how) $where: the engine really ended there", !str_contains($r['out'], 'result=') && !str_contains($r['out'], 'NO CUT'), $w->log);
            // renamed but not synced, the power gone: the rename may or may not have reached the disk - either is right
            check("usb write: ... no half state is a dated folder", $made ? $now === $had + 1 || ($how === 'power' && $now === $had) : $now === $had, json_encode($u));
            $w->same("usb write: ... $where ($how)", $s);
            $r = $w->night();
            $u = $w->unit('Shares/Fotos');
            if (str_contains($where, 'clone') || str_contains($where, 'rsync')) {
                same("usb write: ... a half clone is thrown away, a half copy goes on", str_contains($where, 'rsync'), str_contains($r['out'], 'goes on where an earlier run was cut off'), $w->log);
            }
            same("usb write: ... the next night is right and leaves nothing behind", ['ok', '', [], []], [$r['result'], $w->diff("Shares/Fotos/{$r['state']}", 'maple/Fotos'), $u['rest'], array_diff($u['states'], $u['records'])], $w->log);
            $w->same("usb write: ... and the night after it", $s);
        }
    }
    $w->close('usb write: cuts');
}

/** The deleter cut off, and an unfinished copy that does not become whole */
function testUsbWriteCutDeletes(): void
{
    if (($no = usbWriteNeeds()) !== '') {
        check("usb write: deletes cut off - not run here ($no)", true);
        return;
    }
    $w = new UsbWrite('cutdel', 400, ['keep' => '3 0 0']);
    $w->src('mkdir a; for i in $(seq 1 30); do echo "a $i" >a/$i; done; ln a/1 a/l');
    for ($i = 0; $i < 3; $i++) {
        $w->src("echo $i >a/night");
        $w->night();
    }
    foreach (['kill', 'power'] as $how) {
        foreach (['before its record goes' => "cut_at _fl_away 'rm -f' $how", 'half deleted' => "_fl_rm() { rm -f \"\$1\"/a/1*; boom $how; }"] as $where => $pre) {
            $w->src("echo '$how $where' >a/night");
            $s = $w->sums();
            $oldest = array_key_first($s);
            $r = $w->night($pre);
            $u = $w->unit('Shares/Fotos');
            check("usb write: a delete cut off ($how) $where: the engine ended there, the half-deleted one is no dated folder any more", !str_contains($r['out'], 'result=') && count(preg_grep('/^weg-/', $u['rest'])) === 1 || $how === 'power', $w->log . json_encode($u));
            $w->same("usb write: ... $where ($how)", $s, [$oldest]);
            $s2 = $w->sums();
            $r = $w->night();
            $u = $w->unit('Shares/Fotos');
            same('usb write: ... finished in the next run: three states, their records, nothing else', ['ok', '', 3, $u['states'], []], [$r['result'], $w->diff("Shares/Fotos/{$r['state']}", 'maple/Fotos'), count($u['states']), $u['records'], $u['rest']], $w->log);
            $w->same('usb write: ... the others', $s2, array_slice(array_keys($s2), 0, max(0, count($s2) - 2)));
        }
    }
    // three runs that did not finish, an older state there: the fourth begins anew from it
    $s = $w->sums();
    $cut = 'rsync() { command rsync "$@"; boom kill; }';
    foreach ([1, 2, 3] as $i) {
        $w->src("echo 'try $i' >a/t$i");
        $w->night($cut);
        $neu = json_decode($w->disk('cat Test/Shares/Fotos/.uso/neu.json'), true) ?: [];
        same("usb write: run $i that did not finish - counted in the copy's record, the first base kept", [$i, 'copy', array_key_last($s) === null ? null : basename((string) array_key_last($s))], [$neu['tries'] ?? null, $neu['phase'] ?? null, $neu['base'] ?? null]);
    }
    $r = $w->night();
    check('usb write: ... the fourth drops it and begins anew from the newest state', str_contains($r['out'], 'did not become whole in 3 runs') && $r['result'] === 'ok' && $w->diff("Shares/Fotos/{$r['state']}", 'maple/Fotos') === '', $w->log);
    $w->close('usb write: deletes');
    // ... a first copy has nothing to begin anew from: it goes on however often
    $w = new UsbWrite('first');
    $w->src('mkdir a; for i in $(seq 1 30); do echo "a $i" >a/$i; done');
    foreach ([1, 2, 3, 4] as $i) {
        $w->night($cut);
    }
    $r = $w->night();
    same('usb write: a first copy cut off four times is never dropped', [5, 'ok', ''], [str_contains($r['out'], 'try 5') ? 5 : 0, $r['result'], $w->diff("Shares/Fotos/{$r['state']}", 'maple/Fotos')], $w->log);
    $w->close('usb write: first copy');
}

/**
 * Review F4/W3: what a step's reading of the marker said is noted (state/target-<id>/marker.json, the desks go by it) and stays until
 * the marker is read again - a night without the disk, or with a disk that does not answer, leaves it. A disk refused by its marker
 * after the mount is said with a code of its own; nothing was written to it, so it is not synced - a dying disk is not waited for.
 */
function testUsbWriteMarkerWord(): void
{
    if (($no = usbWriteNeeds()) !== '') {
        check("usb write: marker word - not run here ($no)", true);
        return;
    }
    $w = new UsbWrite('mword');
    $w->src('mkdir a; for i in $(seq 1 5); do echo "a $i" >a/$i; done');
    $n1 = $w->night();
    $word = fn (): array => array_intersect_key($w->json('marker.json'), ['whose' => 1, 'server_id' => 1, 'name' => 1]);
    same('usb write marker word: a night that read the marker - noted: this server\'s, under its id', ['ok', ['whose' => 'mine', 'server_id' => $w->server(), 'name' => '']], [$n1['result'], $word()], $w->log);
    $before = $w->sums();
    $m = (array) json_decode(trim($w->disk('cat ' . TARGET_MARKER)), true);
    $put = fn (?array $x) => $w->disk($x === null ? 'rm -f ' . TARGET_MARKER : 'printf %s ' . shellQuote((string) json_encode($x)) . ' >' . TARGET_MARKER);
    $w->src('echo b >a/b');
    $got = [];
    foreach (['wrong_disk' => ['folder' => 'Other'] + $m, 'no_marker' => null, 'other_server' => ['server_id' => str_repeat('e', 16), 'server_name' => 'NewBox'] + $m] as $why => $x) {
        $put($x);
        $n = $w->night();
        $got[$why] = [$n['why'], $w->json('result.json')['why'] ?? null, array_values(array_intersect($n['codes'], ['target_wrong_disk', 'target_no_marker', 'target_other_server'])), $word()['whose'] ?? null, $word()['name'] ?? null];
    }
    same('usb write marker word: refused by its marker after the mount - each said with its own code, the reading noted (the server\'s name with it)',
        ['wrong_disk' => ['wrong_disk', 'wrong_disk', ['target_wrong_disk'], 'wrong_disk', ''], 'no_marker' => ['no_marker', 'no_marker', ['target_no_marker'], 'no_marker', ''],
         'other_server' => ['other_server', 'other_server', ['target_other_server'], 'other_server', 'NewBox']], $got, $w->log);
    // not plugged in: nothing read, the word stays
    unlink("{$w->t}/by-uuid/aaaa-0001");
    $w->night();
    $w->plug();
    $absent = $word();
    // the disk mounts, then its marker does not answer and every sync of its filesystem hangs (a dying disk): said at once, never waited for
    $pre = 'target_marker_check() { TGT_MARK_SEEN=""; TGT_MARK_NAME=""; TGT_OK[$1]="mount"; err "Target: its disk does not answer (stand-in)"; return 1; }; '
        . 'sync() { if [[ "$1" == -f && -n "${3:-}" && "$FL_DOING" == sync ]]; then exec sleep 300; fi; command sync "$@"; }';
    $t0 = hrtime(true);
    $n = $w->night($pre, ['UB_TGT_STILL' => 15]);
    $took = (int) ((hrtime(true) - $t0) / 1e9);
    same('usb write marker word: a night without the disk, and one whose disk did not answer, leave the word; the silent disk said with its code, not synced, not waited for',
        [['whose' => 'other_server', 'server_id' => $w->server(), 'name' => 'NewBox'], 'mount', true, true, ['whose' => 'other_server', 'server_id' => $w->server(), 'name' => 'NewBox']],
        [$absent, $n['why'], in_array('target_disk_silent', $n['codes'], true), $took < 12, $word()], "took $took s; " . $w->log);
    $w->same('usb write marker word: nothing written while refused', $before);
    $put($m);
    $n = $w->night();
    same('usb write marker word: its own marker again - written, noted as this server\'s', ['ok', 'mine'], [$n['result'], $word()['whose'] ?? null], $w->log);
    $w->close('usb write marker word');
}

/** Each step stalled, or refused by the disk: the run goes on, nothing half becomes a state, the next night is right */
function testUsbWriteRefused(): void
{
    if (($no = usbWriteNeeds()) !== '') {
        check("usb write: refused - not run here ($no)", true);
        return;
    }
    $w = new UsbWrite('refused', 400, ['keep' => '60 0 0'], "[share \"Fotos\"]\nmode = kopia\n[share \"Zwei\"]\nmode = kopia\n");
    $two = 'Fotos|maple|single Zwei|maple|single';
    $w->src('mkdir a; for i in $(seq 1 20); do echo "a $i" >a/$i; done');
    $w->src('head -c 50000 /dev/urandom >b', 'maple/Zwei');
    $w->night('', [], $two);
    $short = ['UB_FILES_DO' => 3, 'UB_FILES_READ' => 3, 'UB_TGT_STILL' => 3, 'UB_FILES_STALL' => 4];
    // the kernel says a lost write once: the same stand-in says no the first time it is asked and never again
    $once = fn (string $when) => 'sync() { if [[ "$1" == -f && ' . $when . ' && ! -e $T/said ]]; then : >$T/said; echo "Input/output error"; return 1; fi; command sync "$@"; }';
    // what => [pre, env, why, how many units got a state, words in the log, may the disk be unplugged afterwards]
    $cases = [
        'the clone stalls' => ['cp() { if [[ "$*" == *"/.uso/neu" ]]; then exec sleep 300; fi; command cp "$@"; }', $short, 'disk_error', 0, 'does not answer', true],
        'rsync stalls' => ['rsync() { exec sleep 300; }', $short, 'disk_error', 0, 'does not answer', true],
        'rsync stalls and can\'t be ended' => ['rsync() { exec sleep 301; }; files_end() { UB_LEFT_PID="$1"; target_left 125; return 1; }', $short, 'disk_error', 0, 'does not answer', false],
        'the sync before the commit stalls' => ['sync() { if [[ "$1" == -f && "$FL_PHASE" == "" && -n "$FU_PRINT" ]]; then exec sleep 300; fi; command sync "$@"; }', $short, 'disk_error', 0, 'does not answer', false],
        'the sync before the commit says no' => [$once('"$FL_PHASE" == ""'), [], 'disk_error', 0, 'did not keep', false],
        'the checkpoint\'s sync says no' => ['rsync() { command rsync "$@"; sleep 5; }; ' . $once('"$FL_PHASE" == copy'), ['UB_FILES_CHECKPOINT' => 1], 'disk_error', 0, 'did not keep', false],
        'the checkpoint stalls' => ['rsync() { command rsync "$@"; sleep 8; }; _fl_checkpoint() { exec sleep 300; }', ['UB_FILES_CHECKPOINT' => 1, 'UB_FILES_STALL' => 900] + $short, 'disk_error', 0, 'does not answer', false],
        'the room can\'t be asked (stat hangs)' => ['rsync() { sleep 4; command rsync "$@"; }; _fl_free() { [[ "$FL_PHASE" != copy ]] || exec sleep 300; stat -f -c "%S %b %a" -- "$1" >"$2"; echo none >>"$2"; }', $short, 'disk_error', 0, 'does not answer', true],
        'the room can\'t be asked, and the question can\'t be ended' => ['rsync() { sleep 4; command rsync "$@"; }; _ub_left_kill() { UB_LEFT_PID="$1"; return 125; }; _fl_free() { [[ "$FL_PHASE" != copy ]] || exec sleep 302; stat -f -c "%S %b %a" -- "$1" >"$2"; echo none >>"$2"; }', $short, 'disk_error', 0, 'does not answer', false],
        'the record can\'t be written' => ['eval "$(declare -f _fl_commit | sed "s#_fl_put #false \\&\\& _fl_put #")"', [], 'disk_error', 0, 'did not keep', false],
        'the rename does nothing and says 0' => ['mv() { if [[ "$*" == *"/.uso/neu "* ]]; then return 0; fi; command mv "$@"; }', [], 'disk_error', 0, 'did not keep', false],
        'the last sync of the step says no' => [$once('"$2" == -- && "$ST_TGT_CUR" == ""'), [], 'disk_error', 2, 'did not keep', false],
        'the sync before the unmount says no' => [$once('"$2" != --'), [], 'write', 2, 'could not write everything', false],
    ];
    $k = 0;
    foreach ($cases as $what => [$pre, $env, $why, $made, $words, $safe]) {
        $k++;
        @unlink("{$w->t}/said");
        $w->src("echo 'c $k' >a/c; echo 'c $k' >a/c$k");
        $w->src("echo $k >c", 'maple/Zwei');
        $s = $w->sums();
        $t0 = hrtime(true);
        $r = $w->night($pre, $env, $two);
        $took = (int) ((hrtime(true) - $t0) / 1e9);
        $n = count($w->sums()) - count($s);
        same("usb write: $what: the step ends, said, nothing half is a state", ['failed', $why, $made, true, true], [$r['result'], $r['why'], $n, str_contains($w->log, $words), $took < 90], "took $took s; " . $w->log);
        same("usb write: ... $what: «may be unplugged» is said and recorded only when it is proven", [$safe, $safe, true], [$w->json('disk.json')['safe_to_unplug'] ?? null, str_contains($r['out'], 'may be unplugged'), ($w->json('result.json')['result'] ?? null) === 'failed'], $w->log);
        check('usb write: ... it stays «not ended cleanly» for the next run', ($w->json('session.json')['open'] ?? null) === true, json_encode($w->json('session.json')));
        $w->same("usb write: ... $what", $s);
        $r = $w->night('', [], $two);
        $rest = [...$w->unit('Shares/Fotos')['rest'], ...$w->unit('Shares/Zwei')['rest']];
        same('usb write: ... the next night is right', ['ok', '', '', [], false], [$r['result'], $w->diff("Shares/Fotos/{$r['state']}", 'maple/Fotos'), $w->diff("Shares/Zwei/{$r['state']}", 'maple/Zwei'), $rest, $w->json('session.json')['open'] ?? null], $w->log);
        $w->same("usb write: ... $what, a night later", $s);
    }
    // a name already taken on the disk (a folder made by hand, or its record alone): the next free minute, never over it
    $s = $w->sums();
    $next = date('Y-m-d', (int) strtotime(substr((string) basename((string) array_key_last($s)), 0, 10) . ' +1 day'));
    $w->disk("mkdir -p Test/Shares/Fotos/{$next}_0300/mine; echo '{}' >Test/Shares/Fotos/.uso/{$next}_0301.json");
    $r = $w->night('', [], $two);
    $u = $w->unit('Shares/Fotos');
    same('usb write: the night\'s name is taken - the next free minute; what was there is untouched and never counts', ['ok', true, true, 'mine', ''],
        [$r['result'], in_array("{$next}_0302", $u['states'], true), in_array("{$next}_0300", $u['states'], true), trim($w->disk("ls Test/Shares/Fotos/{$next}_0300")), $w->diff("Shares/Fotos/{$next}_0302", 'maple/Fotos')], $w->log);
    $w->same('usb write: ... a name taken', $s);
    // the session can't be noted on the server: nothing on the disk is touched
    exec("rm -f {$w->t}/data/state/target-a0000001/session.json; mkdir -p {$w->t}/data/state/target-a0000001/session.json/x");
    $s = $w->sums();
    $r = $w->night('', [], $two);
    same('usb write: the session can\'t be noted on the server - nothing is written to the disk', ['failed', $s], [$r['result'], $w->sums()], $w->log);
    $w->close('usb write: refused');
}

/** The disk full: while it copies, before the step; fewer states free it; a first copy stays */
function testUsbWriteFull(): void
{
    if (($no = usbWriteNeeds()) !== '') {
        check("usb write: full - not run here ($no)", true);
        return;
    }
    $w = new UsbWrite('full', 400, ['keep' => '6 0 0'], "[share \"Fotos\"]\nmode = kopia\n[share \"Alt\"]\nmode = kopia\n[share \"Voll\"]\nmode = kopia\n");
    $env = ['UB_FILES_ROOM' => 41943040, 'UB_TGT_MIN_FREE_PCT' => 1];
    $w->src('head -c 2000000 /dev/urandom >x', 'maple/Alt');
    foreach ([1, 2, 3] as $i) {
        $w->src('head -c 40000000 /dev/urandom >big; echo ' . $i . ' >n');
        $w->night('', $env, $i === 1 ? 'Alt|maple|single Fotos|maple|single' : 'Fotos|maple|single');
    }
    $s = $w->sums();
    check('usb write: full: three states of 40 MB and one of another unit are there', count($s) === 4, json_encode($s) . $w->log);
    $w->settings("[share \"Fotos\"]\nmode = kopia\n[share \"Voll\"]\nmode = kopia\n");
    // 220 MB new with 190 MB free, and nobody saw it before (files that grow while they are copied): the loop ends it below 40 MB
    $blind = 'files_fits() { :; }; ';
    $w->src('head -c 220000000 /dev/urandom >big; echo 4 >n');
    $w->src('head -c 10000000 /dev/urandom >v', 'maple/Voll');
    $r = $w->night($blind . 'rsync() { command rsync --bwlimit=40000 "$@"; }', $env, 'Fotos|maple|single');
    $u = $w->unit('Shares/Fotos');
    same('usb write: the disk gets full while it copies - ended in time, the unit has no new state, its unfinished copy is deleted, the older states stay; the room is back, so the disk is not called full', ['failed', 'yes', 3, []],
        [$r['result'], $r['why'], count($u['states']), $u['rest']], $w->log);
    check('usb write: ... in time is: before a write was refused, the reserve was not needed', !str_contains($w->log, 'No space left') && !str_contains($r['out'], 'reserve kept for deleting is used') && trim($w->disk('ls -A | grep -c reserve')) === '1', $w->log);
    check('usb write: ... the message names what is no longer backed up and still on it', (bool) preg_match('/item target_files_no_room .*unit=Shares\/Fotos need=\d+ free=\d+ room=41943040 gone=Shares\/Alt/', $r['out']), $r['out']);
    $w->same('usb write: ... full', $s);
    // really full (no look in time): the writes themselves fail
    $again = fn () => @unlink("{$w->t}/data/state/target-a0000001/noroom.json");       // it did not fit the night before: not tried (testUsbWriteTooBig)
    $again();
    $r = $w->night($blind . 'rsync() { command rsync "$@"; }', ['UB_FILES_ROOM' => 0, 'UB_ARRAY_LOOK' => 60, 'UB_TGT_MIN_FREE_PCT' => 1], 'Fotos|maple|single');
    same('usb write: full to the last block - the same', ['failed', 'yes', 3, []], [$r['result'], $r['why'], count($w->unit('Shares/Fotos')['states']), $w->unit('Shares/Fotos')['rest']], $w->log);
    $w->same('usb write: ... to the last block', $s);
    check('usb write: ... the writes were refused; the half file went first, so deleting the rest needed no reserve', str_contains($w->log, 'No space left') && trim($w->disk('ls -A | grep -c reserve')) === '1', $w->log);
    // rsync's own «no space» is lost, as 3.5.2 does it on a fast disk (the small record beside the copy still finds room)
    $again();
    $r = $w->night($blind . 'rsync() { command rsync "$@" 2>/dev/null; local rc=$?; (( rc == 0 )) || { echo "rsync: [sender] write error: Broken pipe (32)" >&2; echo "rsync error: error in socket IO (code 10) at io.c(967) [sender=3.5.2]" >&2; rc=10; }; return $rc; }; _fl_checkpoint() { :; }', ['UB_FILES_ROOM' => 0, 'UB_ARRAY_LOOK' => 60, 'UB_TGT_MIN_FREE_PCT' => 1], 'Fotos|maple|single');
    same('usb write: ... and rsync only says «Broken pipe»: it did not fit, nothing about a broken disk', ['failed', 'yes', ['target_files_no_room'], []], [$r['result'], $r['why'], $r['codes'], $w->unit('Shares/Fotos')['rest']], $w->log);
    $w->same('usb write: ... Broken pipe', $s);
    // no room for the record of a copy that stays; the same words from a sync are a lost write
    foreach (['cat: write error' => ['yes', ['target_files_no_room']], "sync: error syncing 'x'" => ['disk_error', ['target_files_incomplete', 'target_files_sync']]] as $says => $want) {
        $again();
        $r = $w->night($blind . 'rsync() { command rsync --max-size=1 "$@"; echo "rsync: something new" >&2; return 5; }; _fl_checkpoint() { echo "' . $says . ': No space left on device" >&2; return 1; }', ['UB_FILES_ROOM' => 0, 'UB_TGT_MIN_FREE_PCT' => 1], 'Fotos|maple|single');
        $codes = $r['codes'];
        sort($codes);
        same("usb write: ... the copy's record can't be written ($says)", ['failed', ...$want], [$r['result'], $r['why'], $codes], $w->log);
        $w->same("usb write: ... no record ($says)", $s);
    }
    // the room is short before the step: nothing is begun - and with fewer states the same run frees it and goes on
    // (engine 2.99.12: short is hardly more than the line a copy stops at, no longer twice that - testUsbWriteLow)
    $short = ['UB_FILES_ROOM' => 185000000, 'UB_TGT_MIN_FREE_PCT' => 1];
    $w->src('head -c 30000000 /dev/urandom >big');
    $r = $w->night('', $short, 'Fotos|maple|single');
    same('usb write: no room before the step - nothing copied, nothing deleted', ['failed', 'full', count($s)], [$r['result'], $r['why'], count($w->sums())], $w->log);
    $w->same('usb write: ... no room before', $s);
    $w->target(['keep' => '1 0 0']);
    $r = $w->night('', $short, 'Fotos|maple|single');
    same('usb write: ... the numbers lowered: the next run deletes first, has the room and goes on', ['ok', '', true], [$r['result'], $w->diff("Shares/Fotos/{$r['state']}", 'maple/Fotos'), count($w->unit('Shares/Fotos')['states']) <= 2], $w->log);
    // a first copy on a full disk stays when it is the only unit that writes: nobody else needs the room (Fotos is nowhere tonight: held)
    $w->disk('fallocate -l 100M fill');
    $w->src('head -c 190000000 /dev/urandom >v', 'maple/Voll');
    $r = $w->night('rsync() { command rsync --bwlimit=40000 "$@"; }', $env, 'Voll|maple|single');
    $rest = $w->unit('Shares/Voll');
    // (XFS takes room ahead for a file that grows and gives it back: whether the disk is still below the limit afterwards is chance)
    same('usb write: a first copy that did not fit stays, unfinished and no dated folder', ['failed', true, [], ['neu', 'neu.json']],
        [$r['result'], $r['why'] === 'full' || ($r['why'] === 'yes' && array_values(array_diff($r['codes'], ['target_files_held'])) === ['target_files_no_room']), $rest['states'], $rest['rest']], $w->log);
    $w->disk('rm fill');
    $w->src('rm v; head -c 1000000 /dev/urandom >v', 'maple/Voll');
    $r = $w->night('', $env, 'Voll|maple|single Fotos|maple|single');
    same('usb write: ... and goes on once there is room', ['ok', ''], [$r['result'], $w->diff("Shares/Voll/{$r['state']}", 'maple/Voll')], $w->log);
    // a disk that somebody filled to the last block: XFS refuses the rename every delete begins with - the reserve is for that
    $w->target(['keep' => '9 0 0']);
    foreach ([1, 2, 3] as $i) {
        $w->src("head -c 20000000 /dev/urandom >big; echo $i >n");
        $r = $w->night('', $env, 'Voll|maple|single Fotos|maple|single');
    }
    check('usb write: ... a run with room makes the reserve again', $r['result'] === 'ok' && trim($w->disk('ls -A | grep -c reserve')) === '1', $w->log);
    $s = $w->sums();
    $had = count($w->unit('Shares/Fotos')['states']);
    $w->target(['keep' => '3 0 0']);
    $fill = $w->disk("dd if=/dev/zero of=fill bs=1M 2>/dev/null; dd if=/dev/zero of=fill2 bs=4k 2>/dev/null; mv -nT Test/Shares/Fotos/.uso Test/Shares/Alt/.uso/xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx 2>&1");
    $r = $w->night('', $env, 'Voll|maple|single Fotos|maple|single');
    $w->disk('rm -f fill fill2');
    same('usb write: the disk filled to the last block by somebody (a rename is refused): the retention still deletes, with the reserve', [1, 1, true, true, 'full'],
        [preg_match('/No space left/', $fill), preg_match('/reserve kept for deleting is used/', $r['out']), count($w->unit('Shares/Fotos')['states']) === 3, $had > 3, $r['why']], $fill . $w->log);
    $f = array_values(array_filter(array_keys($s), fn ($d) => str_contains($d, '/Fotos/')));
    $v = array_values(array_filter(array_keys($s), fn ($d) => str_contains($d, '/Voll/')));
    $w->same('usb write: ... the others', $s, [...array_slice($f, 0, -3), ...array_slice($v, 0, -3)]);
    $w->close('usb write: full');
}

/** 2.99.12 (review S2): a disk taken over whose retention nobody has said yet - no state of it is deleted, whatever the numbers; said, then as always */
function testUsbWriteKeepAsked(): void
{
    if (($no = usbWriteNeeds()) !== '') {
        check("usb write: the retention not said yet - not run here ($no)", true);
        return;
    }
    $w = new UsbWrite('keepask', 400, ['keep' => '9 0 0']);
    foreach ([1, 2, 3] as $i) {
        $w->src("echo $i >a");
        $w->night();
    }
    $s = $w->sums();
    $ask = "{$w->t}/data/state/target-" . UsbWrite::ID . '/keep-ask.json';
    $put = fn (string $uuid) => file_put_contents($ask, json_encode(['v' => 1, 'id' => UsbWrite::ID, 'fs_uuid' => $uuid, 'time' => 1]));
    $w->target(['keep' => '1 0 0']);
    $put('AAAA-0001');
    $w->src('echo 4 >a');
    $r = $w->night();
    same('usb write: taken over, nobody has said how long its states stay - a new state, none deleted, said in the log', ['ok', 4, true], [$r['result'], count($w->unit('Shares/Fotos')['states']), str_contains($r['out'], 'its retention is not confirmed yet')], $w->log);
    $w->same('usb write: ... the retention not said yet', $s);
    file_put_contents($ask, 'half a fi');
    $r = $w->night();
    same('usb write: ... a question that can\'t be read is one', ['ok', 5], [$r['result'], count($w->unit('Shares/Fotos')['states'])], $w->log);
    $put('bbbb-0009');                       // another disk's: not this one's
    $r = $w->night();
    same('usb write: ... said, or another disk\'s question: the retention deletes as always', ['ok', true, false], [$r['result'], count($w->unit('Shares/Fotos')['states']) <= 2, str_contains($r['out'], 'not confirmed yet')], $w->log);
    // N4: every warning about its room says that first - low, tight, full, and a unit too big for it
    $ways = function (string $out): array {
        preg_match_all('/^item (target_\w+) .* ask=(\w*)$/m', $out, $m, PREG_SET_ORDER);
        return array_map(fn ($x) => [$x[1], $x[2]], $m);
    };
    $free = (int) $w->disk('echo $(( $(stat -f -c "%a*%S" .) ))');
    foreach (['low' => [$free - 60000000, 60, 'target_files_low'], 'tight' => [(int) ($free / 1.5), 1, 'target_files_tight'], 'full' => [$free + 20000000, 1, 'target_full']] as $what => [$room, $pct, $code]) {
        foreach (['aaaa-0001' => 'yes'] + ($what === 'low' ? ['bbbb-0009' => ''] : []) as $uuid => $ask) {
            $put($uuid);
            @unlink("{$w->t}/data/state/target-" . UsbWrite::ID . '/told.json');
            $w->src('head -c ' . ($what === 'low' ? 10 : 200000000) . ' /dev/urandom >big');
            $r = $w->night('', ['UB_FILES_ROOM' => $what === 'low' ? 10000000 : $room, 'UB_TGT_MIN_FREE_PCT' => $what === 'low' ? 95 : 1]);
            same("usb write: ... the disk $what, its retention " . ($ask ? 'not said yet: the warning says so first' : 'said: as always'), [[$code, $ask], $ask === 'yes'],
                [$ways($r['out'])[0] ?? null, str_contains($r['out'], 'First set how long its states stay')], $r['out'] . $w->log);
        }
    }
    $w->close('usb write: the retention not said yet');
}

/**
 * 2.0.4 (review N1): what a disk loses when it comes back. This server writes it with few states and takes it out of its targets; another one
 * takes it over and keeps far more; this one takes it back - Mr. Restori's own click on the real disk each time, then the engine: no state
 * goes until the retention is said, also when the target never left targets.ini. A disk nobody else wrote to: its old numbers, which delete
 */
function testUsbWriteKeepBack(): void
{
    if (($no = usbWriteNeeds()) !== '') {
        check("usb write: a disk taken back - not run here ($no)", true);
        return;
    }
    $saved = $GLOBALS['rs'];
    $writer = $GLOBALS['backupFilesWriter'] ?? null;
    $GLOBALS['backupFilesWriter'] = true;
    try {
        foreach (['another server had it meanwhile' => [true, false], 'another server had it, the target never left here' => [true, true], 'nobody else wrote there' => [false, false]] as $what => [$other, $stays]) {
            $w = new UsbWrite('keepback', 400, ['keep' => '9 0 0']);
            $t = $w->t;
            foreach (['usb/data/restore', 'usb/root', 'usb/looks'] as $d) {
                mkdir("$t/$d", 0700, true);
            }
            file_put_contents("$t/usb/none.ini", '');
            $dev = basename($w->dev);
            $GLOBALS['rs'] = array_merge($saved, ['data' => "$t/usb/data/restore", 'job_file' => "$t/usb/data/restore-job.json", 'targets_file' => "$t/data/targets.ini", 'target_ctx' => ['root' => "$t/usb/root", 'look_root' => "$t/usb/looks",
                'uuid_dir' => "$t/by-uuid", 'var_ini' => "$t/var.ini", 'state' => "$t/data/state", 'disks_ini' => "$t/usb/none.ini", 'devs_ini' => "$t/usb/none.ini",
                'lsblk' => (string) json_encode(['blockdevices' => [['name' => 'sdx', 'path' => '/dev/sdx', 'type' => 'disk', 'tran' => 'usb', 'size' => 4000000000000, 'rm' => false, 'model' => 'Elements', 'serial' => 'S9',
                    'children' => [['name' => $dev, 'path' => $w->dev, 'type' => 'part', 'fstype' => 'xfs', 'label' => 'USO-7e57', 'uuid' => 'aaaa-0001', 'mountpoint' => null]]]]])]]);
            $ctx = $GLOBALS['rs']['target_ctx'];
            unset($GLOBALS['rs']['target_open'], $GLOBALS['rs']['target_keep'], $GLOBALS['rs']['files_held'], $GLOBALS['rs']['files_seen'], $GLOBALS['rs']['files_req']);
            $adopt = function (): mixed {
                clearstatcache(true);
                try {
                    return rsfAdopt(['disk' => 'aaaa-0001', 'confirm' => true, 'how' => 'replace', 'name' => 'Open disk'])['keep_ask'];
                } catch (Problem $p) {
                    return $p->key;
                } finally {
                    rsfReleaseAll();
                }
            };
            $nights = function (int $n) use ($w): array {
                for ($r = []; $n > 0; $n--) {
                    $w->src('date +%N >a');
                    $r = $w->night();
                }
                return $r;
            };
            $be = function (string $guid, string $from, string $to) use ($t): void {          // the other server: its id, its notes
                file_put_contents("$t/var.ini", "mdState=\"STARTED\"\nfsState=\"Started\"\nregGUID=\"$guid\"\n");
                rename("$t/data/state", "$t/data/state-$from");
                is_dir("$t/data/state-$to") ? rename("$t/data/state-$to", "$t/data/state") : mkdir("$t/data/state", 0755);
            };
            $nights($other ? 1 : 2);
            $w->target(['keep' => '1 0 0', 'keep_vms' => '2']);
            if (!$stays) {
                backupTargetKeepNote(UsbWrite::ID, backupReadTargets("$t/data/targets.ini")[UsbWrite::ID], $ctx);
                backupTargetDrop(UsbWrite::ID, "$t/data/targets.ini");
            }
            $b = null;
            if ($other) {
                $mine = (string) file_get_contents("$t/data/targets.ini");
                $be('9999-5678-abcd-0123456789AB', 'a', 'b');
                file_put_contents("$t/data/targets.ini", '');
                $b = $adopt();
                backupTargetKeepAsked(UsbWrite::ID, 'aaaa-0001', $ctx, false);
                $w->target(['keep' => '30 0 0']);
                $nights(2);
                $be('1234-5678-abcd-0123456789AB', 'b', 'a');
                file_put_contents("$t/data/targets.ini", $mine);
            }
            $s = $w->sums();
            $asked = $adopt();
            $r = $nights(1);
            $now = count($w->unit('Shares/Fotos')['states']);
            if ($other) {
                same("usb write back: $what - asked, the next run writes and deletes nothing", [true, 3, true, 'ok', 4], [$b, count($s), $asked, $r['result'], $now], $w->log);
                $w->same("usb write back: $what", $s);
                backupTargetKeepAsked(UsbWrite::ID, 'aaaa-0001', $ctx, false);
                $w->target(['keep' => '1 0 0']);
                $nights(1);
                same("usb write back: $what - … said, the retention deletes again", true, count($w->unit('Shares/Fotos')['states']) <= 2, $w->log);
            } else {
                same("usb write back: $what - its old numbers, unasked, and the next run deletes by them", [2, false, 'ok', true], [count($s), $asked, $r['result'], $now <= 2], $w->log . json_encode($now));
            }
            $w->close("usb write back: $what");
        }
    } finally {
        rsfReleaseAll();
        $GLOBALS['rs'] = $saved;
        $GLOBALS['backupFilesWriter'] = $writer;
        if ($writer === null) {
            unset($GLOBALS['backupFilesWriter']);
        }
    }
}

/** 2.99.12: while a state is cloned the room is looked at as well - a tree of long names and links takes more than was reckoned */
function testUsbWriteCloneRoom(): void
{
    if (($no = usbWriteNeeds()) !== '') {
        check("usb write: the room while cloning - not run here ($no)", true);
        return;
    }
    $w = new UsbWrite('cloneroom', 400, ['keep' => '9 0 0']);
    $w->src('head -c 1000000 /dev/urandom >a; echo 1 >n');
    $w->night();
    $s = $w->sums();
    $w->src('echo 2 >n');
    // a clone that takes 20 MB a second more than anybody reckoned; about 310 MB are free on such a disk, 200 always stay
    $grow = 'cp() { if [[ "$*" == *--reflink=always*" -T "* ]]; then command cp "$@" || return 1; local i; for i in {1..12}; do head -c 20000000 /dev/urandom >"${@: -1}/fill$i" || return 1; sleep 1; done; echo end >"$T/clone-end"; else command cp "$@"; fi; }';
    $r = $w->night($grow, ['UB_FILES_ROOM' => 200000000, 'UB_TGT_MIN_FREE_PCT' => 1]);
    same('usb write: a clone that takes more than was reckoned - ended while the room that always stays free is still there, not at its end; no new state, the unfinished one gone',
        ['failed', 'yes', ['target_files_tight'], false, 1, []], [$r['result'], $r['why'], $r['codes'], is_file("{$w->t}/clone-end"), count($w->unit('Shares/Fotos')['states']), $w->unit('Shares/Fotos')['rest']], $w->log);
    $w->same('usb write: ... the room while cloning', $s);
    @unlink("{$w->t}/data/state/target-" . UsbWrite::ID . '/noroom.json');
    $r = $w->night();
    same('usb write: ... the next night as always', ['ok', ''], [$r['result'], $w->diff("Shares/Fotos/{$r['state']}", 'maple/Fotos')], $w->log);
    $w->close('usb write: the room while cloning');
}

/** .uso-reserve: deleted by the user, something else of that name; counted in the room whether it is there or not; said in the disk's own text */
function testUsbWriteReserve(): void
{
    if (($no = usbWriteNeeds()) !== '') {
        check("usb write: the reserve - not run here ($no)", true);
        return;
    }
    $w = new UsbWrite('reserve', 400, ['keep' => '9 0 0']);
    $w->src('echo a >a');
    file_put_contents("{$w->t}/mine", "mine\n");
    $r = $w->night();
    $is = 'stat -c "%F %s %b %B" .uso-reserve';
    $whole = function () use ($w, $is): bool {
        return preg_match('/^regular file 16777216 (\d+) (\d+)$/', trim($w->disk($is)), $m) === 1 && (int) $m[1] * (int) $m[2] >= 16777216;
    };
    check('usb write: the first night puts the reserve on the disk, 16 MB that really take their room', $r['result'] === 'ok' && $whole(), $w->disk($is) . $w->log);
    $txt = $w->disk('cat LIES*');
    same('usb write: the disk\'s own text says what it is, in both languages', [true, true], [str_contains($txt, '".uso-reserve" (16 MB) enthaelt nichts'), str_contains($txt, '".uso-reserve" (16 MB) holds nothing')], $txt);
    $made = ['deleted by the user' => 'rm .uso-reserve', 'empty (cut off while it was made)' => ': >.uso-reserve', 'without its blocks (a disk copied file by file)' => 'rm .uso-reserve; truncate -s 16777216 .uso-reserve'];
    foreach ($made as $what => $do) {
        $w->disk($do);
        $s = $w->sums();
        $r = $w->night();
        check("usb write: the reserve $what - the night is ok and it is there again", $r['result'] === 'ok' && $whole(), $w->disk($is) . $w->log);
        $w->same("usb write: ... the reserve $what", $s);
    }
    // the numbers are the same with it and without it
    $r = $w->night('eval "$(declare -f files_prune | sed "1s/.*/real_prune()/")"; files_prune() { sync -f "$FL_MP"; files_free; echo "with $FL_AVAIL"; command rm -f "$FL_MP/.uso-reserve"; sync -f "$FL_MP"; sleep 1; files_free; echo "without $FL_AVAIL"; real_prune "$@"; }');
    $with = preg_match('/^with (\d+)/m', $r['out'], $m) ? (int) $m[1] : 0;
    $without = preg_match('/^without (\d+)/m', $r['out'], $m) ? (int) $m[1] : 9;
    check('usb write: the room on the disk is the same number with the reserve and without it', $with > 100000000 && abs($with - $without) < 1000000, "$with $without" . $w->log);
    // something of the user's with that name: never touched, never followed, the night is ok - also when the disk is full and it would be used
    $theirs = ['a link to a file on the server' => "ln -s {$w->t}/mine .uso-reserve", 'a link to nowhere' => "ln -s {$w->t}/nowhere .uso-reserve", 'a folder' => 'mkdir .uso-reserve; echo mine >.uso-reserve/mine', 'another file' => 'echo mine >.uso-reserve'];
    foreach ($theirs as $what => $do) {
        $w->disk("rm -rf .uso-reserve; $do");
        $look = 'stat -c "%F %i %s %Y %N" .uso-reserve; cat .uso-reserve/mine .uso-reserve 2>/dev/null';
        $had = $w->disk($look);
        $r = $w->night();
        $r2 = $w->night('eval "$(declare -f files_prune | sed "1s/.*/real_prune()/")"; files_prune() { files_write _fl_reserve_use "$FL_MP/$UB_FILES_RESERVE"; echo "use $?"; real_prune "$@"; }');
        same("usb write: $what has the reserve's name - the nights are ok, said, it is as it was, also when the reserve is asked for", ['ok', 'ok', true, true, $had, "mine\n", false],
            [$r['result'], $r2['result'], str_contains($r['out'], 'something else has the name'), str_contains($r2['out'], 'use 1'), $w->disk($look), (string) file_get_contents("{$w->t}/mine"), file_exists("{$w->t}/nowhere")], $w->log);
    }
    $w->close('usb write: the reserve');
}

/** The run ends inside the step: array stop, a stop by hand, the disk pulled; a copy a killed engine left behind; the array stop's hook */
function testUsbWriteStops(): void
{
    if (($no = usbWriteNeeds()) !== '') {
        check("usb write: stops - not run here ($no)", true);
        return;
    }
    $w = new UsbWrite('stops', 400, ['keep' => '60 0 0'], "[share \"Fotos\"]\nmode = kopia\n[share \"Zwei\"]\nmode = kopia\n");
    $two = 'Fotos|maple|single Zwei|maple|single';
    $w->src('mkdir a; for i in $(seq 1 40); do head -c 300000 /dev/urandom >a/$i; done');
    $w->src('echo b >b', 'maple/Zwei');
    $w->night('', [], $two);
    $slow = 'rsync() { if [[ "$1" == -n || "$*" != *Fotos* ]]; then command rsync "$@"; else WHEN command rsync --bwlimit=3000 "$@"; fi; }';
    $while = fn (string $when) => str_replace('WHEN', "( sleep 3; $when ) 7>&- &", $slow);
    $stopping = 'sed -i "s/Started\"$/Stopping\"/" "$T/var.ini"';
    $gone = 'command rm "$T/by-uuid/aaaa-0001" "$T/sys/' . basename($w->dev) . '"';
    $cases = [
        // [pre, result, why, the disk may be unplugged, the copy that stays is clean, the session closed]
        'the array is stopped while it copies' => [$while($stopping), 'aborted', 'yes', false, true, false],
        'stopped by hand while it copies' => [$while('kill -TERM "$ENGINE"'), 'aborted', 'yes', true, true, true],
        // slower: what is read from the server's memory would go on for minutes - the look ends it, not rsync's own end
        'the disk is pulled while it copies' => [str_replace('bwlimit=3000', 'bwlimit=100', $while($gone)), 'failed', 'yanked', false, false, false],
        // in the middle of something short: ended, never left to go on beside what comes next, and nobody knows what it did
        'stopped by hand in the middle of the commit' => ['eval "$(declare -f _fl_commit | sed "1s/.*/real_commit()/")"; _fl_commit() { [[ "$*" == *Fotos* ]] || { real_commit "$@"; return; }; kill -TERM "$ENGINE"; exec sleep 300; }', 'aborted', 'yes', false, false, false],
        'the array is stopped while the disk is written out' => ['sync() { if [[ "$1" == -f && "$FL_PHASE" == "" && -n "$FU_PRINT" && "$FU_DIR" == *Fotos ]]; then ' . $stopping . '; exec sleep 300; fi; command sync "$@"; }', 'aborted', 'yes', false, false, false],
        'stopped by hand while a checkpoint\'s sync goes on that then says no' => [$while('kill -TERM "$ENGINE"') . '; _fl_checkpoint() { [[ "$2" == *Fotos* ]] || return 0; sleep 6; return 1; }', 'failed', 'disk_error', false, false, false],
    ];
    foreach ($cases as $what => [$pre, $result, $why, $unplug, $clean, $closed]) {
        $w->src('for i in $(seq 1 40); do head -c 300000 /dev/urandom >a/$i; done');
        $s = $w->sums();
        $t0 = hrtime(true);
        $r = $w->night($pre, str_contains($what, 'checkpoint') ? ['UB_FILES_CHECKPOINT' => 1] : [], 'Zwei|maple|single Fotos|maple|single');
        $took = (int) ((hrtime(true) - $t0) / 1e9);
        file_put_contents("{$w->t}/var.ini", "mdState=\"STARTED\"\nfsState=\"Started\"\nregGUID=\"1234-5678-abcd-0123456789AB\"\n");
        $w->plug();
        $neu = json_decode($w->disk('cat Test/Shares/Fotos/.uso/neu.json'), true) ?: [];
        same("usb write: $what: ended within seconds, the disk let go, what arrived is kept", [$result, $why, 0, true, $unplug, $clean, $closed, 'copy'],
            [$r['result'], $r['why'], $r['left'], $took < 45, $w->json('disk.json')['safe_to_unplug'] ?? null, $neu['clean'] ?? null, ($w->json('session.json')['open'] ?? null) === false, $neu['phase'] ?? null], "took $took s; " . $w->log);
        same("usb write: ... $what: «may be unplugged» is said only then, and nothing of it still runs", [$unplug, ''], [str_contains($r['out'], 'may be unplugged'), trim((string) shell_exec('flock -n ' . shellQuote("{$w->t}/data/state/target-a0000001/writer") . ' true || echo held'))], $w->log);
        $w->same("usb write: ... $what", $s);
        $r = $w->night('', [], $two);
        same('usb write: ... the next night goes on there and is right', ['ok', '', true], [$r['result'], $w->diff("Shares/Fotos/{$r['state']}", 'maple/Fotos'), str_contains($r['out'], 'goes on where')], $w->log);
        $w->same("usb write: ... $what, a night later", $s);
    }
    // pulled while the base is cloned: it is cp that says no, not rsync
    $w->src('echo clone >a/clone');
    $s = $w->sums();
    $r = $w->night('cp() { if [[ "$*" == *reflink=always*Fotos* ]]; then ' . $gone . '; echo "cp: error reading: Input/output error" >&2; return 1; fi; command cp "$@"; }', [], $two);
    $one = array_column($w->json('states.json')['units'] ?? [], 'last', 'dir')['Shares/Fotos'] ?? [];
    $w->plug();
    same('usb write: the disk is pulled while it clones: said once, for the disk', ['failed', 'yanked', [], 'yanked'], [$r['result'], $r['why'], array_values(array_diff($r['codes'], ['target_yanked'])), $one['code'] ?? null], $w->log);
    // ... and right after the clone: the first that says no is the record beside it
    $r = $w->night('cp() { command cp "$@"; local rc=$?; [[ "$*" != *reflink=always*Fotos* ]] || : >"$T/cloned"; return $rc; }; eval "$(declare -f _fl_put | sed "1s/.*/real_put()/")"; _fl_put() { [[ -e "$T/cloned" && "$*" == *Fotos* ]] || { real_put "$@"; return; }; command rm "$T/cloned"; '
        . $gone . '; echo "rm: cannot remove: Input/output error" >&2; return 1; }', [], $two);
    $last = array_column($w->json('states.json')['units'] ?? [], 'last', 'dir')['Shares/Fotos'] ?? [];
    $w->plug();
    same('usb write: ... right after the clone, its record can\'t be written: the same', ['failed', 'yanked', [], 'yanked'], [$r['result'], $r['why'], array_values(array_diff($r['codes'], ['target_yanked'])), $last['code'] ?? null], $w->log);
    $w->same('usb write: ... pulled while it clones', $s);
    $r = $w->night('', [], $two);
    same('usb write: ... the next night is right', ['ok', ''], [$r['result'], $w->diff("Shares/Fotos/{$r['state']}", 'maple/Fotos')], $w->log);
    // udev takes the disk's link away for a moment, right before the commit: the disk is still there
    $w->src('echo link >a/link');
    $r = $w->night('rsync() { command rsync "$@"; local rc=$?; [[ "$*" == *Shares/Fotos/* ]] || return $rc; command rm -f "$T/by-uuid/aaaa-0001"; ( sleep 1.5; ln -s ' . $w->dev . ' "$T/by-uuid/aaaa-0001" ) >/dev/null 2>&1 7>&- & return $rc; }', ['UB_TGT_GONE_CONFIRM' => 6], $two);
    $w->plug();
    same('usb write: the disk\'s link gone for a moment - no pulled disk, the night is whole', ['ok', ''], [$r['result'], $w->diff("Shares/Fotos/{$r['state']}", 'maple/Fotos')], $w->log);
    // only the engine is killed: its rsync goes on writing. The next run ends that one first and says so - two never write in one copy
    $w->src('for i in $(seq 1 40); do head -c 300000 /dev/urandom >a/$i; done');
    $s = $w->sums();
    // (12 MB at 300 KB/s: at 3000 its rsync was done a second after the kill, on a busy server before the next run came to end it)
    $w->night(str_replace(['WHEN', 'bwlimit=3000'], ['( sleep 3; kill -9 "$ENGINE" ) 7>&- &', 'bwlimit=300'], $slow));
    $lock = "{$w->t}/data/state/target-a0000001/writer";
    $held = trim((string) shell_exec('flock -n ' . shellQuote($lock) . ' echo free || echo held'));
    $ps = fn () => trim((string) shell_exec('pgrep -f -- ' . shellQuote("[b]wlimit=300 .*{$w->t}/")));
    $was = $ps();
    same('usb write: the engine killed outright - its rsync lives on and holds the writers\' lock', ['held', true], [$held, $was !== '']);
    // what the array stop's hook does then: it never takes the disk away from under it
    $hook = 'set -u; LOG=' . $w->t . '/hook.log; TARGETS_ROOT=' . $w->t . '/targets; PROC_MOUNTS=' . $w->t . '/hookmounts; data_dir() { echo ' . $w->t . '/hookdata; }; umount() { echo "umount $*" >>' . $w->t . '/hook.did; return 1; }; timeout() { shift 3; "$@"; };'
        . ' eval "$(awk \'/^umount_soon\(\)/,/^}/\' ' . OFFICE_DIR . '/plugin/scripts/agent.sh)"; eval "$(awk \'/^targets_release\(\)/,/^}/\' ' . OFFICE_DIR . '/plugin/scripts/agent.sh)"; targets_release; cat ' . $w->t . '/hook.did';
    file_put_contents("{$w->t}/hookmounts", "{$w->dev} {$w->t}/targets/a0000001 xfs rw 0 0\n");
    mkdir("{$w->t}/hookdata/unraid-backup", 0700, true);
    symlink("{$w->t}/data/state", "{$w->t}/hookdata/unraid-backup/state");
    $did = trim((string) shell_exec('bash -c ' . shellQuote($hook) . ' 2>&1'));
    same('usb write: ... the array stop\'s hook tries a plain unmount, never detaches the disk under it and says that it stays mounted', ["umount {$w->t}/targets/a0000001", true], [$did, str_contains((string) @file_get_contents("{$w->t}/hook.log"), 'it stays mounted')], (string) @file_get_contents("{$w->t}/hook.log"));
    $r = $w->night('', [], $two);
    same('usb write: ... the next run ends it first, says so and is right', ['ok', '', true, ''], [$r['result'], $w->diff("Shares/Fotos/{$r['state']}", 'maple/Fotos'), str_contains($r['out'], 'is still writing to its disk'), $ps()], $w->log);
    $w->same('usb write: ... a copy left behind', $s);
    @unlink("{$w->t}/hook.did");
    $did = trim((string) shell_exec('bash -c ' . shellQuote($hook) . ' 2>&1'));
    same('usb write: ... busy with nobody of ours at work (a terminal in it): not detached either', "umount {$w->t}/targets/a0000001", $did);
    // one that no signal ends: nothing goes to the disk
    $p = proc_open(['bash', '-c', 'exec 7>>' . shellQuote($lock) . '; flock 7; exec sleep 600'], [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes);
    usleep(500000);
    $s = $w->sums();
    $r = $w->night('kill() { [[ "$1" != -TERM && "$1" != -KILL ]] || return 0; builtin kill "$@"; }', ['UB_FILES_LOCK' => 3], $two);
    same('usb write: a writer that can\'t be ended - nothing goes to the disk, said', ['skipped', 'busy', ['target_files_held'], $s], [$r['result'], $r['why'], $r['codes'], $w->sums()], $w->log);
    proc_terminate($p, 9);
    proc_close($p);
    $w->close('usb write: stops');
}

/** What can't be read: bad sectors under a photo, a linked pair, a folder, an app's file, a VM's disk, a package (dm «error» under the source) */
function testUsbWriteMissed(): void
{
    if (($no = usbWriteNeeds('dmsetup', 'xfs_bmap')) !== '') {
        check("usb write: missed files - not run here ($no)", true);
        return;
    }
    $w = new UsbWrite('missed', 400, ['keep' => '60 0 0', 'keep_vms' => '60'], "[share \"Fotos\"]\nmode = kopia\n[share \"UnraidSecretaryOffice\"]\nmode = snapshot\n[app \"db\"]\nkopia = yes\nfolder = appdata/db\n[vm \"win\"]\nkopia = yes\nfolder = domains/win\n");
    $t = $w->t;
    $dm = 'usowrite' . getmypid();
    testsDmGuard($t, $dm);
    $sh = fn (string $c) => (string) shell_exec("cd $t && { $c\n} 2>&1");
    $sh("truncate -s 400M src.img; mkfs.xfs -q -f src.img; L=\$(losetup -f --show src.img); echo \$L >src.loop; echo \"0 \$(blockdev --getsz \$L) linear \$L 0\" | dmsetup create $dm; rm -rf src/maple; mkdir src/maple; mount -o noatime /dev/mapper/$dm src/maple");
    $all = 'Fotos|maple|single UnraidSecretaryOffice|maple|single appdata|maple|single domains|maple|single';
    $w->src('mkdir a dir; for i in $(seq 1 12); do head -c 100000 /dev/urandom >a/$i; done; head -c 400000 /dev/urandom >a/bad; head -c 200000 /dev/urandom >a/lnk; ln a/lnk dir/other; for i in $(seq 1 600); do echo $i >"dir/a longer name so that the folder has blocks of its own $i"; done; head -c 90000 /dev/urandom >$\'a/odd\nname\'');
    $w->src('mkdir -p backup/apps/db backup/vms/win; echo "{}" >backup/apps/db/manifest.json; head -c 100000 /dev/urandom >backup/apps/db/my-db.xml; echo "{\"disks\": [{\"source\": \"' . $t . '/mnt/maple/domains/win/vdisk1.img\"}]}" >backup/vms/win/manifest.json; echo n >notes; head -c 100000 /dev/urandom >beside', 'maple/UnraidSecretaryOffice');
    $w->src('mkdir db; head -c 300000 /dev/urandom >db/ibdata; echo x >db/log', 'maple/appdata');
    $w->src('mkdir win; head -c 5000000 /dev/urandom >win/vdisk1.img', 'maple/domains');
    // the sector of a file (its first extent's middle), read as an error; all the others as they are
    $bad = function (array $files) use ($sh, $dm, $t): void {
        $cut = [];
        $sh('sync -f src/maple');
        foreach ($files as $f) {
            if (preg_match('/^\s*0: \[[^\]]*\]: (\d+)\.\.(\d+)/m', $sh('xfs_bmap ' . shellQuote("src/maple/$f")), $m)) {
                $cut[] = intdiv((int) $m[1] + (is_dir("$t/src/maple/$f") ? 0 : intdiv((int) $m[2] - (int) $m[1], 2)), 8) * 8;
            }
        }
        sort($cut);
        $table = '';
        $at = 0;
        $loop = trim((string) file_get_contents("$t/src.loop"));
        $end = (int) trim($sh("blockdev --getsz $loop"));
        foreach (array_unique($cut) as $c) {
            $table .= "$at " . ($c - $at) . " linear $loop $at\n$c 8 error\n";
            $at = $c + 8;
        }
        $table .= "$at " . ($end - $at) . " linear $loop $at\n";
        file_put_contents("$t/table", $table);
        $o = $sh("umount src/maple; dmsetup suspend $dm; dmsetup load $dm table; dmsetup resume $dm; mount -o noatime /dev/mapper/$dm src/maple");
        check('usb write: bad sectors - the test\'s own disk is there', count($cut) === count($files) && $o === '', $o . json_encode($cut));
    };
    $n1 = $w->night('', [], $all);
    same('usb write: with the app and the VM as units of their own - their folders by share and their package; the place with all packages', ['ok', 4, "UnraidSecretaryOffice\nappdata", "UnraidSecretaryOffice\ndomains", "db"],
        [$n1['result'], count($w->sums()), trim($w->disk("ls Test/Apps/db/{$n1['state']}")), trim($w->disk("ls Test/VMs/win/{$n1['state']}")), trim($w->disk("ls Test/Shares/UnraidSecretaryOffice/{$n1['state']}/backup/apps"))], $w->log);
    $old = fn (string $f) => trim($w->disk("sha256sum <'Test/Shares/Fotos/{$n1['state']}/$f'"));
    $was = ['a/bad' => $old('a/bad'), 'a/lnk' => $old('a/lnk')];
    // a photo, a linked pair and one with a line break in its name changed AND unreadable, a folder that can't be listed; a new file unreadable
    $w->src('head -c 500000 /dev/urandom >a/bad; head -c 210000 /dev/urandom >a/lnk; head -c 300000 /dev/urandom >a/newbad; head -c 95000 /dev/urandom >$\'a/odd\nname\'; echo ok >a/1');
    $w->src('head -c 310000 /dev/urandom >db/ibdata', 'maple/appdata');
    $s = $w->sums();
    $bad(['Fotos/a/bad', 'Fotos/a/lnk', 'Fotos/a/newbad', "Fotos/a/odd\nname", 'Fotos/dir', 'appdata/db/ibdata']);
    $r = $w->night('', [], $all);
    $rec = $w->record('Shares/Fotos', $r['state']);
    $miss = array_column($rec['missed'] ?? [], 'from', 'path');
    ksort($miss);
    $wantMiss = ['a/bad' => $n1['state'], 'a/lnk' => $n1['state'], 'a/newbad' => null, 'a/odd\\#012name' => $n1['state'], 'dir' => $n1['state']];
    $now = fn (string $f) => trim($w->disk("sha256sum <'Test/Shares/Fotos/{$r['state']}/$f'"));
    same('usb write: bad sectors in a share - a state all the same; each of them named with the night it comes from, the new one with none; they are whole as they last were, the rest is tonight\'s',
        [$wantMiss, $was, 'ok', false, '601', true],
        [$miss, ['a/bad' => $now('a/bad'), 'a/lnk' => $now('a/lnk')], trim($w->disk("cat Test/Shares/Fotos/{$r['state']}/a/1")), str_contains($w->disk("ls Test/Shares/Fotos/{$r['state']}/a"), 'newbad'),
         trim($w->disk("ls Test/Shares/Fotos/{$r['state']}/dir | wc -l")), in_array('target_files_missed', $r['codes'], true)], $w->log);
    $u = $w->unit('Apps/db');
    same('usb write: ... a file of an app: no new state (a database mixed from two nights is worthless), the file named, its copy kept', [1, ['neu', 'neu.json'], true, 'warnings'],
        [count($u['states']), $u['rest'], str_contains($r['out'], 'appdata/db/ibdata'), $r['result']], $w->log);
    $w->same('usb write: ... bad sectors', $s);
    $s = $w->sums();
    $r = $w->night('', [], $all);
    $rec = $w->record('Shares/Fotos', $r['state']);
    $miss = array_column($rec['missed'] ?? [], 'from', 'path');
    ksort($miss);
    same('usb write: the night after, still unreadable - «from» still says where it really comes from', $wantMiss, $miss, $w->log);
    // healed: everything is tonight's again, the app has a state again
    $bad([]);
    $r = $w->night('', [], $all);
    same('usb write: the sectors healed - everything is as on the server, nothing missed, the app\'s copy goes on', ['ok', '', [], 2], [$r['result'], $w->diff("Shares/Fotos/{$r['state']}", 'maple/Fotos'), $w->record('Shares/Fotos', $r['state'])['missed'] ?? null, count($w->unit('Apps/db')['states'])], $w->log);
    $w->same('usb write: ... healed', $s);
    // a VM's disk; a package in the place - and a file beside the place in the same share
    foreach (['a VM\'s disk' => ['domains/win/vdisk1.img', 'VMs/win', 0], 'a package in the backup place' => ['UnraidSecretaryOffice/backup/apps/db/my-db.xml', 'Shares/UnraidSecretaryOffice', 0],
              'a file beside the backup place' => ['UnraidSecretaryOffice/beside', 'Shares/UnraidSecretaryOffice', 1]] as $what => [$f, $unit, $made]) {
        $w->src('head -c 5100000 /dev/urandom >win/vdisk1.img', 'maple/domains');
        $w->src('head -c 110000 /dev/urandom >backup/apps/db/my-db.xml; head -c 110000 /dev/urandom >beside', 'maple/UnraidSecretaryOffice');
        $s = $w->sums();
        $had = count($w->unit($unit)['states']);
        $bad([$f]);
        $r = $w->night('', [], $all);
        same("usb write: a bad sector under $what: " . ($made ? 'a state, the file named' : 'no new state'), $had + $made, count($w->unit($unit)['states']), $w->log);
        $w->same("usb write: ... $what", $s);
        $bad([]);
        $r = $w->night('', [], $all);
        same('usb write: ... healed', ['ok', $had + $made + 1], [$r['result'], count($w->unit($unit)['states'])], $w->log);
    }
    // more names than the limit; an error on the DISK's side; a line nobody knows
    $bad(['Fotos/a/2', 'Fotos/a/3']);
    $had = count($w->unit('Shares/Fotos')['states']);
    $w->src('head -c 100001 /dev/urandom >a/2; head -c 100001 /dev/urandom >a/3');
    foreach (['more than the limit can\'t be read' => ['', ['UB_FILES_MISSED' => 1]], 'an error on the disk\'s side' => ['rsync() { command rsync "$@"; rc=$?; [[ "$1" != -n ]] || return $rc; echo "rsync: [receiver] write failed on \"x\": Input/output error (5)" >&2; return 23; }', []],
              'a word of rsync\'s nobody knows' => ['rsync() { command rsync "$@"; rc=$?; [[ "$1" != -n ]] || return $rc; echo "something odd" >&2; return 23; }', []], 'rsync says 23 and names nothing' => ['rsync() { command rsync "$@" 2>/dev/null; return 23; }', []],
              'the second look names something else' => ['rsync() { if [[ "$1" == -n ]]; then command rsync "$@"; rc=$?; echo ">f..t...... a/7"; return $rc; fi; command rsync "$@"; }', []],
              'rsync killed half way' => ['rsync() { command rsync "$@"; return 20; }', []]] as $what => [$pre, $env]) {
        $bad(['Fotos/a/2', 'Fotos/a/3']);
        $r = $w->night($pre, $env, 'Fotos|maple|single');
        same("usb write: $what - no new state", ['failed', $had, true], [$r['result'], count($w->unit('Shares/Fotos')['states']), in_array('target_files_incomplete', $r['codes'], true)], $w->log);
    }
    $sh("umount src/maple; dmsetup remove $dm; losetup -d \$(cat src.loop)");
    check('usb write: the bad-sector disk is let go', !str_contains((string) shell_exec('dmsetup ls'), $dm));
    $w->close('usb write: missed files');
}

/** A suspicious loss: frozen, said, the nearer base, the user's word; a VM's disk gone */
function testUsbWriteLoss(): void
{
    if (($no = usbWriteNeeds()) !== '') {
        check("usb write: losses - not run here ($no)", true);
        return;
    }
    $w = new UsbWrite('loss', 500, ['keep' => '2 0 0']);
    $w->env = ['UB_FILES_LOST' => 20000000];                // 30 MB stand for the 100 that count (testUsbWriteMeant)
    $w->src('mkdir a b; for i in $(seq 1 900); do echo $i >a/$i; done; for i in $(seq 1 900); do echo $i >b/$i; done; head -c 30000000 /dev/urandom >big');
    $w->night();
    $n2 = $w->night();
    $w->src('mkdir ../keep; mv b big ../keep/; rm a/1??');
    $s = $w->sums();
    $r = $w->night();
    $rec = $w->record('Shares/Fotos', $r['state']);
    same('usb write: more than half of the files gone - a state all the same, marked, the older ones frozen, said', ['ok', ['files', 'bytes'], $n2['state'], '', true, ['target_files_suspect']],
        [$r['result'], $rec['suspect']['why'] ?? null, $rec['suspect']['against'] ?? null, $w->diff("Shares/Fotos/{$r['state']}", 'maple/Fotos'), array_diff_key($s, $w->sums()) === [], $r['codes']], $w->log);
    // five more nights: the frozen ones stay beyond «2 days», the new ones are thinned, nothing said again within a week
    $codes = [];
    for ($i = 0; $i < 4; $i++) {
        $w->src("echo $i >a/n");
        $codes = [...$codes, ...$w->night()['codes']];
    }
    $w->same('usb write: ... nights later', $s);
    same('usb write: ... the state that says so stays with the two before it, the new ones have the retention among themselves; not said again the next night', [5, []], [count($w->unit('Shares/Fotos')['states']), $codes], $w->log);
    exec("jq -c '.[\"Shares/Fotos\"].at -= 700000' {$w->t}/data/state/target-a0000001/told.json >{$w->t}/told && mv {$w->t}/told {$w->t}/data/state/target-a0000001/told.json");
    same('usb write: ... said again after a week', ['target_files_suspect'], $w->night()['codes'], $w->log);
    // the source comes back: cloned from the state before the loss - nothing large is written again
    $w->src('mv ../keep/b ../keep/big .');
    $used = fn () => (int) trim($w->disk('df -k --output=used . | tail -1'));
    $u0 = $used();
    $r = $w->night();
    $rec = $w->record('Shares/Fotos', $r['state']);
    same('usb write: the source is back - the clone starts from the state before the loss, and 30 MB are not written a second time', ['ok', '', $n2['state'], true, null],
        [$r['result'], $w->diff("Shares/Fotos/{$r['state']}", 'maple/Fotos'), $rec['base'] ?? null, $used() - $u0 < 15000, $rec['suspect'] ?? null], $w->log);
    $w->same('usb write: ... the source is back', $s);
    // «that is right»
    $st = $w->json('states.json')['units'][0];
    file_put_contents("{$w->t}/data/state/target-a0000001/confirm.json", json_encode(['v' => 1, 'units' => ['Shares/Fotos' => max(array_column($st['states'], 'seq'))]]));
    $w->night();
    $r = $w->night();
    $states = $w->json('states.json')['units'][0]['states'];
    same('usb write: «that is right» - nothing is frozen any more and the retention goes on; the new state carries the word', [2, 0, true], [count($states), count(array_filter($states, fn ($x) => $x['frozen'])), ($w->record('Shares/Fotos', $r['state'])['confirmed'] ?? 0) > 0], $w->log);
    $w->close('usb write: losses');

    // a VM: a disk its definition still names is gone (the bytes of the rest are more than half)
    $w = new UsbWrite('lossvm', 400, [], "[share \"UnraidSecretaryOffice\"]\nmode = snapshot\n[vm \"win\"]\nkopia = yes\nfolder = domains/win\n");
    $all = 'UnraidSecretaryOffice|maple|single domains|maple|single';
    $w->src('mkdir -p backup/vms/win; printf \'{"disks": [{"source": "' . $w->t . '/mnt/maple/domains/win/vdisk1.img"}, {"source": "' . $w->t . '/mnt/user/domains/win/vdisk2.img"}]}\' >backup/vms/win/manifest.json', 'maple/UnraidSecretaryOffice');
    $w->src('mkdir win; head -c 5000000 /dev/urandom >win/vdisk1.img; head -c 1000 /dev/urandom >win/vdisk2.img', 'maple/domains');
    $w->night('', [], $all);
    $w->src('rm win/vdisk2.img', 'maple/domains');
    $r = $w->night('', [], $all);
    same('usb write: a VM\'s disk gone that its definition still names - marked, with its name', [['vm_disk'], ['domains/win/vdisk2.img']], [$w->record('VMs/win', $r['state'])['suspect']['why'] ?? null, $w->record('VMs/win', $r['state'])['suspect']['disks'] ?? null], $w->log);
    $w->close('usb write: a VM\'s disk');
}

/**
 * What a snapshot does not hold: btrfs subvolumes, locked and unmounted datasets, something mounted in a share - an empty folder each,
 * from the first night on or for weeks; a pool that is gone; a pool whose name is also an ignore rule; a blank and a digit in a name
 */
function testUsbWriteHoles(): void
{
    if (($no = usbWriteNeeds('mkfs.btrfs', 'btrfs')) !== '') {
        check("usb write: what a snapshot does not hold - not run here ($no)", true);
        return;
    }
    $miss = fn (array $rec) => array_map(fn ($m) => [$m['from'], $m['why'] ?? null], array_column($rec['missed'] ?? [], null, 'path'));
    $last = fn (UsbWrite $w, string $unit) => (fn ($l) => [$l['result'] ?? null, $l['code'] ?? null])(array_column($w->json('states.json')['units'] ?? [], 'last', 'dir')[$unit] ?? []);
    // --- btrfs: a real one, read from a real snapshot
    $set = "[share \"Fotos\"]\nmode = kopia\nkopia_ignore = skip me/\n[share \"UnraidSecretaryOffice\"]\nmode = snapshot\n[share \"domains\"]\nmode = snapshot\n[vm \"win\"]\nkopia = yes\nfolder = domains/win\n";
    $w = new UsbWrite('holes', 400, ['keep' => '3 0 0'], $set);
    $sh = fn (string $c) => (string) shell_exec("cd {$w->t} && { $c\n} 2>&1");
    $made = $sh('truncate -s 400M b.img; mkfs.btrfs -q b.img; mkdir -p src/birch; mount -o loop b.img src/birch; mkdir src/birch/Fotos src/birch/domains');
    $w->disks(['birch' => 'Mounted']);
    $w->src('mkdir a plain; for i in $(seq 1 30); do echo "a $i" >a/$i; done; for v in sub empty "skip me" "Neu 11" snap0; do btrfs -q subvolume create "$v"; done; echo photo >sub/photo; echo x >"skip me/x"; echo n >"Neu 11/n"; echo s >snap0/s;'
        . ' btrfs -q subvolume snapshot -r snap0 snap; btrfs -q subvolume delete snap0; echo p >plain/p', 'birch/Fotos');
    // Docker's own folder in a share: its subvolumes are no files of the user's
    @mkdir("{$w->t}/boot/config", 0755, true);
    file_put_contents("{$w->t}/boot/config/docker.cfg", "DOCKER_ENABLED=\"yes\"\nDOCKER_IMAGE_FILE=\"{$w->t}/mnt/user/Fotos/docker/\"\nDOCKER_IMAGE_TYPE=\"folder\"\n");
    $w->src('mkdir -p docker/btrfs/subvolumes; btrfs -q subvolume create docker/btrfs/subvolumes/4f; echo layer >docker/btrfs/subvolumes/4f/layer', 'birch/Fotos');
    $w->src('btrfs -q subvolume create win; head -c 3000000 /dev/urandom >win/vdisk1.img', 'birch/domains');
    $w->src('mkdir -p backup/vms/win; echo "{\"disks\": [{\"source\": \"' . $w->t . '/mnt/user/domains/win/vdisk1.img\"}]}" >backup/vms/win/manifest.json', 'maple/UnraidSecretaryOffice');
    $all = 'Fotos|birch|single UnraidSecretaryOffice|maple|single domains|birch|single';
    $r = $w->night('', [], $all);
    same('usb write: btrfs subvolumes in a share, from the first night on - a state, each with files in it named, why, and that it isn\'t there; not an empty one, another tool\'s read-only snapshot, Docker\'s own or one a rule leaves out',
        ['warnings', ['Neu 11' => [null, 'subvolume'], 'sub' => [null, 'subvolume']], true, 'a plain', true],
        [$r['result'], $miss($w->record('Shares/Fotos', $r['state'])), in_array('target_files_missed', $r['codes'], true), trim($w->disk("cd Test/Shares/Fotos/{$r['state']} && ls -d a plain sub 2>/dev/null | xargs")), str_contains($r['out'], 'btrfs subvolume of its own')], $made . $w->log);
    same('usb write: ... the VM\'s folder is one (Unraid makes it so) - no state without its disk', [['failed', 'not_in_snapshot'], []], [$last($w, 'VMs/win'), array_filter(array_keys($w->sums('VMs')), fn ($d) => str_starts_with($d, 'VMs/'))], $w->log);
    // ordinary folders: all there
    $w->src('for v in sub "Neu 11"; do mv "$v" old; mkdir "$v"; cp -a old/. "$v/"; btrfs -q subvolume delete old; done', 'birch/Fotos');
    $w->src('mv win old; mkdir win; cp -a old/. win/; btrfs -q subvolume delete old', 'birch/domains');
    $r0 = $w->night('', [], $all);
    same('usb write: ... ordinary folders again: everything is there, nothing named', ['ok', [], 'photo', 1], [$r0['result'], $miss($w->record('Shares/Fotos', $r0['state'])), trim($w->disk("cat Test/Shares/Fotos/{$r0['state']}/sub/photo")), count(array_filter(array_keys($w->sums()), fn ($d) => str_starts_with($d, 'VMs/')))], $w->log);
    $vm = array_filter($w->sums(), fn ($d) => str_starts_with($d, 'VMs/'), ARRAY_FILTER_USE_KEY);
    // ... and they become subvolumes and stay it for longer than the retention keeps anything
    $w->src('mv sub old; btrfs -q subvolume create sub; cp -a old/. sub/; rm -r old', 'birch/Fotos');
    $w->src('mv win old; btrfs -q subvolume create win; cp -a old/. win/; rm -r old', 'birch/domains');
    for ($i = 0; $i < 6; $i++) {
        $w->src("echo $i >a/night; echo $i >sub/new$i", 'birch/Fotos');
        $r = $w->night('', [], $all);
    }
    same('usb write: a folder that becomes a subvolume, six nights with three states kept - its last copy is in every state, and the record says from when', ['photo', ['sub' => [$r0['state'], 'subvolume']], 3, '5'],
        [trim($w->disk("cat Test/Shares/Fotos/{$r['state']}/sub/photo")), $miss($w->record('Shares/Fotos', $r['state'])), count($w->unit('Shares/Fotos')['states']), trim($w->disk("cat Test/Shares/Fotos/{$r['state']}/a/night"))], $w->log);
    same('usb write: ... the VM held each night, its whole state untouched', [['held', 'empty'], $vm], [$last($w, 'VMs/win'), array_filter($w->sums(), fn ($d) => str_starts_with($d, 'VMs/'), ARRAY_FILTER_USE_KEY)], $w->log);
    // btrfs can't be asked: nobody knows, no state
    $n = count($w->sums());
    $r = $w->night('btrfs() { return 1; }; timeout() { [[ "$*" == *" btrfs "* ]] && return 1; command timeout "$@"; }', [], 'Fotos|birch|single');
    same('usb write: ... btrfs does not answer - no new state', [['failed', 'not_in_snapshot'], $n], [$last($w, 'Shares/Fotos'), count($w->sums())], $w->log);
    $sh('umount src/birch');
    $w->close('usb write: btrfs subvolumes');

    // --- something mounted in a share; a pool that is gone; a rule that is also a pool's name
    $w = new UsbWrite('holes2', 400, ['keep' => '3 0 0'], "[share \"Fotos\"]\nmode = kopia\n[share \"Zwei\"]\nmode = kopia\n");
    $sh = fn (string $c) => (string) shell_exec("cd {$w->t} && { $c\n} 2>&1");
    $w->settings("[share \"Fotos\"]\nmode = kopia\n[share \"Zwei\"]\nmode = kopia\n", "ignore = cache/\n");
    $w->src('mkdir in ram; echo 1 >1');
    $sh('truncate -s 60M in.img; mkfs.ext4 -q in.img; mount -o loop in.img src/maple/Fotos/in; echo inside >src/maple/Fotos/in/f; mount -t tmpfs none src/maple/Fotos/ram; echo r >src/maple/Fotos/ram/r');
    $w->src('mkdir -p x cache; for i in $(seq 1 20); do echo $i >x/$i; done; echo out >cache/out', 'maple/Zwei');
    $w->src('mkdir -p x; echo c >x/only-on-cache; echo t >top', 'cache/Zwei');
    $w->disks(['cache' => 'Mounted']);
    $two = 'Fotos|maple|single Zwei|cache,maple|split';
    $r = $w->night('', [], $two);
    $r0 = $r;
    same('usb write: something mounted in a share - named with why; not what only lives in RAM', ['in' => [null, 'mount']], $miss($w->record('Shares/Fotos', $r['state'])), $w->log);
    same('usb write: the rule «cache/» and a share on the pool «cache» and another: the pool\'s files are there, only a folder of that name stays out', ['t', 'c', '21', 'no'],
        [trim($w->disk("cat Test/Shares/Zwei/{$r['state']}/top")), trim($w->disk("cat Test/Shares/Zwei/{$r['state']}/x/only-on-cache")), trim($w->disk("ls Test/Shares/Zwei/{$r['state']}/x | wc -l")), trim($w->disk("[ -e Test/Shares/Zwei/{$r['state']}/cache ] && echo yes || echo no"))], $w->log);
    $sh('umount src/maple/Fotos/in src/maple/Fotos/ram');
    // assigned and not there, for longer than the retention: held each night
    $s = array_filter($w->sums(), fn ($d) => str_starts_with($d, 'Shares/Zwei/'), ARRAY_FILTER_USE_KEY);
    $w->disks(['cache' => 'Unmountable: no file system']);
    for ($i = 0; $i < 5; $i++) {
        $w->night('', [], 'Fotos|maple|single Zwei|maple|single');
    }
    same('usb write: a pool that is not mounted, five nights - the share is held, its state untouched', [['held', 'disk_missing'], $s], [$last($w, 'Shares/Zwei'), array_filter($w->sums(), fn ($d) => str_starts_with($d, 'Shares/Zwei/'), ARRAY_FILTER_USE_KEY)], $w->log);
    // no longer assigned at all: two files fewer than before is no big loss - but the pool that held them is gone
    $w->disks([]);
    $codes = [];
    for ($i = 0; $i < 6; $i++) {
        $w->src("echo $i >x/night", 'maple/Zwei');
        $r = $w->night('', [], 'Fotos|maple|single Zwei|maple|single');
        $codes = [...$codes, ...$r['codes']];
    }
    $first = $w->unit('Shares/Zwei')['states'];
    same('usb write: a pool that is no longer there at all, six nights with three states kept - a suspicion, said; the state with its files is still there', [true, true, 't'],
        [in_array('target_files_suspect', $codes, true), in_array($r0['state'], $first, true), trim($w->disk("cat Test/Shares/Zwei/{$r0['state']}/top"))], json_encode($first) . $w->log);
    $w->same('usb write: ... a pool gone', $s);
    $w->close('usb write: pools');

    // --- ZFS: a real pool in a file, an encrypted dataset locked after a «restart»
    if (($no = usbWriteNeeds('zpool', 'zfs')) !== '' || !is_dir('/sys/module/zfs')) {
        check("usb write: locked datasets - not run here ($no)", true);
        return;
    }
    $z = 'usow' . getmypid();
    $w = new UsbWrite('holes3', 400, ['keep' => '3 0 0'], "[share \"Fotos\"]\nmode = kopia\nexclude_dataset = $z/Fotos/out\n[share \"Vault\"]\nmode = kopia\n[share \"New\"]\nmode = kopia\n[app \"My 11\"]\nkopia = yes\nfolder = appdata/My 11\n");
    $sh = fn (string $c) => (string) shell_exec("cd {$w->t} && { $c\n} 2>&1");
    $enc = "-o encryption=on -o keyformat=passphrase -o keylocation=file://{$w->t}/key";
    $made = $sh("truncate -s 300M z.img; echo 12345678 >key; mkdir src/oak; zpool create -f -o cachefile=none -O mountpoint={$w->t}/src/oak $z {$w->t}/z.img && zfs create $z/Fotos && zfs create $z/Fotos/kid && zfs create $enc $z/Fotos/secret && zfs create $z/Fotos/out"
        . " && zfs create $enc $z/Vault && zfs create $enc $z/New && zfs create $z/appdata && zfs create '$z/appdata/My 11' && zfs create '$z/appdata/My 11/data 2'");
    $w->disks(['oak' => 'Mounted']);
    $w->src('mkdir a; for i in $(seq 1 30); do echo "a $i" >a/$i; done; echo kid >kid/k; echo secret >secret/s; head -c 400000 /dev/urandom >out/o', 'oak/Fotos');
    $w->src('echo v >v', 'oak/Vault');
    $w->src('echo n >n', 'oak/New');
    $w->src('echo top >"My 11/top"; echo deep >"My 11/data 2/deep"', 'oak/appdata');
    $sh("zfs unmount $z/New && zfs unload-key $z/New; zfs unmount $z/Fotos/out");
    $all = 'Fotos|oak|single Vault|oak|single New|oak|single appdata|oak|single';
    $r0 = $r = $w->night('', [], $all);
    same('usb write: child datasets are in the copy, also with a blank and a digit in their names; one the user leaves out is not named', ['kid', 'secret', 'deep', []],
        [trim($w->disk("cat Test/Shares/Fotos/{$r['state']}/kid/k")), trim($w->disk("cat Test/Shares/Fotos/{$r['state']}/secret/s")), trim($w->disk("cat 'Test/Apps/My-11/{$r['state']}/appdata/My 11/data 2/deep' Test/Apps/My*/{$r['state']}/appdata/My*/data*/deep 2>/dev/null | head -n 1")),
         $miss($w->record('Shares/Fotos', $r['state']))], $made . $w->log . $w->disk('find Test/Apps | head -20'));
    same('usb write: a share whose dataset is locked from the first night on - no state of an empty folder', [['failed', 'not_in_snapshot'], []], [$last($w, 'Shares/New'), $w->unit('Shares/New')['states']], $w->log);
    $vault = array_filter($w->sums(), fn ($d) => str_starts_with($d, 'Shares/Vault/'), ARRAY_FILTER_USE_KEY);
    // a restart without the key: the folders are there and empty, for longer than the retention keeps anything
    $sh("for d in Fotos/secret Vault; do zfs unmount $z/\$d && zfs unload-key $z/\$d; done");
    for ($i = 0; $i < 6; $i++) {
        $w->src("echo $i >a/night", 'oak/Fotos');
        $r = $w->night('', [], $all);
    }
    same('usb write: a locked dataset in a share (one file of 32: no big loss), six nights with three states kept - its file is in every state, and the record says from when', ['secret', ['secret' => [$r0['state'], 'dataset']], 3, '5'],
        [trim($w->disk("cat Test/Shares/Fotos/{$r['state']}/secret/s")), $miss($w->record('Shares/Fotos', $r['state'])), count($w->unit('Shares/Fotos')['states']), trim($w->disk("cat Test/Shares/Fotos/{$r['state']}/a/night"))], $w->log);
    same('usb write: ... a locked share held each night, its state untouched', [['held', 'empty'], $vault], [$last($w, 'Shares/Vault'), array_filter($w->sums(), fn ($d) => str_starts_with($d, 'Shares/Vault/'), ARRAY_FILTER_USE_KEY)], $w->log);
    $sh("for d in Fotos/secret Vault New; do zfs load-key $z/\$d; zfs mount $z/\$d; done; echo changed >src/oak/Fotos/secret/s");
    $r = $w->night('', [], $all);
    same('usb write: ... unlocked: tonight\'s again, nothing named', ['ok', 'changed', [], 'n'], [$r['result'], trim($w->disk("cat Test/Shares/Fotos/{$r['state']}/secret/s")), $miss($w->record('Shares/Fotos', $r['state'])), trim($w->disk("cat Test/Shares/New/{$r['state']}/n"))], $w->log);
    $sh("zpool destroy -f $z");
    check('usb write: the test\'s pool is gone again', !str_contains((string) shell_exec('zpool list -H -o name'), $z));
    $w->close('usb write: locked datasets');
}

/** Below 5 % (here 50 %) the disk is low: said once, the copies go on. Below twice the room a copy stops at only what is known to fit is begun, hardly above it nothing (F8, 2.0.4) */
function testUsbWriteLow(): void
{
    if (($no = usbWriteNeeds()) !== '') {
        check("usb write: low - not run here ($no)", true);
        return;
    }
    $w = new UsbWrite('low', 400, ['keep' => '30 0 0']);
    $w->env = ['UB_FILES_ROOM' => 10000000, 'UB_TGT_MIN_FREE_PCT' => 50];
    $low = fn () => $w->json('told.json')['low'] ?? null;
    $free = fn (int $mb) => $w->disk('touch fill; for ((i = 0; i < 60; i++)); do sync -f .; d=$(( $(stat -f -c "%a*%S" .) - ' . $mb . '000000 )); (( d < -500000 || d > 500000 )) || break; '
        . 'n=$(stat -c %s fill); if (( d > 0 )); then fallocate -o $n -l $d fill; else truncate -s $(( n + d )) fill; fi; sleep 0.2; done; echo "free $(( $(stat -f -c "%a*%S" .) ))"');      // XFS gives room back in the background
    $i = 0;
    $night = function () use ($w, &$i): array {
        $w->src('echo ' . ++$i . ' >a/night');
        $r = $w->night();
        $at = $r['state'] ?? '';
        return [$r['result'], $r['why'], $r['codes'], $at !== '' && $w->diff("Shares/Fotos/$at", 'maple/Fotos') === '', $r['out']];
    };
    $four = fn (array $r) => array_slice($r, 0, 4);
    $r = $night();
    same('usb write: room enough: nothing is said', [['ok', 'yes', [], true], null], [$four($r), $low()], $w->log);
    $said = $free(100);
    $r = $night();
    $id = json_decode($w->disk('cat ' . TARGET_MARKER), true)['disk_id'] ?? '-';
    same('usb write: the disk is low: its state is made, the result is ok, one warning says so', ['ok', 'yes', ['target_files_low'], true], $four($r), $said . $w->log);
    check('usb write: ... with what is free, its size, and where it ends', (bool) preg_match('/item target_files_low .*free=\d{8,9} size=\d{9} full=10625000 /', $r[4]) && str_contains($r[4], 'The copies go on') && array_keys((array) $low()) === [$id], $r[4] . json_encode($low()));
    same('usb write: ... the next nights: not said again, the copies go on', [['ok', 'yes', [], true], ['ok', 'yes', [], true]], [$four($night()), $four($night())], $w->log);
    $said = $free(30);
    same('usb write: ... 30 MB free, a copy stops at 10: still copied', ['ok', 'yes', [], true], $four($night()), $said . $w->log);
    $w->disk('rm fill');
    $r = $night();
    same('usb write: ... room again: forgotten', [['ok', 'yes', [], true], null], [$four($r), $low()], $w->log);
    $said = $free(100);
    same('usb write: ... low once more: said once more', ['ok', 'yes', ['target_files_low'], true], $four($night()), $said . $w->log);
    // a copy that ends at the line it stops at: its unfinished part goes, every state stays whole, and neither this night nor the next is «full»
    $w->settings("[share \"Fotos\"]\nmode = kopia\n[share \"Klein\"]\nmode = kopia\n");
    $two = 'Fotos|maple|single Klein|maple|single';
    $w->src('echo 1 >k', 'maple/Klein');
    $w->night('', [], $two);
    $s = $w->sums();
    $w->src('head -c 150000000 /dev/urandom >big; echo big >a/night');
    $w->src('echo 2 >k', 'maple/Klein');
    $r = $w->night('rsync() { command rsync --bwlimit=60000 "$@"; }', [], $two);
    same('usb write: low, and a copy runs to the line it stops at: ended, named, nothing of it left, the other one copied, the disk not called full', [['target_files_no_room'], 'yes', [], '', false],
        [$r['codes'], $r['why'], $w->unit('Shares/Fotos')['rest'], $w->diff("Shares/Klein/{$r['state']}", 'maple/Klein'), in_array($r['state'], $w->unit('Shares/Fotos')['states'], true)], $w->log);
    $w->same('usb write: ... low, stopped', $s);
    $w->src('rm big; echo again >a/night');
    $w->src('echo 3 >k', 'maple/Klein');
    $r = $w->night('', [], $two);
    same('usb write: ... the night after: not full, both copied and whole', ['ok', 'yes', [], '', ''],
        [$r['result'], $r['why'], $r['codes'], $w->diff("Shares/Fotos/{$r['state']}", 'maple/Fotos'), $w->diff("Shares/Klein/{$r['state']}", 'maple/Klein')], $w->log);
    $w->settings("[share \"Fotos\"]\nmode = kopia\n");
    $s = $w->sums();
    // 2.0.4 (M12): up to engine 2.99.11 the disk counted as full below twice the line a copy stops at - nothing at all was copied any more
    $said = $free(15);
    $r = $night();
    same('usb write: below twice the line a copy stops at (15 of 10 MB): a small change still goes', ['ok', 'yes', [], true, count($s) + 1], [...$four($r), count($w->sums())], $said . $w->log);
    // … a unit that doesn't fit there is known before anything of it is written, the ones behind it are copied
    $w->settings("[share \"Fotos\"]\nmode = kopia\n[share \"Klein\"]\nmode = kopia\n");
    $said = $free(15);
    $s = $w->sums();
    $w->src('head -c 9000000 /dev/urandom >big; echo tight >a/night');
    $w->src('echo 4 >k', 'maple/Klein');
    $r = $w->night('cp() { echo "cp $*" >>"$T/cps"; command cp "$@"; }', [], $two);
    same('usb write: … 9 MB that don\'t fit beside a small change: never begun (no clone of its state, nothing left), the small one copied; one warning for the disk names it, no error',
        [['target_files_tight'], 'yes', 'warnings', true, [], '', false, false],
        [$r['codes'], $r['why'], $r['result'], (bool) preg_match('/item target_files_tight .*free=1\d{7} missed=Shares\/Fotos room=10000000/', $r['out']) && str_contains($r['out'], 'errors=0 '), $w->unit('Shares/Fotos')['rest'], $w->diff("Shares/Klein/{$r['state']}", 'maple/Klein'),
         in_array($r['state'], $w->unit('Shares/Fotos')['states'], true), str_contains((string) @file_get_contents("{$w->t}/cps"), 'Shares/Fotos')], $said . $w->log);
    $w->same('usb write: ... tight', $s);
    $w->src('rm big');
    $s = $w->sums();
    $said = $free(10);
    $r = $w->night('', [], $two);
    same('usb write: hardly more than the line a copy stops at: full, nothing new is begun, what got no copy is named', ['failed', 'full', ['target_full'], count($s), 1],
        [$r['result'], $r['why'], $r['codes'], count($w->sums()), preg_match('/item target_full .*missed=Shares\/Fotos, Shares\/Klein room=10000000/', $r['out'])], $said . $w->log);
    $w->same('usb write: ... full', $s);
    $w->close('usb write: low');
}

/** A dataset that isn't mounted is a hole however small (L3a) - and one on another pool, asleep, is known without a question to that pool (F6) */
function testUsbWriteSleepingPool(): void
{
    if (($no = usbWriteNeeds('zpool', 'zfs')) !== '' || !is_dir('/sys/module/zfs')) {
        check("usb write: a sleeping ZFS pool - not run here ($no)", true);
        return;
    }
    $z = 'usow' . getmypid();
    $y = 'usoy' . getmypid();
    $w = new UsbWrite('sleeping', 400, [], "[share \"Fotos\"]\nmode = kopia\n[app \"db\"]\nkopia = yes\nfolder = appdata/db\n");
    $sh = fn (string $c) => (string) shell_exec("cd {$w->t} && { $c\n} 2>&1");
    $made = $sh("truncate -s 300M z.img y.img; mkdir src/oak src/rowan; zpool create -f -o cachefile=none -O mountpoint={$w->t}/src/oak $z {$w->t}/z.img && zpool create -f -o cachefile=none -O mountpoint={$w->t}/src/rowan $y {$w->t}/y.img"
        . " && zfs create $z/Fotos && zfs create $z/Fotos/tiny && zfs create $z/appdata && zfs create $z/appdata/db && zfs create $z/appdata/db/wal && zfs create -o mountpoint={$w->t}/src/oak/Fotos/far $y/far");
    $w->src('echo a >a; echo t >tiny/t; echo f >far/f', 'oak/Fotos');
    $w->src('echo d >db/d; echo w >db/wal/w', 'oak/appdata');
    $made .= $sh("zfs unmount $z/Fotos/tiny && zfs unmount $y/far && zfs unmount $z/appdata/db/wal && mkdir -p src/oak/Fotos/tiny src/oak/Fotos/far src/oak/appdata/db/wal");
    $real = trim((string) shell_exec('command -v zfs'));
    file_put_contents("{$w->t}/bin/zfs", "#!/bin/bash\necho \"\$*\" >>{$w->t}/asked\nexec $real \"\$@\"\n");
    chmod("{$w->t}/bin/zfs", 0755);
    // the inventory, as a run makes it at its start; whoever asks zfs from then on is noted
    $pre = 'mounts_load; zfs_load; rm -f "$T/asked"';
    $asked = fn () => array_values(array_filter(file("{$w->t}/asked", FILE_IGNORE_NEW_LINES) ?: []));
    $miss = fn (array $n) => array_map(fn ($m) => $m['why'] ?? null, array_column($w->record('Shares/Fotos', $n['state'])['missed'] ?? [], null, 'path'));
    $both = 'Fotos|oak|single appdata|oak|single';
    $w->disks(['oak' => 'Mounted', $z => 'Mounted', $y => ['fsStatus' => 'Mounted', 'spundown' => '1']]);
    $r = $w->night($pre, [], $both);
    $a = $asked();
    $got = $miss($r);
    ksort($got);
    same('usb write: datasets of a few bytes that are not mounted are named, from the first night on - also one of another pool that sleeps', ['far' => 'dataset', 'tiny' => 'dataset'], $got, $made . $w->log);
    same('usb write: ... an app with one: no state without it', [['failed', 'not_in_snapshot'], []],
        [(fn ($l) => [$l['result'] ?? null, $l['code'] ?? null])(array_column($w->json('states.json')['units'] ?? [], 'last', 'dir')['Apps/db'] ?? []), $w->unit('Apps/db')['states']], $w->log);
    same('usb write: ... the pool that sleeps was asked nothing: every question names its pools, never that one', [true, [], []],
        [count($a) > 0, array_values(preg_grep("/\\b$y\\b/", $a) ?: []), array_values(preg_grep("/\\b$z\\b/", $a, PREG_GREP_INVERT) ?: [])], implode("\n", $a) . $w->log);
    $w->disks(['oak' => 'Mounted', $z => ['fsStatus' => 'Mounted', 'spundown' => '1'], $y => 'Mounted']);
    $w->src('echo b >a', 'oak/Fotos');
    $r = $w->night($pre, [], $both);
    $a = $asked();
    same('usb write: ... awake it is asked; so is the share\'s own pool, whatever Unraid last noted of it (it was just read)', [true, true, 'dataset', 'dataset'],
        [(bool) preg_grep("/\\b$y\\b/", $a), (bool) preg_grep("/\\b$z\\b/", $a), $miss($r)['far'] ?? null, $miss($r)['tiny'] ?? null], implode("\n", $a) . $w->log);
    $sh("zpool destroy -f $z; zpool destroy -f $y");
    check('usb write: the test\'s pools are gone again', !preg_match("/\\b($z|$y)\\b/", (string) shell_exec('zpool list -H -o name')));
    $w->close('usb write: a sleeping ZFS pool');
}

/** The source: not mounted, empty, a disk missing, gone while it is copied; split shares, an app on one of three bases; empty folders */
function testUsbWriteGuards(): void
{
    if (($no = usbWriteNeeds()) !== '') {
        check("usb write: guards - not run here ($no)", true);
        return;
    }
    $set = "[share \"Fotos\"]\nmode = kopia\n[share \"UnraidSecretaryOffice\"]\nmode = snapshot\n[app \"db\"]\nkopia = yes\nfolder = appdata/db\nfolder = appdata/db-cache\n";
    $w = new UsbWrite('guards', 400, ['keep' => '60 0 0'], $set);
    $w->src('mkdir -p x/y only1; echo maple >x/same; echo 1 >x/y/1; echo a >only1/a');
    $w->src('mkdir -p x/y; echo tank >x/same; echo 2 >x/y/2', 'tank/Fotos');
    $w->src('mkdir -p x; echo 3 >x/3', 'disk1/Fotos');
    foreach (['maple', 'tank', 'disk1'] as $b) {
        $w->src(':', "$b/appdata");
    }
    $w->src('mkdir -p db/sub db-cache; echo d >db/sub/d; chown 99:100 db; chmod 750 db', 'tank/appdata');
    $w->src('mkdir -p backup/apps/db restore; echo "{}" >backup/apps/db/manifest.json; echo big >restore/fetched', 'maple/UnraidSecretaryOffice');
    $w->disks(['tank' => 'Mounted', 'disk1' => 'Mounted']);
    $all = 'Fotos|maple,tank,disk1|split UnraidSecretaryOffice|maple|single appdata|maple,tank,disk1|split';
    $r = $w->night('', [], $all);
    $ls = fn (string $d) => trim($w->disk("cd 'Test/$d' && find . -mindepth 1 | LC_ALL=C sort | xargs"));
    same('usb write: a split share is one share on the disk, the first base wins; an app on one of three bases with its empty folder; what Mr. Restori fetched stays out of the place',
        ['ok', './only1 ./only1/a ./x ./x/3 ./x/same ./x/y ./x/y/1 ./x/y/2', 'maple', './UnraidSecretaryOffice ./UnraidSecretaryOffice/backup ./UnraidSecretaryOffice/backup/apps ./UnraidSecretaryOffice/backup/apps/db ./UnraidSecretaryOffice/backup/apps/db/manifest.json ./appdata ./appdata/db ./appdata/db-cache ./appdata/db/sub ./appdata/db/sub/d',
         ['appdata/db-cache'], '99:100 750', './backup ./backup/apps ./backup/apps/db ./backup/apps/db/manifest.json'],
        [$r['result'], $ls("Shares/Fotos/{$r['state']}"), trim($w->disk("cat Test/Shares/Fotos/{$r['state']}/x/same")), $ls("Apps/db/{$r['state']}"), $w->record('Apps/db', $r['state'])['empty'] ?? null,
         trim($w->disk("stat -c '%u:%g %a' Test/Apps/db/{$r['state']}/appdata/db")), $ls("Shares/UnraidSecretaryOffice/{$r['state']}")], $w->log);
    same('usb write: ... which states the disks they came from', ['maple', 'tank', 'disk1'], $w->record('Shares/Fotos', $r['state'])['bases'] ?? null);
    // a file moves from one base to another, one is deleted: the layout means nothing on this disk
    $w->src('rm x/y/1', 'maple/Fotos');
    $w->src('rm x/3; mkdir -p only1; echo b >only1/b', 'disk1/Fotos');
    $s = $w->sums();
    $r = $w->night('', [], $all);
    same('usb write: ... deletes are right over all bases', './only1 ./only1/a ./only1/b ./x ./x/same ./x/y ./x/y/2', $ls("Shares/Fotos/{$r['state']}"), $w->log);
    $w->same('usb write: ... split', $s);
    $cases = [
        // what => [pre, disks.ini, shares, the unit, its code]
        'a base of the share is not mounted' => ['umount "$MOUNT_ROOT/Fotos/tank"', [], $all, 'Shares/Fotos', 'not_mounted'],
        'the share could not be mounted at all' => ['SHARE_MOUNTED[Fotos]=""', [], $all, 'Shares/Fotos', 'not_mounted'],
        'a pool that held a part did not come up and is not in the plan' => ['', ['tank' => 'Unmountable: no file system', 'disk1' => 'Mounted'], 'Fotos|maple,disk1|split UnraidSecretaryOffice|maple|single appdata|maple,tank,disk1|split', 'Shares/Fotos', 'disk_missing'],
        'every base is empty' => ['mkdir -p $T/none; for b in maple tank disk1; do umount "$MOUNT_ROOT/Fotos/$b"; mount --bind $T/none "$MOUNT_ROOT/Fotos/$b"; done', [], $all, 'Shares/Fotos', 'empty'],
        'a base goes away while it is copied' => ['rsync() { umount -l "$MOUNT_ROOT/Fotos/tank"; command rsync "$@"; }', [], 'Fotos|maple,tank,disk1|split', 'Shares/Fotos', 'not_mounted'],
        'a child dataset of the share is missing' => ['INV_CHILDREN[Fotos]="maple|maple/Fotos/kid|$T/src/maple/Fotos/kid"', [], $all, 'Shares/Fotos', 'not_mounted'],
        'the app\'s folder is gone' => ['mkdir -p $T/none; umount "$MOUNT_ROOT/appdata/tank"; mount --bind $T/none "$MOUNT_ROOT/appdata/tank"', [], $all, 'Apps/db', 'gone'],
        'the app\'s folder is empty' => ['mkdir -p $T/hollow/db $T/hollow/db-cache; umount "$MOUNT_ROOT/appdata/tank"; mount --bind $T/hollow "$MOUNT_ROOT/appdata/tank"', [], $all, 'Apps/db', 'empty'],
        'a rule that can\'t be translated for certain' => ['CFG["share|Fotos|kopia_ignore"]="!/x/"', [], $all, 'Shares/Fotos', 'rule'],
        'a disk drops out while it is copied' => ['rsync() { command rsync "$@"; local rc=$?; [[ "$*" != *Shares/Fotos/* ]] || sed -i "/^name=.disk1/,/^fsStatus/s/^fsStatus=.*/fsStatus=\"Unmountable: no file system\"/" "$UB_DISKS_INI"; return $rc; }', [], $all, 'Shares/Fotos', 'disk_missing'],
        'Unraid\'s list of disks can\'t be read' => [': >$T/disks.ini', [], 'Fotos|maple,tank,disk1|split', 'Shares/Fotos', 'disks_unknown'],
    ];
    foreach ($cases as $what => [$pre, $disks, $shares, $unit, $code]) {
        $w->disks($disks ?: ['tank' => 'Mounted', 'disk1' => 'Mounted']);
        $own = fn () => array_filter($w->sums(), fn ($d) => str_starts_with($d, "$unit/"), ARRAY_FILTER_USE_KEY);
        $s = $own();
        $r = $w->night($pre, [], $shares);
        $last = array_column($w->json('states.json')['units'] ?? [], 'last', 'dir')[$unit] ?? [];
        same("usb write: $what: the unit is held - no new state, said, the others go on", ['held', $code, $s, true], [$last['result'] ?? null, $last['code'] ?? null, $own(), in_array('target_files_held', $r['codes'], true)], $w->log);
    }
    $w->disks(['tank' => 'Mounted', 'disk1' => 'Mounted']);
    // a folder on the disk that is not ours: a link in a unit's place, a link called .uso, another app's states
    $s = $w->sums();
    $w->disk('mv Test/Shares/Fotos Test/real; ln -s ../real Test/Shares/Fotos; mkdir -p Test/Apps/new; ln -s /etc Test/Apps/new/.uso');
    $w->settings(str_replace('[app "db"]', "[app \"new\"]\nkopia = yes\nfolder = appdata/db\n[app \"db\"]", $set));
    $r = $w->night('', [], $all);
    $last = array_column($w->json('states.json')['units'] ?? [], 'last', 'dir');
    same('usb write: a link on the disk where a unit should be, or instead of .uso: held, never followed', [1, 'held', true, 'odd'],
        [preg_match('/item target_files_held .*unit=Shares\/Fotos why=odd/', $r['out']), $last['Apps/new']['result'] ?? null, !file_exists('/etc/neu') && !file_exists('/etc/neu.json'), $last['Apps/new']['code'] ?? null], $w->log);
    $w->disk('rm Test/Shares/Fotos; mv Test/real Test/Shares/Fotos; rm -r Test/Apps/new');
    $w->settings($set);
    $w->same('usb write: ... links', $s);
    // the same folder, another app's name in its record
    $w->disk('cd Test/Apps/db/.uso; for f in 2*.json; do jq -c \'.unit.name = "DB"\' $f >t && mv t $f; done');
    $r = $w->night('', [], $all);
    check('usb write: a unit\'s folder with another app\'s states: held, the name said', (bool) preg_match('/item target_files_held .*unit=Apps\/db why=other_name value=DB/', $r['out']), $w->log);
    // a foreign filesystem state: the disk's marker changed while the run goes on
    $n = count($w->sums());
    $r = $w->night('cp() { command cp "$@" || return; command rm "$T/targets/$ID/.uso-target.json"; }', [], $all);
    check('usb write: the marker gone while it copies: nothing becomes a state any more', $r['why'] === 'disk_error' && count($w->sums()) === $n, $w->log);
    $w->close('usb write: guards');
}

/** Kopia's ignore rules as rsync's: the same tree through rsync with the engine's translation and through a port of Kopia's matcher - never more on the disk than Kopia would take */
function testUsbWriteRules(): void
{
    if (($no = usbWriteNeeds()) !== '') {
        check("usb write: rules - not run here ($no)", true);
        return;
    }
    $tmp = usbFilesTmp('rules');
    $files = ['a', 'b/a', 'b/c/a', 'ab/foo', 'abc/foo', 'afoo', 'a1foo', 'x/afoo', 'x/ab/foo', 'ab/c/foo', 'cache/x', 'b/cache/x', 'Cache/x', 'b/c/cache', 'temp.tmp', 'b/temp.tmp', 'b/tmp', '#recycle/x', 'b/#recycle/x', 'b1', 'b2', 'b{1,2}',
              'b/b1', 'x y/z', 'x y/b/z', '.Trash-99/x', 'b/.DS_Store', 'logs/a.log', 'logs/old/a.log', 'b/logs/a.log', 'a.b.c', 'foo/bar/baz', 'foo/baz', 'q/foo/bar/baz', 'foo/x/y/baz', '-dash/x', '+ plus/x', '!no/x', 'b/x[1]', 'secret/k', 'b/secret/k'];
    foreach ($files as $f) {
        @mkdir(dirname("$tmp/src/$f"), 0755, true);
        file_put_contents("$tmp/src/$f", $f);
    }
    $rules = ['a', '/a', 'a/', '/a/', 'cache', 'cache/', '/cache/', '*.tmp', '/*.tmp', 'b/', '/b/c/', 'b/c', 'b/*.tmp', '**/cache/', '/**/secret/', '**/secret/', 'secret/**', '/b/**', '**/a.log', 'logs/**/a.log', 'foo/**/baz', '/foo/**/baz', '#recycle', '#recycle/', 'b{1,2}',
              'b?', '/b?', 'b[12]', 'b[1-2]', 'b/?1', '/a*foo', 'a*foo', '*foo', '*', '/*', '/*/', '**', 'x y/', '/x y/z', '.Trash-*', '/.Trash-*/', '.DS_Store', 'a.*', '*.*.c', 'logs/*', '/logs/*.log', '*/a.log', '-dash/', '+ plus', '/', 'foo/bar', '*/bar', '/*/c/', 'a*', '/x*/', 'c*e/',
              '**cache', '**/*.tmp', 'b**', '/b/*/a', '*a*', '/ab*'];
    file_put_contents("$tmp/go.sh", 'while IFS= read -r r; do FU_RULE=""; : >$O/f; FL_TMP=$O; if files_rules_user $O/f share src "$r"; then rm -rf $O/to; mkdir $O/to; LC_ALL=C rsync -a --from0 "--filter=. $O/f" $O/src/ $O/to/ || echo "RSYNC $?"; '
        . 'printf "%s\t" "$r"; ( cd $O/to; find . -type f -printf "%P\037" ); echo; else printf "%s\tHELD\n" "$r"; fi; done <$O/rules');
    file_put_contents("$tmp/rules", implode("\n", $rules) . "\n");
    $out = usbFilesSh($tmp, "O=$tmp; source $tmp/go.sh");
    $more = $less = [];
    foreach (explode("\n", $out) as $l) {
        [$r, $got] = explode("\t", $l) + [1 => ''];
        $got = $got === 'HELD' ? null : array_values(array_filter(explode("\x1f", $got)));
        $want = UsbKopiaRule::taken([$r], [], $files);
        if ($got === null || $want === null) {
            $less[] = "$r held";
            continue;
        }
        if ($x = array_diff($got, $want)) {
            $more[$r] = array_values($x);
        }
        if ($x = array_diff($want, $got)) {
            $less[$r] = array_values($x);
        }
    }
    same('usb rules: ' . count($rules) . ' rules on ' . count($files) . ' files - nothing on the disk that Kopia would leave out, and exactly its files', [[], [], count($rules)], [$more, $less, count(explode("\n", $out))], substr($out, 0, 1500));
    // what can't be said for certain holds the unit; a letter is a letter, not a byte
    $held = ['!a', 'a\\*b', '//a', 'b[!1]', 'b[^1]', 'b[1', "a\x01b", 'b[[:alpha:]]'];
    file_put_contents("$tmp/rules", implode("\n", $held) . "\n");
    same('usb rules: what can\'t be translated for certain is not guessed', array_map(fn ($r) => "$r\tHELD", $held), explode("\n", usbFilesSh($tmp, "O=$tmp; source $tmp/go.sh")));
    exec("rm -rf $tmp/src; mkdir $tmp/src; cd $tmp/src; touch xüx x日x x😀x xax xabx x");
    file_put_contents("$tmp/rules", "x?x\n");
    same('usb rules: «?» is one letter, whatever its bytes', "x?x\t" . implode("\x1f", ['x', 'xabx']) . "\x1f", (function (string $o) { $p = explode("\t", $o); $f = array_filter(explode("\x1f", $p[1] ?? '')); sort($f); return $p[0] . "\t" . implode("\x1f", $f) . "\x1f"; })(usbFilesSh($tmp, "O=$tmp; source $tmp/go.sh")));
    exec('rm -rf ' . shellQuote($tmp));

    // in a run: the global rules AND the unit's own; a new folder nobody decided on; the folder of an app of its own - but never its package in the place
    $w = new UsbWrite('rules2', 400, []);
    $w->settings("[share \"appdata\"]\nmode = kopia\nkopia_ignore = /web/cache/\n[share \"UnraidSecretaryOffice\"]\nmode = snapshot\n[app \"db\"]\nkopia = yes\nfolder = appdata/db\nkopia_ignore = /appdata/db/tmp/\nkopia_ignore = /UnraidSecretaryOffice/backup/apps/db/db/\n", "ignore = *.bak\n");
    $w->src('mkdir -p web/cache db/tmp new; touch web/1 web/1.bak web/cache/c db/d db/d.bak db/tmp/t new/n', 'maple/appdata');
    $w->src('mkdir -p backup/apps/db/db backup/apps/web; echo "{}" >backup/apps/db/manifest.json; touch backup/apps/db/db/dump.sql.gz backup/apps/web/w', 'maple/UnraidSecretaryOffice');
    $r = $w->night('NEW_RULES[appdata]="/new/"', [], 'appdata|maple|single UnraidSecretaryOffice|maple|single');
    $ls = fn (string $d) => trim($w->disk("cd 'Test/$d' && find . -type f | LC_ALL=C sort | xargs"));
    same('usb rules: in a run - the global ones and the unit\'s own together, a new folder stays here, an app\'s folder is its own unit, what is left out of the app stays out of its package in the place',
        ['./web/1', './UnraidSecretaryOffice/backup/apps/db/manifest.json ./appdata/db/d', './backup/apps/db/manifest.json ./backup/apps/web/w'],
        [$ls("Shares/appdata/{$r['state']}"), $ls("Apps/db/{$r['state']}"), $ls("Shares/UnraidSecretaryOffice/{$r['state']}")], $w->log);
    $w->close('usb rules');
}

/** A disk that lied, clocks, a share read while in use */
function testUsbWriteTimes(): void
{
    if (($no = usbWriteNeeds()) !== '') {
        check("usb write: times - not run here ($no)", true);
        return;
    }
    $w = new UsbWrite('times', 400, ['keep' => '60 0 0']);
    $w->src('mkdir a; for i in $(seq 1 20); do head -c 100000 /dev/urandom >a/$i; done');
    $w->night();
    sleep(4);
    $w->src('head -c 120000 /dev/urandom >a/new; head -c 110000 /dev/urandom >a/7');
    $n2 = $w->night();
    // a USB bridge confirmed a flush it never did: a file this session wrote has the right size and time and other bytes. The session did not end cleanly
    $hurt = fn (string $f) => $w->disk("cd Test/Shares/Fotos/{$n2['state']}/a; touch -r $f {$w->t}/ref/t; dd if=/dev/zero of=$f bs=4096 count=3 seek=2 conv=notrunc 2>/dev/null; touch -r {$w->t}/ref/t $f");
    $hurt('new');
    $s = $w->sums();
    check('usb write: a damaged file is there, with its size and time', str_contains($w->diff("Shares/Fotos/{$n2['state']}", 'maple/Fotos'), 'a/new'));
    $f = "{$w->t}/data/state/target-a0000001/session.json";
    $j = json_decode((string) file_get_contents($f), true);
    foreach (array_keys($j['disks'] ?? []) as $k) {         // per disk (the review, M6); the top level is the last disk's for an older engine
        $j['disks'][$k]['open'] = true;
    }
    file_put_contents($f, json_encode(['open' => true] + $j));
    $r = $w->night();
    $st = $w->json('states.json')['units'][0]['states'];
    same('usb write: the session before did not end cleanly - what it wrote is compared by content: the new state is right, the one in doubt stays as it is and is named so',
        ['ok', '', true, [false, true, false]], [$r['result'], $w->diff("Shares/Fotos/{$r['state']}", 'maple/Fotos'), str_contains($r['out'], 'did not end cleanly'), array_column($st, 'doubt')], $w->log);
    $w->same('usb write: ... a disk that lied', $s);
    // the server's own file is gone (a data folder set back): the newest state is in doubt all the same
    $n2 = $w->night();
    $w->src('touch a/1');
    $w->disk("cd Test/Shares/Fotos/{$n2['state']}/a; touch -r 9 {$w->t}/ref/t; dd if=/dev/zero of=9 bs=4096 count=3 conv=notrunc 2>/dev/null; touch -r {$w->t}/ref/t 9");
    unlink($f);
    // round 4 (review W1, C1): the disk says its last session ended cleanly (`closed` = its token; here by hand - this server kept the state in doubt above,
    // so its own sessions say no such thing) - that word never stands in for the comparing
    $w->disk('jq -c ".closed = .token" ' . TARGET_MARKER . ' >m && mv -f m ' . TARGET_MARKER);
    $m = json_decode($w->disk('cat ' . TARGET_MARKER), true) ?: [];
    $r = $w->night();
    same('usb write: no word of the session before on the server, the disk\'s own word that it ended cleanly - its newest state is compared all the same',
        [true, 'ok', ''], [($m['closed'] ?? '') === ($m['token'] ?? '-'), $r['result'], $w->diff("Shares/Fotos/{$r['state']}", 'maple/Fotos')], $w->log);

    // the clock: nights with a wrong date are in the order they were made
    $s = $w->sums();
    $f1 = $w->night('', [], 'Fotos|maple|single', 2000);
    $w->src('echo newest >a/n');
    $r = $w->night('', [], 'Fotos|maple|single', -1999);
    $u = $w->json('states.json')['units'][0];
    same('usb write: a night with the clock five years ahead, then right again: the later one is the newest and the share of now', ['ok', $r['state'], '', [$r['state'], $f1['state']]],
        [$r['result'], $u['newest'], $w->diff("Shares/Fotos/{$r['state']}", 'maple/Fotos'), array_slice(array_column($u['states'], 'state'), 0, 2)], $w->log);
    $w->same('usb write: ... a wrong date', $s);
    // the clock set back while it copies, then the engine killed: what came after the jump lies «before» the checkpoint - which goes back with it
    $w->src('for i in $(seq 1 10); do head -c 90000 /dev/urandom >a/$i; done');
    $r = $w->night('date() { if [[ "$*" == "+%s" && -e "$T/back" ]]; then echo $(( $(command date +%s) - 3600 )); else command date "$@"; fi; }; rsync() { touch "$T/back"; sleep 6; boom kill; }');
    @unlink("{$w->t}/back");
    $neu = json_decode($w->disk('cat Test/Shares/Fotos/.uso/neu.json'), true) ?: [];
    check('usb write: the clock set back by an hour while it copies - the checkpoint on the disk goes back with it, and the time the copy began', max($neu['checkpoint'] ?? PHP_INT_MAX, $neu['copy_from'] ?? PHP_INT_MAX) < time() - 3500 && ($neu['phase'] ?? '') === 'copy', json_encode($neu) . $w->log);
    $r = $w->night();
    same('usb write: ... the next night is right', ['ok', ''], [$r['result'], $w->diff("Shares/Fotos/{$r['state']}", 'maple/Fotos')], $w->log);

    // a share read while in use: what vanishes is counted, not an error; the same words from a snapshot are one
    $gone = 'rsync() { [[ "$1" == -n ]] || rm -f "${FL_LAYERS[0]}a/20" 2>/dev/null; command rsync "$@"; echo "file has vanished: \"${FL_LAYERS[0]}a/20\"" >&2; echo "rsync warning: some files vanished before they could be transferred (code 24) at main.c(1) [sender=3.5.1]" >&2; return 24; }';
    $had = count($w->unit('Shares/Fotos')['states']);
    $r = $w->night($gone, [], 'Fotos|maple|single');
    same('usb write: files vanish from a snapshot: something was unmounted - no state', ['failed', ['target_files_incomplete'], 1, $had], [$r['result'], $r['codes'], preg_match('/why=vanished/', $r['out']), count($w->unit('Shares/Fotos')['states'])], $w->log);
    $r = $w->night($gone, [], 'Fotos|maple|live');
    $rec = $w->record('Shares/Fotos', $r['state']);
    same('usb write: ... from a share read while in use: a state, how many, and that it was in use', ['ok', [], 1, 1], [$r['result'], $r['codes'], $rec['vanished'] ?? null, count($rec['live'] ?? [])], $w->log . json_encode($rec));
    $w->close('usb write: times');
}

/**
 * The office's word and the engine's deed together (review F6): what the page shows of states.json, what the agent makes of the
 * user's click, and the engine on the real disk with exactly those arguments - «that's right» and «Delete states…».
 */
function testUsbWriteOffice(): void
{
    if (($no = usbWriteNeeds()) !== '') {
        check("usb office: not run here ($no)", true);
        return;
    }
    $keep = array_intersect_key($GLOBALS, array_flip(['formatCtx', 'formatDir', 'backupReady', 'backupLaunchTest']));
    $ran = [];
    $open = function (UsbWrite $w) use (&$ran): void {
        $t = $w->t;
        $GLOBALS['formatCtx'] = ['lsblk_file' => "$t/none", 'disks_ini' => "$t/none", 'devs_ini' => "$t/none", 'dev_root' => '/dev', 'dev_disk' => $t, 'uuid_dir' => "$t/by-uuid", 'sys_block' => "$t/sys",
                                 'mounts' => "$t/mounts", 'swaps' => "$t/none", 'var_ini' => "$t/none", 'root' => "$t/root", 'state' => "$t/data/state", 'bin' => "$t/bin", 'targets_file' => "$t/data/targets.ini", 'markers' => []];
        $GLOBALS['formatDir'] = "$t/journal";
        $GLOBALS['backupReady'] = fn (): string => '/engine';
        $GLOBALS['backupLaunchTest'] = function (array $a) use (&$ran): void { $ran = $a; };
        file_put_contents("$t/mounts", '');
        $ran = [];
    };
    $units = fn (UsbWrite $w): array => array_column(backupTargetFiles(UsbWrite::ID, backupReadTargets("{$w->t}/data/targets.ini")[UsbWrite::ID], null, $GLOBALS['formatCtx'])['units'], null, 'dir');
    $ask = function (string $fn, array $r): string {
        try {
            $fn($r + ['id' => UsbWrite::ID]);
            return 'ok';
        } catch (Problem $e) {
            return $e->key;
        }
    };
    // the engine with exactly what the agent handed over
    $engine = function (UsbWrite $w, string $live, array $more = []) use (&$ran): string {
        $o = [];
        foreach ($ran as $a) {
            !preg_match('/^--(unit|states)=(.*)$/sD', $a, $m) || $o[strtoupper($m[1])] = $m[2];
        }
        return preg_match('/forget rc.*/', $w->night('', $more + ['MODE' => 'forget', 'FOLDER' => ''] + $o, $live)['out'], $m) ? $m[0] : '?';
    };
    try {
        // a name that isn't ASCII, and another unit called like what escapeshellarg left of it
        $sh = fn (string $m) => "[share \"Fotos\"]\nmode = kopia\n[share \"Büro\"]\nmode = $m\n[share \"Bro\"]\nmode = $m\n";
        $w = new UsbWrite('office', 400, ['keep' => '60 0 0'], $sh('kopia'));
        foreach (['Fotos', 'Büro', 'Bro'] as $x) {
            $w->src('for i in 1 2 3; do echo $i >$i; done', "maple/$x");
        }
        for ($i = 0; $i < 3; $i++) {
            $w->night('', [], 'Fotos|maple|single Büro|maple|single Bro|maple|single');
        }
        $w->settings($sh('snapshot'));
        $w->night('', [], 'Fotos|maple|single');
        $open($w);
        $left = fn (string $u): int => count(preg_grep('/^\d/', $w->unit($u)['states']) ?: []);
        same('usb office: «Delete states» of Büro is handed over whole, with the number the user saw', ['ok', ['/engine/backup.sh', '--target-forget=' . UsbWrite::ID, '--unit=Shares/Büro', '--states=3']],
            [$ask('backupTargetForget', ['unit' => 'Shares/Büro', 'states' => 3]), $ran], $w->log);
        // meanwhile one of them went: the engine counts for itself
        $gone = $w->unit('Shares/Büro')['states'][0];
        $w->disk("rm -rf 'Test/Shares/Büro/$gone' 'Test/Shares/Büro/.uso/$gone.json'");
        $s = $w->sums();
        $out = $engine($w, 'Fotos|maple|single');
        same('usb office: ... another number of states on the disk than the user saw - the engine deletes nothing, and the page has the number that is there',
            ['forget rc=1 why=states n=0 left=0', 2], [$out, $units($w)['Shares/Büro']['states'] ?? null], $w->log);
        $w->same('usb office: ... nothing is touched', $s);
        same('usb office: ... asked again with that number: Büro is gone, Bro as it was', ['ok', 'forget rc=0 why= n=2 left=0', 0, 3],
            [$ask('backupTargetForget', ['unit' => 'Shares/Büro', 'states' => 2]), $engine($w, 'Fotos|maple|single'), $left('Shares/Büro'), $left('Shares/Bro')], $w->log);
        $w->close('usb office: names');

        // two losses nobody confirmed: one question, from the last state before the older one to the newest state
        $w = new UsbWrite('office2', 500, ['keep' => '2 0 0']);
        $w->src('mkdir -p a b; for i in $(seq 1 6000); do echo $i >a/$i; done');
        $w->night();
        $good = $w->night()['state'];
        $w->src('rm -rf a; mkdir a; for i in $(seq 1 10); do echo $i >a/$i; done');
        $w->night();
        $w->src('for i in $(seq 1 2500); do echo $i >b/$i; done');
        $w->night();
        $open($w);
        $one = $units($w)['Shares/Fotos']['suspect'] ?? null;
        $w->src('rm b/*; for i in $(seq 1 5); do echo $i >b/$i; done');
        $w->night();
        $u = $units($w)['Shares/Fotos']['suspect'] ?? null;
        same('usb office: one loss, later some files more - before it 6000, now 2510', [3, 3, true, false, [6000, 2510]], [$one['from'] ?? null, $one['seq'] ?? null, $one['half'] ?? null, $one['back'] ?? null, $one['files'] ?? null], json_encode($one));
        same('usb office: a second loss on top - both numbers, 6000 files before the older one and 15 now', [3, 5, true, false, [6000, 15]], [$u['from'] ?? null, $u['seq'] ?? null, $u['half'] ?? null, $u['back'] ?? null, $u['files'] ?? null], json_encode($u));
        same('usb office: «that\'s right» to what the page showed before the second one, to the second one alone, without the first one\'s number: refused, nothing noted',
            ['target_stale', 'target_stale', 'bad_request', []], [$ask('backupTargetConfirm', ['unit' => 'Shares/Fotos', 'from' => 3, 'seq' => 3]), $ask('backupTargetConfirm', ['unit' => 'Shares/Fotos', 'from' => 5, 'seq' => 5]),
                $ask('backupTargetConfirm', ['unit' => 'Shares/Fotos', 'seq' => 5]), $w->json('confirm.json')]);
        $w->night();
        check('usb office: ... so the last whole state is still there', in_array($good, $w->unit('Shares/Fotos')['states'], true), $w->log);
        $w->src('for i in $(seq 1 6100); do echo $i >a/$i; done');
        $w->night();
        same('usb office: the files are back, the question stays - and says so', [false, true, [6000, 6105]], (fn ($x) => [$x['half'] ?? null, $x['back'] ?? null, $x['files'] ?? null])($units($w)['Shares/Fotos']['suspect'] ?? []));
        same('usb office: «that\'s right» to both - noted', ['ok', ['Shares/Fotos' => 5], null], [$ask('backupTargetConfirm', ['unit' => 'Shares/Fotos', 'from' => 3, 'seq' => 5]), $w->json('confirm.json')['units'] ?? null, $units($w)['Shares/Fotos']['suspect'] ?? null]);
        $w->close('usb office: two losses');

        // the word about a loss goes with the states it was about
        $sh = fn (string $m) => "[share \"Fotos\"]\nmode = kopia\n[share \"Alt\"]\nmode = $m\n";
        $w = new UsbWrite('office3', 500, ['keep' => '2 0 0'], $sh('kopia'));
        $fill = 'mkdir -p a b; for i in $(seq 1 1500); do echo $i >a/$i; done; for i in $(seq 1 1500); do echo $i >b/$i; done';
        $w->src('echo x >x');
        $w->src($fill, 'maple/Alt');
        $all = 'Fotos|maple|single Alt|maple|single';
        for ($i = 0; $i < 3; $i++) {
            $w->night('', [], $all);
        }
        $w->src('rm -rf b; rm a/1*', 'maple/Alt');
        $w->night('', [], $all);
        $open($w);
        $l = $units($w)['Shares/Alt']['suspect'] ?? [];
        // «that's right» from another page while they are being deleted: the number would outlive them
        $lock = fopen("{$w->t}/data/state/lock", 'c');
        flock($lock, LOCK_EX);
        $job = fn (string $unit, string $state) => file_put_contents("{$w->t}/data/state/target-" . UsbWrite::ID . '/forget.json', json_encode(['v' => 1, 'id' => UsbWrite::ID, 'unit' => $unit, 'state' => $state, 'why' => null, 'states' => 0, 'started' => time(), 'finished' => null]));
        $late = fn () => [$ask('backupTargetConfirm', ['unit' => 'Shares/Alt', 'from' => $l['from'] ?? 0, 'seq' => $l['seq'] ?? 0]), $w->json('confirm.json')['units'] ?? null];
        $none = fn () => file_put_contents("{$w->t}/data/state/target-" . UsbWrite::ID . '/confirm.json', json_encode(['v' => 1, 'units' => (object) []]));
        $none();
        $job('Shares/Alt', 'running');
        $during = $late();
        $job('Shares/Fotos', 'running');
        $other = $late();
        flock($lock, LOCK_UN);
        fclose($lock);
        unlink("{$w->t}/data/state/target-" . UsbWrite::ID . '/forget.json');
        $none();
        same('usb office: «that\'s right» while the unit\'s states are being deleted: refused, nothing noted; while another unit\'s are: noted', [['target_forget_running', []], ['ok', ['Shares/Alt' => 4]]], [$during, $other]);
        $ask('backupTargetConfirm', ['unit' => 'Shares/Alt', 'from' => $l['from'] ?? 0, 'seq' => $l['seq'] ?? 0]);
        $noted = $w->json('confirm.json')['units'] ?? null;
        $w->settings($sh('snapshot'));
        $w->night('', [], 'Fotos|maple|single');
        $launch = $GLOBALS['backupLaunchTest'];
        $GLOBALS['backupLaunchTest'] = function (array $a): void { throw new Problem('atd_off'); };
        $off = [$ask('backupTargetForget', ['unit' => 'Shares/Alt', 'states' => $units($w)['Shares/Alt']['states'] ?? 0]), $w->json('forget.json')];
        $GLOBALS['backupLaunchTest'] = $launch;
        $said = $ask('backupTargetForget', ['unit' => 'Shares/Alt', 'states' => $units($w)['Shares/Alt']['states'] ?? 0]);
        $now = fn () => (backupTargetForgetNow(UsbWrite::ID, $GLOBALS['formatCtx']) ?? [])['state'] ?? null;
        $begin = [$now(), backupTargetForgetJob(['id' => UsbWrite::ID, 'unit' => 'Shares/Alt', 'asked' => 0])['job']];
        $f = "{$w->t}/data/state/target-" . UsbWrite::ID . '/forget.json';
        file_put_contents($f, json_encode(['started' => time() - 200] + (json_decode((string) @file_get_contents($f), true) ?: [])));
        same('usb office: deleted from the click on, not only once the engine has begun; never begun: nothing said - and nothing noted when it could not be started', [['atd_off', []], ['running', null], null], [$off, $begin, $now()]);
        same('usb office: a confirmed loss, later the unit\'s states are deleted: the word goes first', [['Shares/Alt' => 4], 'ok', []], [$noted, $said, $w->json('confirm.json')['units'] ?? null]);
        $out = $engine($w, 'Fotos|maple|single');
        $w->settings($sh('kopia'));
        $w->src($fill, 'maple/Alt');
        $w->night('', [], $all);
        $good = $w->night('', [], $all)['state'];
        $w->src('rm -rf b; rm a/1*', 'maple/Alt');
        $r = $w->night('', [], $all);
        $l = $units($w)['Shares/Alt']['suspect'] ?? null;
        for ($i = 0; $i < 3; $i++) {
            $w->night('', [], $all);
        }
        same('usb office: ... backed up again, a new loss: said, asked about, the last whole state stays', [1, ['target_files_suspect'], [3, 3], true],
            [preg_match('/rc=0 why= /', $out), $r['codes'], [$l['from'] ?? null, $l['seq'] ?? null], in_array($good, $w->unit('Shares/Alt')['states'], true)], $w->log);
        $w->close('usb office: a word that goes');

        // renamed, the same folder: the earlier name's states can go - and only those
        $set = fn (string $vm, string $app) => "[share \"UnraidSecretaryOffice\"]\nmode = snapshot\n[vm \"$vm\"]\nkopia = yes\nfolder = domains/win\n[app \"$app\"]\nkopia = yes\nfolder = appdata/db\n";
        $w = new UsbWrite('office4', 400, [], $set('Win 11', 'my db'));
        $w->src('mkdir win; head -c 300000 /dev/urandom >win/vdisk1.img', 'maple/domains');
        $w->src('mkdir db; echo 1 >db/x', 'maple/appdata');
        $w->src('mkdir -p backup/vms/Win_11 backup/apps/my_db; echo "{}" >backup/vms/Win_11/manifest.json; echo "{}" >backup/apps/my_db/manifest.json', 'maple/UnraidSecretaryOffice');
        $all = 'UnraidSecretaryOffice|maple|single domains|maple|single appdata|maple|single';
        $w->night('', [], $all);
        $open($w);
        $names = fn () => array_map(fn ($x) => [$x['former'], $x['last']['code'] ?? null], array_intersect_key($units($w), ['VMs/Win_11' => 1, 'Apps/my_db' => 1]));
        $s = $w->sums();
        same('usb office: a VM and an app under their own names - nothing to delete, asked all the same: refused by the agent and by the engine',
            [['Apps/my_db' => [null, null], 'VMs/Win_11' => [null, null]], 'target_stale', 1],
            [(function (array $x) { ksort($x); return $x; })($names()), $ask('backupTargetForget', ['unit' => 'VMs/Win_11', 'states' => 1]),
             preg_match('/why=still_backed_up n=0/', $w->night('', ['MODE' => 'forget', 'UNIT' => 'VMs/Win_11', 'FOLDER' => '', 'STATES' => '1'], $all)['out'])], $w->log);
        $w->same('usb office: ... own names', $s);
        $w->settings($set('Win_11', 'my_db'));
        $r = $w->night('', [], $all);
        same('usb office: both renamed, the same folders: held, and the page knows whose states lie there', [['target_files_held', 'target_files_held'], ['Apps/my_db' => ['my db', 'other_name'], 'VMs/Win_11' => ['Win 11', 'other_name']]],
            [$r['codes'], (function (array $x) { ksort($x); return $x; })($names())], $w->log);
        same('usb office: ... the earlier VM\'s states deleted on the user\'s word; the app\'s stay', ['ok', 'forget rc=0 why= n=1 left=0', 0, 1, false],
            [$ask('backupTargetForget', ['unit' => 'VMs/Win_11', 'states' => 1]), $engine($w, $all), count(preg_grep('/^\d/', $w->unit('VMs/Win_11')['states']) ?: []), count($w->unit('Apps/my_db')['states']), isset($units($w)['VMs/Win_11'])], $w->log);
        $w->night('', [], $all);
        same('usb office: ... and the next backup has a state under the new name; a second word is refused', ['Win_11', null, 'target_stale'],
            [$w->record('VMs/Win_11', $w->unit('VMs/Win_11')['states'][0] ?? '')['unit']['name'] ?? null, $units($w)['VMs/Win_11']['former'] ?? null, $ask('backupTargetForget', ['unit' => 'VMs/Win_11', 'states' => 1])], $w->log);
        $w->close('usb office: renamed');
    } finally {
        foreach (['formatCtx', 'formatDir', 'backupReady', 'backupLaunchTest'] as $k) {
            unset($GLOBALS[$k]);
            if (isset($keep[$k])) {
                $GLOBALS[$k] = $keep[$k];
            }
        }
    }
}

/** What the user lets go: a unit no longer backed up, another server's folder; cut off in the middle; never one still backed up */
function testUsbWriteForget(): void
{
    if (($no = usbWriteNeeds()) !== '') {
        check("usb write: forget - not run here ($no)", true);
        return;
    }
    $two = "[share \"Fotos\"]\nmode = kopia\n[share \"Alt\"]\nmode = kopia\n";
    $w = new UsbWrite('forget', 400, ['keep' => '60 0 0'], $two);
    foreach (['Fotos', 'Alt'] as $x) {
        $w->src('mkdir a; for i in $(seq 1 40); do head -c 50000 /dev/urandom >a/$i; done', "maple/$x");
    }
    $all = 'Fotos|maple|single Alt|maple|single';
    $w->night('', [], $all);
    $w->night('', [], $all);
    $forget = fn (string $unit, string $folder = '', string $pre = '') => $w->night($pre, ['MODE' => 'forget', 'UNIT' => $unit, 'FOLDER' => $folder], 'Fotos|maple|single');
    $s = $w->sums();
    $bad = [];
    foreach (['Shares/Fotos' => 'still_backed_up', 'Shares/..' => 'unit', 'Shares/../../x' => 'unit', '' => 'unit', 'Flash/x' => 'unit', '../Test' => 'unit', 'Shares/Nie' => 'unknown'] as $u => $why) {
        $o = $forget($u)['out'];
        if (!preg_match("/forget rc=1 why=$why n=0/", $o)) {
            $bad[] = "$u: $o";
        }
    }
    $o = $forget('Shares/Alt')['out'];
    same('usb forget: a unit still backed up, a path, an unknown one: refused, with its word', [[], 1], [$bad, preg_match('/why=still_backed_up n=0/', $o)]);
    $w->same('usb forget: refused', $s);
    $w->settings("[share \"Fotos\"]\nmode = kopia\n[share \"Alt\"]\nmode = snapshot\n");
    // no longer backed up: the runs leave it as it is - until the word comes
    $r = $w->night('', [], 'Fotos|maple|single');
    $cur = array_column($w->json('states.json')['units'] ?? [], 'current', 'dir');
    same('usb forget: a share no longer backed up stays on the disk and is named so', [['Shares/Alt' => false, 'Shares/Fotos' => true], []], [$cur, array_diff_key($s, $w->sums())]);
    // killed in the middle of the deleter
    $s = $w->sums('Shares');
    $r = $forget('Shares/Alt', '', 'cut_at _fl_rm "rm -rf" kill');
    $alt = $w->unit('Shares/Alt');
    check('usb forget: killed while it deletes - the half one is no dated folder', !str_contains($r['out'], 'forget rc') && count($alt['states']) === 1 && count(preg_grep('/^weg-/', $alt['rest'])) === 1, $w->log . json_encode($alt));
    $keep = array_filter($s, fn ($d) => str_contains($d, '/Fotos/'), ARRAY_FILTER_USE_KEY);
    $r = $forget('Shares/Alt');
    same('usb forget: ... the second try finishes: nothing of it is left, the room is free, the list on the server without it', [1, '', ['Shares/Fotos']],
        [preg_match('/forget rc=0 why= n=1 left=0/', $r['out']), trim($w->disk('ls -d Test/Shares/Alt 2>/dev/null')), array_column($w->json('states.json')['units'], 'dir')], $w->log);
    $w->same('usb forget: the others', $keep);
    // a disk taken over: another server's folder, as a whole or a unit of it; a dated folder without a valid record stays and is said
    $w->disk('cp -a Test Alt-Server; for f in Alt-Server/Shares/Fotos/.uso/2*.json; do jq -c \'.server_id = "00112233445566ff"\' $f >t && mv t $f; done; mkdir -p Alt-Server/Shares/Hand/2020-01-01_0000; echo mine >Alt-Server/Shares/Hand/2020-01-01_0000/x; mkdir -p Privat; echo p >Privat/p; ln -s Test Link');
    $r = $w->night('', [], 'Fotos|maple|single');
    same('usb forget: another server\'s folder is named, a folder of the user\'s own is not', ['Alt-Server'], $w->json('states.json')['others'] ?? null);
    $readme = $w->disk("cat 'LIESMICH - README.txt'");
    same('usb forget: … in the text on the disk as well, in both languages, the user\'s own not', [1, 1, 0], [preg_match('/^\* Auch von anderen Servern .*in: Alt-Server$/m', $readme), preg_match('/^\* Copies of other servers .*in: Alt-Server$/m', $readme), substr_count($readme, 'Privat')]);
    $s = $w->sums();
    $o = [$forget('', 'Privat')['out'], $forget('', '../x')['out'], $forget('', 'Link')['out']];
    same('usb forget: only a folder that is another server\'s, never a link (here to this server\'s own)', [1, 1, 1], [preg_match('/rc=1 why=unknown n=0/', $o[0]), preg_match('/rc=1 why=folder/', $o[1]), preg_match('/rc=1 why=unknown n=0/', $o[2])], json_encode($o));
    $w->same('usb forget: ... nothing is touched', $s);
    $r = $forget('', 'Alt-Server');
    same('usb forget: ... deleted but for a dated folder nobody can vouch for - that one is said', [1, "Alt-Server/Shares/Hand/2020-01-01_0000/x", 'p'],
        [preg_match('/forget rc=1 why=left n=\d+ left=1/', $r['out']), trim($w->disk('find Alt-Server -type f')), trim($w->disk('cat Privat/p'))], $w->log);
    $w->same('usb forget: this server\'s own states', $keep);
    $w->close('usb forget');
}

/** A source on a disk of its own with bad sectors (device mapper): bad(files) - the middle of a file, the first block of a folder */
final class UsbBadSource
{
    private string $dm;

    public function __construct(private UsbWrite $w, int $mb = 300)
    {
        $this->dm = 'usobad' . getmypid();
        testsDmGuard($w->t, $this->dm);
        $o = $this->sh("truncate -s {$mb}M src.img; mkfs.xfs -q -f src.img; L=\$(losetup -f --show src.img); echo \$L >src.loop; echo \"0 \$(blockdev --getsz \$L) linear \$L 0\" | dmsetup create {$this->dm}; rm -rf src/maple; mkdir src/maple; mount -o noatime /dev/mapper/{$this->dm} src/maple");
        check('usb write: the source\'s own disk is there', trim($o) === '', $o);
    }

    public function sh(string $c): string
    {
        return (string) shell_exec("cd {$this->w->t} && { $c\n} 2>&1");
    }

    /** @param list<string> $files below src/maple; none: all healed */
    public function bad(array $files): void
    {
        $cut = [];
        $this->sh('sync -f src/maple');
        foreach ($files as $f) {
            if (preg_match('/^\s*0: \[[^\]]*\]: (\d+)\.\.(\d+)/m', $this->sh('xfs_bmap ' . shellQuote("src/maple/$f")), $m)) {
                $cut[] = intdiv((int) $m[1] + (is_dir("{$this->w->t}/src/maple/$f") ? 0 : intdiv((int) $m[2] - (int) $m[1], 2)), 8) * 8;
            }
        }
        sort($cut);
        $loop = trim((string) file_get_contents("{$this->w->t}/src.loop"));
        $end = (int) trim($this->sh("blockdev --getsz $loop"));
        $table = '';
        $at = 0;
        foreach (array_unique($cut) as $c) {
            $table .= "$at " . ($c - $at) . " linear $loop $at\n$c 8 error\n";
            $at = $c + 8;
        }
        file_put_contents("{$this->w->t}/table", "$table$at " . ($end - $at) . " linear $loop $at\n");
        $o = $this->sh("umount src/maple; dmsetup suspend {$this->dm}; dmsetup load {$this->dm} table; dmsetup resume {$this->dm}; mount -o noatime /dev/mapper/{$this->dm} src/maple");
        check('usb write: bad sectors where the test wants them', count($cut) === count($files) && trim($o) === '', $o . json_encode($cut));
    }

    public function close(): void
    {
        $this->sh("umount src/maple; dmsetup remove {$this->dm}; losetup -d \$(cat src.loop)");
        check('usb write: the bad-sector disk is let go', !str_contains((string) shell_exec('dmsetup ls'), $this->dm));
    }
}

/** A session that did not end cleanly and the copy it was making: everything it wrote is compared, whatever its checkpoints and its «clean» say; a clean one is called unclean before the first change */
function testUsbWriteDoubt(): void
{
    if (($no = usbWriteNeeds()) !== '') {
        check("usb write: an unfinished copy in doubt - not run here ($no)", true);
        return;
    }
    $w = new UsbWrite('doubt', 600, ['keep' => '60 0 0']);
    $w->src('mkdir a z; for i in $(seq 1 20); do head -c 100000 /dev/urandom >a/$i; done');
    $w->night();
    // the first half copied, one of its files with right size and time and other bytes, the engine killed
    $cut = 'rsync() { if [[ "$1" == -aAXn || "$1" == -n ]]; then command rsync "$@"; return; fi; local to="${@: -1}"; command rsync "${@:1:$#-2}" "--filter=- /z" "${@: -2}"; '
        . 'dd if=/dev/zero of="${to}a/n3" bs=4096 count=10 seek=5 conv=notrunc 2>/dev/null; command touch -r "$T/src/maple/Fotos/a/n3" "${to}a/n3"; boom kill; }';
    $session = "{$w->t}/data/state/target-a0000001/session.json";
    foreach (['its last checkpoint is later than the damage' => '.', 'it calls itself clean' => '.clean = true'] as $what => $more) {
        $w->src('for i in $(seq 1 10); do head -c 300000 /dev/urandom >a/n$i; done; head -c 3000000 /dev/urandom >z/late');
        $s = $w->sums();
        $r = $w->night($cut);
        sleep(3);
        $neu = trim($w->disk('cd Test/Shares/Fotos/.uso; jq -c "' . $more . ' | .checkpoint = ' . time() . '" neu.json >t && cat t >neu.json; rm t; cat neu.json'));
        check("usb write: an unfinished copy of a session that did not end cleanly, $what - the test's fault is there", !str_contains($r['out'], 'result=') && str_contains($neu, '"run":"' . $r['run'] . '"')
            && trim($w->disk("cmp -s Test/Shares/Fotos/.uso/neu/a/n3 {$w->t}/src/maple/Fotos/a/n3 && echo same || echo other")) === 'other', $neu . $w->log);
        $r = $w->night();
        same("usb write: ... $what: it goes on, all it copied is compared, the state is the share; nothing in doubt is left", ['ok', '', true, true, false],
            [$r['result'], $w->diff("Shares/Fotos/{$r['state']}", 'maple/Fotos'), str_contains($r['out'], 'goes on where'), str_contains($r['out'], 'all it copied is compared'), $w->json('states.json')['units'][0]['states'][0]['doubt'] ?? null], $w->log);
        $w->same("usb write: ... $what", $s);
    }
    // the state it was cloned from is in doubt too: what the clone took over would never be compared - begun anew
    $n = $w->night();
    $w->disk("cd Test/Shares/Fotos/{$n['state']}/a; touch -r n5 {$w->t}/ref/t; dd if=/dev/zero of=n5 bs=4096 count=3 seek=2 conv=notrunc 2>/dev/null; touch -r {$w->t}/ref/t n5");
    $w->src('for i in $(seq 1 10); do [ $i = 5 ] || head -c 300000 /dev/urandom >a/n$i; done');
    $w->night($cut);
    unlink($session);                                       // nobody knows anything: the newest state and the copy are in doubt
    $r = $w->night();
    same('usb write: an unfinished copy and the state it began with, both in doubt - begun anew, the new state is the share', ['ok', '', true], [$r['result'], $w->diff("Shares/Fotos/{$r['state']}", 'maple/Fotos'), str_contains($r['out'], 'both in doubt - begun anew')], $w->log);

    // a copy kept clean (nothing wrong with the disk) and gone on with: from the first change on it is not clean any more
    $w->src('head -c 400000 /dev/urandom >a/n1');
    $keep = 'files_suspect() { files_why compare "" "the test says no"; return 1; }';
    $w->night($keep);
    $neu = json_decode($w->disk('cat Test/Shares/Fotos/.uso/neu.json'), true) ?: [];
    same('usb write: a unit without a new state and nothing wrong with the disk: its copy is synced and noted as clean', [true, 'copy', false], [$neu['clean'] ?? null, $neu['phase'] ?? null, $w->json('session.json')['open'] ?? null], $w->log);
    $r = $w->night('_fl_links_apart() { command cp "$1/neu.json" "$T/seen"; boom kill; }');
    $seen = json_decode((string) @file_get_contents("{$w->t}/seen"), true) ?: [];
    same('usb write: ... gone on with: «not clean», by this run, stands on the disk before anything in it changes', [false, $r['run']], [$seen['clean'] ?? null, $seen['run'] ?? null], $w->log);
    $r = $w->night();
    same('usb write: ... cut off there, the next night is right', ['ok', ''], [$r['result'], $w->diff("Shares/Fotos/{$r['state']}", 'maple/Fotos')], $w->log);
    // the disk did not keep it: never «clean»
    $w->src('head -c 410000 /dev/urandom >a/n1');
    $r = $w->night('files_suspect() { : >"$T/late"; files_why compare "" "the test says no"; return 1; }; sync() { if [[ "$1" == -f && -e "$T/late" && ! -e "$T/told" ]]; then : >"$T/told"; echo "Input/output error"; return 1; fi; command sync "$@"; }');
    $neu = json_decode($w->disk('cat Test/Shares/Fotos/.uso/neu.json'), true) ?: [];
    same('usb write: ... its last sync says no: not clean, the disk is blamed and the session stays open', [false, 'disk_error', true], [$neu['clean'] ?? null, $r['why'], $w->json('session.json')['open'] ?? null], $w->log . json_encode($neu));
    @unlink("{$w->t}/late");
    $r = $w->night();
    same('usb write: ... the next night is right', ['ok', ''], [$r['result'], $w->diff("Shares/Fotos/{$r['state']}", 'maple/Fotos')], $w->log);
    $w->close('usb write: an unfinished copy in doubt');
}

/** Names that share a file: parted on the server while a copy with them was cut off; a folder that becomes a further name; every kind of entry into every other */
function testUsbWriteLinks(): void
{
    if (($no = usbWriteNeeds('setfacl')) !== '') {
        check("usb write: links - not run here ($no)", true);
        return;
    }
    $w = new UsbWrite('links', 400, ['keep' => '60 0 0']);
    $w->src('mkdir a; echo base >a/base');
    $w->night();
    $w->src('head -c 300000 /dev/urandom >a/one; ln a/one a/two');
    $c = $w->night('rsync() { if [[ "$1" == -n || "$1" == -aAXn ]]; then command rsync "$@"; return; fi; command rsync "$@"; sleep 1; boom kill; }');
    $linked = trim($w->disk('cd Test/Shares/Fotos/.uso/neu/a && stat -c %h one'));
    $w->src('cp -a a/two a/t2; mv a/t2 a/two; printf XXXX | dd of=a/two bs=1 seek=1000 conv=notrunc 2>/dev/null');
    $r = $w->night();
    same('usb write: two names of one file, cut off after they were copied, parted on the server: each is its own file in the next state', [false, '2', 'ok', ''],
        [str_contains($c['out'], 'result='), $linked, $r['result'], $w->diff("Shares/Fotos/{$r['state']}", 'maple/Fotos')], $w->log);
    $r = $w->night();
    same('usb write: ... and in the one after it', ['ok', ''], [$r['result'], $w->diff("Shares/Fotos/{$r['state']}", 'maple/Fotos')], $w->log);
    $w->close('usb write: names that part');

    // rsync asks for the default ACL of what was a folder and is a second name of a file by then: its exit 23 is no fault of the disk's
    $cases = ['a folder becomes a second name of an older file' => ['echo 1 >a; mkdir b; echo i >b/in', 'rm -r b; ln a b'], 'the other way round, an ACL on the folder' => ['echo 1 >b; mkdir a; setfacl -d -m u:9:rwx a', 'rm -r a; ln b a'],
              'three names' => ['echo 1 >c; ln c d; mkdir a b; echo i >b/in', 'rm -r a b; ln c a; ln c b'], 'links become further names' => ['echo 1 >b; ln -s nowhere a; ln -s /etc c', 'rm a c; ln b a; ln b c']];
    $seen = 0;
    foreach ($cases as $what => [$x, $y]) {
        $w = new UsbWrite('dirlink', 300, ['keep' => '60 0 0']);
        $w->src($x);
        $w->night();
        $w->src($y);
        $s = $w->sums();
        $r = $w->night();
        $seen += (int) str_contains($w->log, 'ACL_TYPE_DEFAULT');
        same("usb write: $what - the same night has a state, exactly the share", ['ok', [], ''], [$r['result'], $r['codes'], $w->diff("Shares/Fotos/{$r['state']}", 'maple/Fotos')], $w->log);
        $w->same("usb write: ... $what", $s);
        $w->close("usb write: $what");
    }
    check('usb write: ... rsync really said it at least once (no longer: the second pass for it can go)', $seen > 0);
    // it says so every time: no state, and never «the disk»
    $w = new UsbWrite('dirlink2', 300);
    $w->src('echo 1 >a');
    $r = $w->night('rsync() { command rsync "$@"; echo "rsync: [generator] get_acl: sys_acl_get_file(b, ACL_TYPE_DEFAULT): Permission denied (13)" >&2; return 23; }');
    same('usb write: ... said in every pass - no state, the reason is rsync\'s, not the disk\'s', ['failed', 1, 'yes'], [$r['result'], preg_match('/item target_files_incomplete .*why=rsync/', $r['out']), $r['why']], $w->log);
    $w->night();
    $r = $w->night('rsync() { command rsync "$@"; echo "rsync: [generator] get_acl: sys_acl_get_file(b, ACL_TYPE_DEFAULT): Permission denied (13)" >&2; printf \'rsync: [sender] send_files failed to open "%s": Permission denied (13)\n\' "${FL_LAYERS[0]}a" >&2; return 23; }', [], 'Fotos|maple|live');
    same('usb write: ... beside a file that can\'t be read: no state either', ['failed', 1, 1], [$r['result'], preg_match('/item target_files_incomplete .*why=rsync/', $r['out']), count($w->unit('Shares/Fotos')['states'])], $w->log);
    $w->close('usb write: an ACL asked for again and again');

    $w = new UsbWrite('types', 400, ['keep' => '60 0 0']);
    $mk = ['file' => 'echo f >N', 'linked' => 'echo f >N; ln N N.l', 'dir' => 'mkdir N; echo i >N/in', 'empty' => 'mkdir N', 'symlink' => 'ln -s nowhere N', 'symdir' => 'ln -s /etc N', 'fifo' => 'mkfifo N', 'dev' => 'mknod N c 1 3'];
    $a = $b = '';
    foreach ($mk as $x => $c) {
        foreach ($mk as $y => $e) {
            if ($x !== $y) {
                $a .= str_replace('N', "$x-$y", $c) . "\n";
                $b .= "rm -rf $x-$y $x-$y.l\n" . str_replace('N', "$x-$y", $e) . "\n";
            }
        }
    }
    $w->src($a);
    $w->night();
    $w->src($b);
    $s = $w->sums();
    $r = $w->night();
    same('usb write: every kind of entry becomes every other one, 56 changes in a night', ['ok', ''], [$r['result'], $w->diff("Shares/Fotos/{$r['state']}", 'maple/Fotos')], $w->log);
    $w->same('usb write: ... kinds', $s);
    $w->close('usb write: kinds');
}

/** A folder that can't be listed: what was deleted, moved or is newly ignored elsewhere goes all the same - from a snapshot and live; a further name of a file that can't be read; a time the disk can't hold */
function testUsbWriteUnlisted(): void
{
    if (($no = usbWriteNeeds('dmsetup', 'xfs_bmap')) !== '') {
        check("usb write: a folder that can't be listed - not run here ($no)", true);
        return;
    }
    foreach (['single', 'live'] as $how) {
        $w = new UsbWrite("unlisted$how", 400, ['keep' => '60 0 0']);
        $s = new UsbBadSource($w);
        $share = "Fotos|maple|$how";
        $w->src('for d in $(seq -w 1 160); do mkdir d$d; for i in $(seq 1 40); do echo "$d $i" >d$d/f$i; done; done; mkdir d030/dir; for i in $(seq 1 600); do echo $i >"d030/dir/a longer name so that the folder has blocks of its own $i"; done;'
            . ' mkdir d100/private d002/private; echo s >d100/private/s; echo s >d002/private/s; mkdir d140/movie; head -c 3000000 /dev/urandom >d140/movie/m.mkv; echo secret >d050/secret; echo secret >d005/secret; echo x >zz; mkdir gone; echo g >gone/g; head -c 200000 /dev/urandom >d007/pair; ln d007/pair d150/pair2');
        $n1 = $w->night('', [], $share);
        $was = trim($w->disk("cd Test/Shares/Fotos/{$n1['state']}; cat d007/pair | sha256sum"));
        $old = $w->sums();
        $w->src('rm d050/secret d005/secret zz; rm -r gone; mv d140/movie d001/movie; echo tonight >d050/f1; head -c 210000 /dev/urandom >d007/pair');
        $w->settings("[share \"Fotos\"]\nmode = kopia\nkopia_ignore = private/\n");
        $s->bad(['Fotos/d030/dir', 'Fotos/d007/pair']);
        $look = fn (string $st) => trim($w->disk("cd Test/Shares/Fotos/$st && { ls -d d050/secret d005/secret zz gone d*/private d*/movie 2>/dev/null | xargs; cat d050/f1; ls d030/dir | wc -l; for f in d007/pair d150/pair2; do sha256sum <\$f; done; }"));
        $want = "d001/movie\ntonight\n600\n$was\n$was";
        // rsync says again and again that it deleted nothing: never called whole
        $r = $w->night('rsync() { command rsync "$@"; local rc=$?; [[ "$1" == -n ]] || echo "IO error encountered -- skipping file deletion"; return $rc; }', [], $share);
        same("usb write: ($how) rsync says that it deleted nothing, in every pass - no new state, and why", ['failed', 1, 1], [$r['result'], count($w->unit('Shares/Fotos')['states']), preg_match('/item target_files_incomplete .*why=not_deleted/', $r['out'])], $w->log);
        for ($n = 2; $n <= 3; $n++) {
            $r = $w->night('', [], $share);
            $miss = array_column($w->record('Shares/Fotos', $r['state'])['missed'] ?? [], 'from', 'path');
            ksort($miss);
            same("usb write: ($how) night $n with a folder that can't be listed: what was deleted, moved or is ignored since is gone everywhere, the folder is as it last was; an unreadable file with two names is whole under both",
                [$want, ['d007/pair' => $n1['state'], 'd030/dir' => $n1['state'], 'd150/pair2' => $n1['state']], true], [$look($r['state']), $miss, in_array('target_files_missed', $r['codes'], true)], $w->log);
        }
        $w->same("usb write: ($how) ... a folder that can't be listed", $old);
        $s->bad([]);
        $w->settings("[share \"Fotos\"]\nmode = kopia\n");
        $r = $w->night('', [], $share);
        same("usb write: ($how) ... it can be listed again: exactly the share", ['ok', '', []], [$r['result'], $w->diff("Shares/Fotos/{$r['state']}", 'maple/Fotos'), $w->record('Shares/Fotos', $r['state'])['missed'] ?? null], $w->log);
        $s->close();
        $w->close("usb write: ($how) a folder that can't be listed");
    }

    // a time XFS can't hold (Windows' 1601, on a disk that can) is named as different for ever - beside a file that can't be read
    $w = new UsbWrite('clamp', 500, ['keep' => '60 0 0']);
    $s = new UsbBadSource($w);
    $two = 'Fotos|maple,disk1|split';
    $w->src('mkdir a; head -c 200000 /dev/urandom >a/bad; echo x >a/x');
    $w->src('mkdir b; echo old >b/win; echo far >b/far; touch -d "1601-01-01 UTC" b/win; touch -d "2600-01-01 UTC" b/far', 'disk1/Fotos');
    $w->disks(['disk1' => 'Mounted']);
    if (trim($w->src('stat -c %Y b/win', 'disk1/Fotos')) !== '-11644473600') {
        check('usb write: a time of 1601 - not run here (the test\'s folder can\'t hold it)', true);
    } else {
        $w->night('', [], $two);
        $w->src('touch a/bad; echo new >a/new');
        $s->bad(['Fotos/a/bad']);
        $old = $w->sums();
        $r = $w->night('', [], $two);
        same('usb write: one file of 1601, one of 2600 and one that can\'t be read: a state all the same, only the last one named', [['a/bad'], 'new', 'old', 'far'],
            [array_column($w->record('Shares/Fotos', $r['state'])['missed'] ?? [], 'path'), ...explode("\n", trim($w->disk("cd Test/Shares/Fotos/{$r['state']} && cat a/new b/win b/far")))], $w->log);
        $w->same('usb write: ... 1601', $old);
        // the disk has another time than the nearest one: something is wrong, and it says so
        $n = count($w->unit('Shares/Fotos')['states']);
        $r = $w->night('rsync() { command rsync "$@"; local rc=$?; [[ "$1" == -n || "$1" == -aAXn ]] || command touch -d "2001-01-01 UTC" "${@: -1}b/win"; return $rc; }', [], $two);
        same('usb write: ... with another time on the disk than the nearest it can hold: no state', ['failed', $n], [$r['result'], count($w->unit('Shares/Fotos')['states'])], $w->log);
    }
    $s->close();
    $w->close('usb write: a time the disk can\'t hold');
}

/** A disk the last state did not know is missing; what lib/parts.sh remembers is asked, not remembered again; its click counts */
function testUsbWriteNewDisk(): void
{
    if (($no = usbWriteNeeds()) !== '') {
        check("usb write: a disk nobody knew - not run here ($no)", true);
        return;
    }
    $set = "[share \"Fotos\"]\nmode = kopia\n[share \"Zwei\"]\nmode = kopia\n[share \"UnraidSecretaryOffice\"]\nmode = snapshot\n[app \"db\"]\nkopia = yes\nfolder = appdata/db\n";
    $w = new UsbWrite('newdisk', 400, ['keep' => '60 0 0'], $set);
    $cfg = fn (string $s, string $use, string $inc = '') => file_put_contents("{$w->t}/shares/$s.cfg", "shareInclude=\"$inc\"\nshareExclude=\"\"\nshareUseCache=\"$use\"\nshareCachePool=\"maple\"\nshareCachePool2=\"\"\n");
    $cfg('Fotos', 'yes');
    foreach (['Zwei', 'UnraidSecretaryOffice', 'appdata'] as $s) {
        $cfg($s, 'only');
    }
    $w->src('mkdir a b; for i in $(seq 1 50); do head -c 2000 /dev/urandom >a/$i; head -c 1000 /dev/urandom >b/$i; done');
    $w->src('echo z >z', 'maple/Zwei');
    $w->src('mkdir -p backup/apps/db; echo "{}" >backup/apps/db/manifest.json', 'maple/UnraidSecretaryOffice');
    $w->src('mkdir db; echo d >db/d', 'maple/appdata');
    $w->disks(['disk1' => 'Mounted', 'disk2' => 'Mounted']);
    $all = 'Fotos|maple|single Zwei|maple|single UnraidSecretaryOffice|maple|single appdata|maple|single';
    $r = $w->night('', [], $all);
    same('usb write: a share on its pool only', ['ok', ['maple']], [$r['result'], $w->record('Shares/Fotos', $r['state'])['bases'] ?? null], $w->log);
    $last = fn (string $u) => (fn ($l) => [$l['result'] ?? null, $l['code'] ?? null, $l['value'] ?? null])(array_column($w->json('states.json')['units'] ?? [], 'last', 'dir')[$u] ?? []);
    // the mover takes b to disk1, which held nothing of the share; the next night it is the one that broke
    $w->src('mkdir -p ../../disk1/Fotos; mv b ../../disk1/Fotos/');
    $w->disks(['disk1' => 'Unmountable: Wrong or no file system', 'disk2' => 'Mounted']);
    $s = array_filter($w->sums(), fn ($d) => str_starts_with($d, 'Shares/Fotos/'), ARRAY_FILTER_USE_KEY);
    $fotos = fn () => array_filter($w->sums(), fn ($d) => str_starts_with($d, 'Shares/Fotos/'), ARRAY_FILTER_USE_KEY);
    $r = $w->night('', [], $all);
    same('usb write: the mover brought files to a disk that held none of the share, and it is not mounted the next night: held, said, its state untouched; a share that can\'t lie there goes on', [['held', 'disk_missing', 'disk1'], true, $s, ['ok', null, null]],
        [$last('Shares/Fotos'), (bool) preg_match('/item target_files_held .*unit=Shares\/Fotos why=disk_missing value=disk1/', $r['out']), $fotos(), $last('Shares/Zwei')], $w->log);
    $cfg('Fotos', 'yes', 'disk2');
    $r = $w->night('', [], $all);
    same('usb write: ... the disk not among those the share may use, and no state knows it: nothing to wait for', ['ok', null, null], $last('Shares/Fotos'), $w->log);
    $cfg('Fotos', 'yes');
    $w->disks(['disk1' => 'Mounted', 'disk2' => 'Mounted']);
    $w->src('mv ../../disk1/Fotos/b .');
    $r = $w->night('', [], 'Fotos|maple,disk1|split Zwei|maple|single UnraidSecretaryOffice|maple|single appdata|maple|single');

    // lib/parts.sh has notes: its hold counts - also for what it took out of the plan -, the last state's record doesn't
    $parts = fn (string $share, string $item) => "PM_STATE=ours; declare -gA PART_SHARE=($share) PART_ITEM=($item) PART_NAME=([base:disk1]=disk1) PART_OK=(); PLAN_KOPIA=( Zwei ); PLAN_KITEMS=(); ";
    $s = $w->sums();
    $r = $w->night($parts('[Fotos]=base:disk1', '[app:db]=base:disk1'), [], $all);
    same('usb write: parts.sh holds a share and an app: no new state, its reason in states.json, not said a second time (the run has); the others go on',
        [['held', 'part_missing', 'disk1'], ['held', 'part_missing', 'disk1'], [], ['ok', null, null], 'warnings'], [$last('Shares/Fotos'), $last('Apps/db'), $r['codes'], $last('Shares/Zwei'), $r['result']], $w->log);
    $w->same('usb write: ... parts.sh', $s);
    $r = $w->night($parts('[UnraidSecretaryOffice]=base:disk1', '') . 'PLAN_KITEMS=( "app|db|db" );', [], $all);
    same('usb write: ... it holds the backup place\'s share: that waits, an app with nothing missing doesn\'t (as in Kopia)', [['held', 'part_missing', 'disk1'], ['ok', null, null]], [$last('Shares/UnraidSecretaryOffice'), $last('Apps/db')], $w->log);
    $n1 = count($w->unit('Shares/Fotos')['states']);
    $cfg('Fotos', 'only');
    $w->disks(['disk1' => 'Unmountable: Wrong or no file system', 'disk2' => 'Mounted']);
    $w->src('rm -r b');
    $r = $w->night('PM_STATE=ours; declare -gA PM_SHARE=([Fotos]=1 [Zwei]=1 [appdata]=1 [UnraidSecretaryOffice]=1) PART_SHARE=() PART_ITEM=() PART_NAME=() PART_OK=(); unset "INV_BASE_PATH[disk1]";', [], $all);
    same('usb write: ... it holds nothing («That\'s intended…»): the share goes on although the last state had files there, and nothing is suspicious', [['ok', null, null], $n1 + 1, null],
        [$last('Shares/Fotos'), count($w->unit('Shares/Fotos')['states']), $w->record('Shares/Fotos', $r['state'])['suspect'] ?? null], $w->log);
    $w->close('usb write: a disk nobody knew');
}

/**
 * Review M1: the flash stick died - this server's id is a new one, the data folder stayed. The disk's marker names the old id: the
 * next run writes nothing there and says why (Mr. Backupsy and Mr. Restori go by result.json). Taken over as the replacement (Mr.
 * Restori: the new id, the old one as heir_of - testUsbFilesRestoreNewStick), the next run writes again, its old states its own.
 */
function testUsbWriteNewStick(): void
{
    if (($no = usbWriteNeeds()) !== '') {
        check("usb write: new stick - not run here ($no)", true);
        return;
    }
    $w = new UsbWrite('stick');
    $w->src('mkdir a; for i in $(seq 1 5); do echo "a $i" >a/$i; done');
    $n1 = $w->night();
    same('usb write new stick: the first night writes', 'ok', $n1['result'], $w->log);
    $before = $w->sums();
    $old = $w->server();
    file_put_contents("{$w->t}/var.ini", "mdState=\"STARTED\"\nfsState=\"Started\"\nregGUID=\"9999-8888-abcd-0123456789AB\"\n");
    $new = substr(hash('sha256', 'uso-target:9999-8888-ABCD-0123456789AB'), 0, 16);
    $w->src('echo b >a/b');
    $n2 = $w->night();
    $res = $w->json('result.json');
    same('usb write new stick: the next night - the disk is another server\'s by its marker: nothing written, said with its code; result.json says why, with its time',
        ['other_server', true, 'other_server', true, [$n1['state']]],
        [$n2['why'], in_array('target_other_server', $n2['codes'], true), $res['why'] ?? null, ($res['finished'] ?? 0) > 0, $w->unit('Shares/Fotos')['states']], $w->log . json_encode($res));
    $w->same('usb write new stick: not written', $before);
    // Mr. Restori's «Take it over as this server's»: the marker anew with this server's id, the old one as heir_of
    $w->disk('printf %s ' . shellQuote((string) json_encode(['v' => 1, 'id' => UsbWrite::ID, 'mode' => 'files', 'server_id' => $new, 'server_name' => 'Test', 'folder' => 'Test',
        'created' => '2026-12-07T14:02', 'heir_of' => [$old]])) . ' >' . TARGET_MARKER);
    $n3 = $w->night();
    $r = $w->record('Shares/Fotos', $n3['state']);
    same('usb write new stick: taken over - the next night writes again, on the old state (its own now), which stays',
        ['ok', [$n1['state'], $n3['state']], $new, $n1['state'], ''], [$n3['result'], $w->unit('Shares/Fotos')['states'], $r['server_id'] ?? null, $r['base'] ?? null, $w->diff("Shares/Fotos/{$n3['state']}", 'maple/Fotos')],
        $w->log . json_encode($r));
    $w->same('usb write new stick: the old state', $before);
    $w->close('usb write new stick');
}

/** Can something of a share lie there? Only on a disk that was mounted once: a new one, not formatted yet, holds nothing up; the user's yes for one that is gone; what counts the first time, without a memory */
function testUsbWriteSeen(): void
{
    if (($no = usbWriteNeeds()) !== '') {
        check("usb write: a disk that never was - not run here ($no)", true);
        return;
    }
    $w = new UsbWrite('seen', 400, ['keep' => '60 0 0']);
    $w->src('mkdir a; for i in $(seq 1 20); do echo "a $i" >a/$i; done');
    $file = "{$w->t}/data/state/disks-seen.json";
    $seen = function () use ($file): array {
        $l = array_keys((json_decode((string) @file_get_contents($file), true) ?: [])['disks'] ?? []);
        sort($l);
        return $l;
    };
    $yes = fn () => array_keys((json_decode((string) @file_get_contents("{$w->t}/data/state/meant-empty.json"), true) ?: [])['accepted'] ?? []);
    $say = fn (string $how, string $k) => json_decode((string) strtok((string) preg_replace('/^(?!\{).*\n/m', '', $w->night('', ['MODE' => 'meant', 'HOW' => $how, 'UNIT' => $k], 'Fotos|maple|single', 0)['out']), "\n"), true) ?: [];
    $last = fn () => (fn ($l) => [$l['result'] ?? null, $l['code'] ?? null, $l['value'] ?? null])($w->json('states.json')['units'][0]['last'] ?? []);
    $new = ['fsStatus' => 'Unmountable: Unsupported or no file system', 'fsType' => 'auto'];
    $gone = 'Unmountable: Wrong or no file system';
    $on = ['disk1' => 'Mounted'];
    $blank = trim((string) shell_exec("truncate -s 300M {$w->t}/blank.img; losetup -f --show {$w->t}/blank.img"));
    $dirty = trim((string) shell_exec("truncate -s 300M {$w->t}/dirty.img; printf remains | dd of={$w->t}/dirty.img bs=1 seek=40000 conv=notrunc 2>/dev/null; losetup -f --show {$w->t}/dirty.img"));
    $ids = fn (string $n) => (json_decode((string) @file_get_contents($file), true) ?: [])['disks'][$n]['ids'] ?? null;
    $w->md('md1p1', 'aaaa1111-0001');
    $w->md('md6p1', null, $blank);
    // whoever reads a device is noted: a sleeping one never is
    $ask = 'blkid() { echo "$*" >>"$T/asked"; echo "blkid: a warning" >&2; command blkid "$@"; }';

    $w->disks($on);
    $w->night($ask);
    same('usb write: what is mounted is noted, with its filesystem\'s id: an array disk\'s from udev, the disk itself is not read; a pool\'s from Unraid', [['disk1', 'maple'], ['aaaa1111-0001'], 1, false], [$seen(), $ids('disk1'), preg_match('/^\d{20}$/', $ids('maple')[0] ?? ''), file_exists("{$w->t}/asked")], $w->log);
    $w->md('md2p1', null, $w->dev);
    $w->disks($on + ['disk2' => ['fsStatus' => 'Mounted', 'spundown' => '1']]);
    $w->night($ask, ['MODE' => 'seen']);
    $a = [$ids('disk2'), file_exists("{$w->t}/asked")];
    $w->disks($on + ['disk2' => 'Mounted']);
    $w->night($ask, ['MODE' => 'seen']);
    $real = trim((string) shell_exec("blkid -p -o value -s UUID {$w->dev}"));
    same('usb write: ... udev has no note of one: asleep it is noted by its name alone and not read, awake the disk itself is asked', [[[], false], [$real], true], [$a, $ids('disk2'), file_exists("{$w->t}/asked")], $w->log);
    $got = [];
    for ($i = 1; $i <= 3; $i++) {
        $w->src("echo $i >a/night");
        $w->disks($on + ['disk6' => $new]);
        $r = $w->night();
        $got[] = [$r['result'], $r['codes'], $w->diff("Shares/Fotos/{$r['state']}", 'maple/Fotos'), str_contains($r['out'], 'disk6 has no file system yet')];
    }
    same('usb write: a new disk in the array, not formatted yet, three nights: the share is copied every night, nothing but a hint in the run', [array_fill(0, 3, ['ok', [], '', true]), ['disk1', 'disk2', 'maple']], [$got, $seen()], $w->log);
    // formatted, and the next night it is the one that is broken. Beside it another one
    $w->disks($on + ['disk6' => 'Mounted']);
    $w->night();
    $s = $w->sums();
    $w->disks($on + ['disk6' => $new]);
    $r = $w->night();
    same('usb write: ... formatted and mounted once, then not any more, with the very same words of Unraid\'s: held, its state untouched', [['held', 'disk_missing', 'disk6'], ['target_files_held'], $s], [$last(), $r['codes'], $w->sums()], $w->log);
    $w->disks(['disk1' => $gone, 'disk6' => $new]);
    $r = $w->night();
    same('usb write: ... two that are missing: both named, with the way out', [['held', 'disk_missing', 'disk1,disk6'], true], [$last(), str_contains($r['out'], 'disk1, disk6 are not mounted') && str_contains($r['out'], 'That\'s intended')], $w->log);
    // the user's yes, while the disk is still assigned
    same('usb write: «That\'s intended…» for a disk that is there, or that nobody knows: refused', ['not_missing', 'not_missing', []], [$say('accept', 'base:maple')['why'] ?? null, $say('accept', 'base:disk9')['why'] ?? null, $yes()], $w->log);
    same('usb write: ... for one of the two', [true, 'base:disk6', 'disk6'], (fn ($j) => [$j['ok'] ?? null, $j['key'] ?? null, $j['name'] ?? null])($say('accept', 'base:disk6')), $w->log);
    $w->night();
    $one = $last();
    $say('accept', 'base:disk1');
    $w->src('echo yes >a/night');
    $r1 = $w->night();
    $r2 = $w->night();
    same('usb write: ... the other one still holds it; with both the share is copied, night after night, nothing said but a hint', [['held', 'disk_missing', 'disk1'], 'ok', [], 'ok', [], '', true],
        [$one, $r1['result'], $r1['codes'], $r2['result'], $r2['codes'], $w->diff("Shares/Fotos/{$r2['state']}", 'maple/Fotos'), str_contains($r2['out'], 'disk6 is not mounted - you said')], $w->log);
    same('usb write: ... taken back: held again', [true, ['held', 'disk_missing', 'disk1']], [$say('undo', 'base:disk1')['ok'] ?? null, ($w->night() ? $last() : null)], $w->log);
    $say('accept', 'base:disk1');
    $w->disks(['disk1' => $gone, 'disk6' => 'Mounted']);
    $w->night('', ['MODE' => 'seen']);                      // the plugin's look, by day; no run sees it mounted
    $after = $yes();
    $w->disks(['disk1' => $gone, 'disk6' => $new]);
    $w->night();
    same('usb write: ... mounted again for a moment, seen by the office alone: the yes for that disk is over, the other one\'s is not', [['base:disk1'], ['held', 'disk_missing', 'disk6']], [$after, $last()], $w->log);
    // seen by the office alone, never by a run
    $w->disks($on + ['disk6' => 'Mounted', 'disk7' => 'Mounted']);
    $w->night('', ['MODE' => 'seen']);
    $w->disks($on + ['disk6' => 'Mounted', 'disk7' => $new]);
    $w->night();
    same('usb write: a disk only the office ever saw mounted, gone at night: held', ['held', 'disk_missing', 'disk7'], $last(), $w->log);
    // the filesystem that was disk1's, in another slot
    $w->md('md9p1', 'aaaa1111-0001');
    $w->disks(['disk6' => 'Mounted', 'disk7' => 'Mounted', 'disk9' => ['fsStatus' => $gone, 'fsType' => 'auto', 'spundown' => '1']]);
    $w->night();
    $a = $last();
    $w->md('md9p1', 'bbbb1111-0001');
    file_put_contents($file, json_encode(['v' => 1, 'disks' => array_diff_key((json_decode((string) file_get_contents($file), true) ?: [])['disks'] ?? [], ['disk9' => 1])]));
    $w->night();
    same('usb write: a known filesystem under a name nobody knows: held; an unknown one there: not', [['held', 'disk_missing', 'disk9'], ['ok', null, null]], [$a, $last()], $w->log);

    // without a memory: formatted once, as far as Unraid and the disk itself can tell - in doubt yes. And it stays so in the nights after
    $pool = ['fsStatus' => 'Unmountable: Unsupported or no file system', 'fsType' => 'auto', 'uuid' => ''];
    $cases = [
        // what => [its name, as Unraid has it, its device, held, noted]
        'a new array disk, blank' => ['disk6', $new, $blank, false, true],
        'an array disk with a filesystem Unraid can\'t use' => ['disk6', $new, $w->dev, true, true],
        'an array disk without a filesystem, but not blank' => ['disk6', $new, $dirty, true, true],
        'an array disk that can\'t be read' => ['disk6', $new, '', true, true],
        'an array disk whose device Unraid doesn\'t name (no uuid is no sign)' => ['disk6', ['deviceSb' => null] + $new, $blank, true, true],
        'a new array disk, blank, its type chosen already' => ['disk6', ['fsType' => 'zfs'] + $new, $blank, false, true],
        'unmountable for another reason' => ['disk6', ['fsStatus' => 'Unmountable: Unsupported partition layout'] + $new, $blank, true, true],
        'a new pool, blank, its type chosen already' => ['oak', ['fsType' => 'zfs'] + $pool, $blank, false, true],
        'a pool without a filesystem, but not blank' => ['oak', $pool, $dirty, true, true],
        'a new pool whose device Unraid doesn\'t name' => ['oak', ['deviceSb' => null] + $pool, '', false, true],
        'one whose type is known' => ['oak', ['deviceSb' => null, 'fsType' => 'zfs'] + $pool, '', true, true],
        'a pool whose uuid Unraid knows' => ['oak', ['uuid' => '11056283100434325373'] + $pool, $blank, true, true],
        'Unraid is still at it' => ['disk6', ['fsStatus' => 'Mounting'] + $new, $blank, true, false],
    ];
    foreach ($cases as $what => [$name, $disk, $device, $held, $noted]) {
        @unlink($file);
        $w->md($name === 'oak' ? 'nvme-oakp1' : 'md6p1', null, $device);
        $w->disks([$name => $disk]);
        $w->src('date +%N >a/night');
        $w->night();
        $l1 = $last();
        $f1 = is_file($file);
        $w->src('date +%N >a/night');
        $w->night();
        $want = $held ? ['held', 'disk_missing', $name] : ['ok', null, null];
        same("usb write: no memory yet, $what: " . ($held ? 'held' : 'nobody waits for it') . ', in the next night too', [$want, $want, $noted], [$l1, $last(), $f1], $w->log);
    }
    $w->md('md6p1', null, $blank);
    $w->disks(['disk6' => $new]);
    $w->night();
    same('usb write: ... once Unraid is through: a new disk', ['ok', null, null], $last(), $w->log);
    // F7: the very first look, and the disk sleeps: not read - the doubt, also once it is awake (its name is noted)
    @unlink($file);
    @unlink("{$w->t}/asked");
    $w->md('md6p1', null, $blank);
    $w->disks(['disk6' => ['spundown' => '1'] + $new]);
    $ask .= '; head() { [[ "${*: -1}" != "$T/dev/"* ]] || echo "head $*" >>"$T/asked"; command head "$@"; }';
    $w->night($ask, ['MODE' => 'seen']);
    $a = [$seen(), file_exists("{$w->t}/asked")];
    $w->night($ask);
    same('usb write: no memory yet, an unformatted disk that sleeps: not read, held as one that may have been formatted once', [[['disk6', 'maple'], false], ['held', 'disk_missing', 'disk6'], false], [$a, $last(), file_exists("{$w->t}/asked")], $w->log);
    @unlink($file);
    $w->disks(['disk6' => $new]);
    $w->night($ask, ['MODE' => 'seen']);
    same('usb write: ... awake it is read, and blank: a new one', [['maple'], true], [$seen(), file_exists("{$w->t}/asked")], $w->log);
    // a file nobody can read is no memory; one that can't be written ends nothing
    file_put_contents($file, '{"v":1,"disks":');
    $w->md('md6p1', null, $dirty);
    $w->disks(['disk6' => $new]);
    $w->night();
    same('usb write: a memory that can\'t be read counts as none, and is written anew', [['held', 'disk_missing', 'disk6'], ['disk6', 'maple']], [$last(), $seen()], $w->log);
    @unlink($file);
    $w->md('md6p1', null, $blank);
    $w->disks(['disk6' => $new]);
    $r = $w->night('files_state_edit() { return 1; }');
    same('usb write: one that can\'t be written: said, the share is copied', ['ok', true], [$r['result'], str_contains($r['out'], 'could not be noted')], $w->log);
    shell_exec("losetup -d $blank; losetup -d $dirty");
    $w->close('usb write: a disk that never was');
}

/** agent.sh's look at what is mounted: the engine hears of it when it has changed, not every five minutes */
function testUsbWriteLook(): void
{
    $t = (string) realpath(sys_get_temp_dir()) . '/office-tests-usbwrite-look-' . getmypid();
    exec('rm -rf ' . shellQuote($t));
    foreach (['plugin/backup', 'run', 'bin', 'data/unraid-backup'] as $d) {
        mkdir("$t/$d", 0700, true);
    }
    file_put_contents("$t/bin/timeout", "#!/bin/bash\nshift 3\nexec \"\$@\"\n");
    chmod("$t/bin/timeout", 0755);
    file_put_contents("$t/plugin/backup/backup.sh", "echo \"\$* \$UB_DATA\" >>$t/asked\nexit \$(cat $t/rc)\n");
    file_put_contents("$t/rc", '0');
    $state = fn (string $s) => file_put_contents("$t/var.ini", "fsState=\"$s\"\n");
    $disks = fn (array $l, string $serial = 'A_') => file_put_contents("$t/disks.ini", implode('', array_map(fn ($n, $s) => "[\"$n\"]\nname=\"$n\"\nid=\"$serial$n\"\n" . (str_starts_with($n, 'disk') ? '' : "uuid=\"11056283100434325373\"\n") . "fsStatus=\"$s\"\ntemp=\"" . random_int(20, 40) . "\"\n", array_keys($l), $l)));
    $look = function () use ($t): int {
        @unlink("$t/asked");
        exec('bash -c ' . shellQuote("export PATH=$t/bin:\$PATH; source " . shellQuote(OFFICE_DIR . '/plugin/scripts/agent.sh') . "; DIR=$t/plugin; RUN=$t/run; DISKS_SEEN=$t/run/disks-seen; DISKS_INI=$t/disks.ini; VAR_INI=$t/var.ini; data_dir() { echo $t/data; }; disks_seen") . ' 2>&1');
        $l = @file("$t/asked", FILE_IGNORE_NEW_LINES) ?: [];
        return array_unique($l) === ["--seen $t/data/unraid-backup"] ? count($l) : -count($l);
    };
    $got = [];
    $state('Stopped');
    $disks(['maple' => 'Mounted', 'disk1' => 'Mounted']);
    touch("$t/data/unraid-backup/settings.ini");
    $got['the array is stopped'] = $look();
    $state('Started');
    $got['the first look after a boot'] = $look();
    $disks(['maple' => 'Mounted', 'disk1' => 'Mounted']);
    $got['only its temperatures changed'] = $look();
    $disks(['maple' => 'Mounted', 'disk1' => 'Mounted', 'disk6' => 'Unmountable: Unsupported or no file system']);
    $got['a disk that is not mounted'] = $look();
    $disks(['maple' => 'Mounted', 'disk1' => 'Mounted', 'disk6' => 'Mounted']);
    file_put_contents("$t/rc", '1');
    $got['mounted, the engine can\'t note it'] = $look();
    file_put_contents("$t/rc", '0');
    $got['... asked again'] = $look();
    $got['... and then no more'] = $look();
    $disks(['maple' => 'Mounted', 'disk6' => 'Mounted']);
    $got['one is gone'] = $look();
    $disks(['maple' => 'Mounted', 'disk6' => 'Mounted'], 'B_');
    $got['another disk in the same place'] = $look();
    unlink("$t/data/unraid-backup/settings.ini");
    $disks(['maple' => 'Mounted']);
    $got['the engine is not set up'] = $look();
    same('usb look: the engine is asked to note what is mounted exactly when that has changed',
        ['the array is stopped' => 0, 'the first look after a boot' => 1, 'only its temperatures changed' => 0, 'a disk that is not mounted' => 0, 'mounted, the engine can\'t note it' => 1, '... asked again' => 1, '... and then no more' => 0, 'one is gone' => 1, 'another disk in the same place' => 1, 'the engine is not set up' => 0], $got);
    check('usb look: agent.sh watch does it, every five minutes', (bool) preg_match('/^    watch\)     watch; disks_seen ;;$/m', (string) file_get_contents(OFFICE_DIR . '/plugin/scripts/agent.sh')));
    exec('rm -rf ' . shellQuote($t));
}

/** A file the state has gets a second name on the server: rsync 3.5.1 with -H and --compare-dest waits for ever then - the looks beforehand go without -H (review F6c) */
function testUsbWriteSecondName(): void
{
    if (($no = usbWriteNeeds()) !== '') {
        check("usb write: a second name while something is measured - not run here ($no)", true);
        return;
    }
    // an open loss: which state is nearer is looked at before the copy
    $w = new UsbWrite('secondloss', 400, ['keep' => '7 4 6'], "[share \"Alt\"]\nmode = kopia\n[share \"Fotos\"]\nmode = kopia\n");
    $w->env = ['UB_FILES_STALL' => 15];
    $w->src('mkdir a b; for i in $(seq 1 1500); do echo $i >a/$i; echo $i >b/$i; done', 'maple/Alt');
    $w->src('echo photo >p');
    $all = 'Alt|maple|single Fotos|maple|single';
    $w->night('', [], $all);
    $w->src('rm -rf b; rm a/1*', 'maple/Alt');
    $w->night('', [], $all);
    $w->src('ln a/2 a/2-linked', 'maple/Alt');
    $r = $w->night('', [], $all);
    same('usb write: a file gets a second name while a loss is open: both shares have their state, the links with it', ['yes', 3, 3, ''],
        [$r['why'], count($w->unit('Shares/Alt')['states']), count($w->unit('Shares/Fotos')['states']), is_string($r['state']) ? $w->diff("Shares/Alt/{$r['state']}", 'maple/Alt') : 'no state'], $w->log);
    $w->close('usb write: a second name while a loss is open');
    // a unit that does not fit: what it needs is measured
    $w = new UsbWrite('secondneed', 400, ['keep' => '7 4 6'], "[share \"Gross\"]\nmode = kopia\n[share \"Fotos\"]\nmode = kopia\n");
    $w->env = ['UB_FILES_ROOM' => 20000000, 'UB_FILES_STALL' => 15];
    $w->src('echo x >one', 'maple/Gross');
    $w->src('echo photo >p');
    $all = 'Gross|maple|single Fotos|maple|single';
    $w->night('', [], $all);
    $w->src('ln one two; head -c 450000000 /dev/urandom >big', 'maple/Gross');
    foreach ([false, true] as $i => $again) {
        $w->src("echo $i >p");
        $r = $w->night('rsync() { command rsync --bwlimit=150000 "$@"; }', [], $all);
        same('usb write: ... in a share that does not fit' . ($again ? ', the night after (not tried)' : '') . ': said and remembered, the one behind it is copied', ['yes', ['target_files_no_room'], ['Shares/Gross'], $again, 2 + $i],
            [$r['why'], $r['codes'], array_keys($w->json('noroom.json') ?? []), str_contains($r['out'], 'not tried'), count($w->unit('Shares/Fotos')['states'])], $w->log);
    }
    $w->close('usb write: a second name in a share that does not fit');
}

/** One unit that does not fit: named, with what it needs and what is free; the ones behind it are copied every night; not written to the limit night after night */
function testUsbWriteTooBig(): void
{
    if (($no = usbWriteNeeds()) !== '') {
        check("usb write: a unit that does not fit - not run here ($no)", true);
        return;
    }
    $set = "[share \"UnraidSecretaryOffice\"]\nmode = snapshot\n[share \"Fotos\"]\nmode = kopia\n[vm \"win\"]\nkopia = yes\nfolder = domains/win\n";
    $w = new UsbWrite('toobig', 400, ['keep' => '60 0 0'], $set);
    $w->env = ['UB_FILES_ROOM' => 20000000];
    $w->src('mkdir -p backup/vms/win; echo "{\"disks\": []}" >backup/vms/win/manifest.json', 'maple/UnraidSecretaryOffice');
    $w->src('mkdir win; head -c 1000000 /dev/urandom >win/vdisk1.img', 'maple/domains');
    $w->src('echo photo >p');
    $all = 'Fotos|maple|single UnraidSecretaryOffice|maple|single domains|maple|single';
    $slow = 'rsync() { command rsync --bwlimit=100000 "$@"; }';
    $w->night('', [], $all);
    $w->src('head -c 450000000 /dev/urandom >win/vdisk1.img', 'maple/domains');
    $noroom = fn () => $w->json('noroom.json')['VMs/win'] ?? null;
    $item = '/item target_files_no_room .*unit=VMs\/win need=(\d+) free=(\d+) room=20000000/';
    for ($i = 2; $i <= 3; $i++) {
        $w->src("echo $i >p");
        $s = $w->sums();
        $r = $w->night($slow, [], $all);
        preg_match($item, $r['out'], $m);
        $u = $w->unit('VMs/win');
        same("usb write: a VM larger than the disk, night $i: the photos behind it are copied; the VM is named with what it needs and what is free; its older state stays, nothing half is left, the disk is not called full",
            ['warnings', 'yes', "$i", '', 1, [], ['target_files_no_room'], true, true, $i === 3],
            [$r['result'], $r['why'], trim($w->disk("cat Test/Shares/Fotos/{$r['state']}/p")), $w->diff("Shares/Fotos/{$r['state']}", 'maple/Fotos'), count($u['states']), $u['rest'], $r['codes'],
             (int) ($m[1] ?? 0) >= 450000000 && (int) ($m[1] ?? 0) < 460000000, (int) ($m[2] ?? 0) > 200000000 && (int) ($m[2] ?? 0) < 400000000, str_contains($r['out'], 'not tried')], $w->log);
        $w->same("usb write: ... night $i", $s);
    }
    $last = array_column($w->json('states.json')['units'] ?? [], 'last', 'dir')['VMs/win'] ?? [];
    same('usb write: ... states.json says why', ['failed', 'no_room'], [$last['result'] ?? null, $last['code'] ?? null], json_encode($last));
    $f = "{$w->t}/data/state/target-a0000001/noroom.json";
    $at = $noroom()['at'] ?? 0;
    file_put_contents($f, json_encode(['VMs/win' => ['at' => time() - 700000] + (array) $noroom()]));
    $r = $w->night($slow, [], $all);
    same('usb write: ... a week later it is tried once more', [false, ['target_files_no_room'], true], [str_contains($r['out'], 'not tried'), $r['codes'], ($noroom()['at'] ?? 0) >= $at], $w->log);
    $w->src('head -c 2000000 /dev/urandom >win/vdisk1.img', 'maple/domains');
    $r = $w->night('', [], $all);
    same('usb write: ... it needs less: tried the next night, has a state, and nothing is remembered', ['ok', 2, null], [$r['result'], count($w->unit('VMs/win')['states']), $noroom()], $w->log);
    // a FIRST copy that does not fit, others there: its unfinished copy goes as well - they need the room
    $w->settings($set . "[share \"Voll\"]\nmode = kopia\n[share \"Ende\"]\nmode = kopia\n");
    $w->src('head -c 450000000 /dev/urandom >v', 'maple/Voll');
    $w->src('head -c 100000000 /dev/urandom >e', 'maple/Ende');
    $r = $w->night($slow, [], "Voll|maple|single Ende|maple|single $all");
    $r2 = $w->night($slow, [], "Voll|maple|single Ende|maple|single $all");
    $u = $w->unit('Shares/Voll');
    same('usb write: a first copy that does not fit among others: named, its unfinished copy deleted, the others have their states in both nights', [1, [], [], '', '', 'warnings', 'warnings'],
        [preg_match('/item target_files_no_room .*unit=Shares\/Voll need=45\d{7} /', $r['out']), $u['states'], $u['rest'], $w->diff("Shares/Ende/{$r2['state']}", 'maple/Ende'), $w->diff("Shares/Fotos/{$r2['state']}", 'maple/Fotos'), $r['result'], $r2['result']], $w->log);
    $w->close('usb write: a unit that does not fit');
}

/** Nothing is refused beforehand: whether a unit fits the copy shows, and noroom.json remembers it. A first copy that has begun is listed at once */
function testUsbWriteBegun(): void
{
    if (($no = usbWriteNeeds()) !== '') {
        check("usb write: a copy that has begun - not run here ($no)", true);
        return;
    }
    $spy = 'eval "$(declare -f files_clone | sed "1s/files_clone/_fc/")"; files_clone() { echo "begun $FU_DIR"; _fc; }; eval "$(declare -f files_continue | sed "1s/files_continue/_fg/")"; files_continue() { echo "begun $FU_DIR"; _fg; }; ';
    $begun = fn (array $r): array => preg_match_all('/^begun (\S+)$/m', $r['out'], $m) ? $m[1] : [];
    // an image with its room taken beforehand (docker.img, libvirt.img are made so): 450 MB allocated, 40 MB in it, 350 MB free - the copy takes 40
    $w = new UsbWrite('prealloc', 400, []);
    $w->env = ['UB_FILES_ROOM' => 20000000];
    $w->src('head -c 40000000 /dev/urandom >disk.img; fallocate -o 40000000 -l 410000000 disk.img');
    foreach (['a first copy', 'the next night'] as $x) {
        $w->src("printf '$x' | dd of=disk.img bs=1 seek=5000000 conv=notrunc status=none");
        $r = $w->night($spy);
        same("usb write: an image larger than the disk, its room taken beforehand, little in it - $x: copied", ['ok', [], ['Shares/Fotos'], ''], [$r['result'], $r['codes'], $begun($r), $w->diff("Shares/Fotos/{$r['state']}", 'maple/Fotos')], $w->log);
    }
    $w->close('usb write: an image with its room taken beforehand');

    // an unfinished first copy, then a folder renamed on the server: the copy goes on - what --delete frees in it is enough; a thin image in the share changes nothing
    foreach (['a folder renamed' => '', 'a folder renamed, a thin image of 900 MB beside it' => 'truncate -s 900M thin.img; printf x | dd of=thin.img bs=1 seek=1000 conv=notrunc status=none'] as $what => $more) {
        $w = new UsbWrite('moved', 400, []);
        $w->env = ['UB_FILES_ROOM' => 20000000];
        $w->src('mkdir a b; for i in $(seq 1 20); do head -c 8000000 /dev/urandom >a/$i; done; for i in $(seq 1 10); do head -c 8000000 /dev/urandom >b/$i; done; ' . $more);
        $w->night('files_read_judge() { files_why test "" test; return 1; }');
        $was = $w->unit('Shares/Fotos');
        $ino = fn (string $in): string => trim($w->disk("stat -c %i 'Test/Shares/Fotos/$in/b/1'"));
        $had = $ino('.uso/neu');
        $w->src('mv a Ferien');
        $got = [];
        foreach ([1, 2, 3] as $i) {
            $r = $w->night($spy);
            $kept ??= $ino($r['state']);
            $got[] = [$r['result'], $begun($r), $w->diff("Shares/Fotos/{$r['state']}", 'maple/Fotos')];
        }
        same("usb write: an unfinished copy of 240 MB, less than that free, $what: it goes on (the files already there stay the same ones) and becomes whole, the nights after it as well", [['neu', 'neu.json'], true, $had, array_fill(0, 3, ['ok', ['Shares/Fotos'], ''])], [$was['rest'], ctype_digit($had), $kept, $got], $w->log);
        unset($kept);
        $w->close("usb write: $what");
    }

    // what really does not fit: tried once, and for a week nothing of it is written again
    $w = new UsbWrite('again', 400, [], "[share \"Fotos\"]\nmode = kopia\n[share \"Gross\"]\nmode = kopia\n");
    $w->env = ['UB_FILES_ROOM' => 20000000];
    $w->src('echo 1 >a');
    $w->src('head -c 450000000 /dev/urandom >b', 'maple/Gross');
    $all = 'Fotos|maple|single Gross|maple|single';
    $got = [];
    foreach ([1, 2, 3, 4] as $i) {
        $w->src("echo $i >a");
        $r = $w->night($spy . 'rsync() { command rsync --bwlimit=100000 "$@"; }', [], $all);
        $got[] = [in_array('Shares/Gross', $begun($r), true), in_array('Shares/Fotos', $begun($r), true), $r['codes'], str_contains($r['out'], 'not tried'), $w->unit('Shares/Gross')['rest']];
    }
    same('usb write: a share that really does not fit: written once, then four nights long only said - the other one is copied every night', [[true, true, ['target_files_no_room'], false, []], ...array_fill(0, 3, [false, true, ['target_files_no_room'], true, []])], $got, $w->log);
    $w->close('usb write: what really does not fit');

    // a first copy that has only begun is in the list at once (it can take days), and after the server died in it
    $w = new UsbWrite('begun', 400, [], "[share \"Fotos\"]\nmode = kopia\n[share \"Gross\"]\nmode = kopia\n");
    $w->src('echo 1 >a');
    $w->src('head -c 5000000 /dev/urandom >b', 'maple/Gross');
    $list = fn (): array => array_map(fn ($u) => [count($u['states']), $u['unfinished'], $u['current']], array_column(rsfListUnits($w->json('states.json')['units'] ?? []), null, 'dir'));
    $w->night('eval "$(declare -f files_pass | sed "1s/files_pass/_fp/")"; files_pass() { [[ "$FU_DIR" != Shares/Gross ]] || boom kill; _fp; }', [], $all);
    same('usb write: the server died in a first copy that had only begun: the list has it, unfinished and without a state', ['Shares/Fotos' => [1, false, true], 'Shares/Gross' => [0, true, true]], $list(), $w->log);
    $r = $w->night('', [], $all);
    same('usb write: ... the next run ends it', ['ok', ['Shares/Fotos' => [2, false, true], 'Shares/Gross' => [1, false, true]]], [$r['result'], $list()], $w->log);
    $w->close('usb write: a first copy that has begun');
}

/** Two VMs (or apps) whose names come out the same: each keeps the folder with its own states, whoever else comes or goes - and nobody's states are «earlier» ones while he is backed up */
function testUsbWriteTwoNames(): void
{
    if (($no = usbWriteNeeds()) !== '') {
        check("usb two names: not run here ($no)", true);
        return;
    }
    $keep = array_intersect_key($GLOBALS, array_flip(['formatCtx', 'formatDir', 'backupReady', 'backupLaunchTest']));
    $kind = fn (string $k, array $names) => implode('', array_map(fn ($n, $f) => "[$k \"$n\"]\nkopia = yes\nfolder = $f\n", array_keys($names), $names));
    $set = fn (array $vms, array $apps = []) => "[share \"UnraidSecretaryOffice\"]\nmode = snapshot\n" . $kind('vm', $vms) . $kind('app', $apps);
    $all = 'UnraidSecretaryOffice|maple|single domains|maple|single appdata|maple|single';
    $hash = fn (string $folder, string $name) => "$folder-" . substr(md5($name), 0, 6);
    $open = function (UsbWrite $w): void {
        $t = $w->t;
        $GLOBALS['formatCtx'] = ['lsblk_file' => "$t/none", 'disks_ini' => "$t/none", 'devs_ini' => "$t/none", 'dev_root' => '/dev', 'dev_disk' => $t, 'uuid_dir' => "$t/by-uuid", 'sys_block' => "$t/sys",
                                 'mounts' => "$t/mounts", 'swaps' => "$t/none", 'var_ini' => "$t/none", 'root' => "$t/root", 'state' => "$t/data/state", 'bin' => "$t/bin", 'targets_file' => "$t/data/targets.ini", 'markers' => []];
        $GLOBALS['formatDir'] = "$t/journal";
        $GLOBALS['backupReady'] = fn (): string => '/engine';
        $GLOBALS['backupLaunchTest'] = function (array $a): void {};
        file_put_contents("$t/mounts", '');
    };
    $units = fn (UsbWrite $w): array => array_column(backupTargetFiles(UsbWrite::ID, backupReadTargets("{$w->t}/data/targets.ini")[UsbWrite::ID], null, $GLOBALS['formatCtx'])['units'], null, 'dir');
    // folder => [whose states, how many, still backed up, former, can be deleted by the agent's word]
    $page = function (UsbWrite $w) use ($units): array {
        $out = [];
        foreach ($units($w) as $dir => $u) {
            if ($dir === 'Shares/UnraidSecretaryOffice') {
                continue;
            }
            try {
                $may = backupTargetForget(['id' => UsbWrite::ID, 'unit' => $dir, 'states' => $u['states']])['ok'];
            } catch (Problem $e) {
                $may = $e->key;
            }
            $s = $w->unit($dir)['states'];
            $out[$dir] = [$w->record($dir, $s[0] ?? '')['unit']['name'] ?? null, $u['states'], $u['current'], $u['former'], $may];
        }
        ksort($out);
        return $out;
    };
    $forget = function (UsbWrite $w, string $unit, int $n) use (&$all): string {
        return preg_match('/forget rc.*/', $w->night('', ['MODE' => 'forget', 'UNIT' => $unit, 'FOLDER' => '', 'STATES' => (string) $n], $all)['out'], $m) ? $m[0] : '?';
    };
    try {
        $w = new UsbWrite('twonames', 500, ['keep' => '60 0 0', 'keep_vms' => '60'], $set(['Win_11' => 'domains/old'], ['my_db' => 'appdata/a']));
        $w->src('mkdir old new; head -c 300000 /dev/urandom >old/vdisk1.img; head -c 200000 /dev/urandom >new/vdisk1.img', 'maple/domains');
        $w->src('mkdir a b; echo a >a/x; echo b >b/x', 'maple/appdata');
        $w->src('mkdir -p backup/vms/Win_11 backup/apps/my_db; echo "{}" >backup/vms/Win_11/manifest.json; echo "{}" >backup/apps/my_db/manifest.json', 'maple/UnraidSecretaryOffice');
        for ($i = 0; $i < 2; $i++) {
            $w->night('', [], $all);
        }
        $open($w);
        // others beside them whose names come out the same and sort before them
        $two = $set(['Win_11' => 'domains/old', 'Win 11' => 'domains/new'], ['my_db' => 'appdata/a', 'my db' => 'appdata/b']);
        $w->settings($two);
        $s = $w->sums();
        $r = $w->night('', [], $all);
        $want = ['Apps/my_db' => ['my_db', 3, true, null, 'target_stale'], 'Apps/' . $hash('my_db', 'my db') => ['my db', 1, true, null, 'target_stale'],
                 'VMs/Win_11' => ['Win_11', 3, true, null, 'target_stale'], 'VMs/' . $hash('Win_11', 'Win 11') => ['Win 11', 1, true, null, 'target_stale']];
        ksort($want);
        same('usb two names: «Win 11» beside «Win_11», «my db» beside «my_db» - the older ones keep their folders and go on in them, the new ones get their own; nobody\'s states can be deleted', ['ok', $want], [$r['result'], $page($w)], $w->log);
        $w->same('usb two names: ... both', $s);
        same('usb two names: ... each with its own content', ['', ''], [$w->diff("VMs/Win_11/{$r['state']}/domains/old", 'maple/domains/old'), $w->diff('VMs/' . $hash('Win_11', 'Win 11') . "/{$r['state']}/domains/new", 'maple/domains/new')]);
        same('usb two names: ... asked of the engine itself: refused for both', ['forget rc=1 why=still_backed_up n=0 left=0', 'forget rc=1 why=still_backed_up n=0 left=0'],
            [$forget($w, 'VMs/Win_11', 3), $forget($w, 'VMs/' . $hash('Win_11', 'Win 11'), 1)], $w->log);
        // the mirror case: the older ones are no longer backed up - the others stay where they are
        $w->settings($set(['Win 11' => 'domains/new'], ['my db' => 'appdata/b']));
        $s = $w->sums();
        $r = $w->night('', [], $all);
        $want = ['Apps/my_db' => ['my_db', 3, false, null, true], 'Apps/' . $hash('my_db', 'my db') => ['my db', 2, true, null, 'target_stale'],
                 'VMs/Win_11' => ['Win_11', 3, false, null, true], 'VMs/' . $hash('Win_11', 'Win 11') => ['Win 11', 2, true, null, 'target_stale']];
        ksort($want);
        same('usb two names: the older ones taken out again: their states can be deleted, the others go on in their own folders', ['ok', $want], [$r['result'], $page($w)], $w->log);
        $w->same('usb two names: ... taken out', $s);
        $s = array_filter($w->sums(), fn ($d) => !str_starts_with($d, 'VMs/Win_11/'), ARRAY_FILTER_USE_KEY);
        same('usb two names: ... deleted: only the states of the one nobody backs up any more', 'forget rc=0 why= n=3 left=0', $forget($w, 'VMs/Win_11', 3), $w->log);
        $w->same('usb two names: ... deleted', $s);
        $w->settings($two);
        $w->night('', [], $all);
        $p = $page($w);
        same('usb two names: ... «Win_11» backed up again: the free folder is its own, «my_db» goes on where its states are', [['Win_11', 1, true, null, 'target_stale'], ['Win 11', 3, true, null, 'target_stale'], ['my_db', 4, true, null, 'target_stale']],
            [$p['VMs/Win_11'] ?? null, $p['VMs/' . $hash('Win_11', 'Win 11')] ?? null, $p['Apps/my_db'] ?? null], $w->log);
        $w->close('usb two names');

        // renamed, then the earlier name is backed up again, too: from that moment its states are nobody's earlier ones - before and after the next run
        $all = 'UnraidSecretaryOffice|maple|single domains|maple|single';
        $w = new UsbWrite('twonames2', 400, [], $set(['Win 11' => 'domains/old']));
        $w->src('mkdir old new; echo old >old/vdisk1.img; echo new >new/vdisk1.img', 'maple/domains');
        $w->src('mkdir -p backup/vms/Win_11; echo "{}" >backup/vms/Win_11/manifest.json', 'maple/UnraidSecretaryOffice');
        $w->night('', [], $all);
        $open($w);
        $w->settings($set(['Win_11' => 'domains/old']));
        $w->night('', [], $all);
        same('usb two names: a VM renamed: its earlier states can be deleted', ['VMs/Win_11' => ['Win 11', 1, true, 'Win 11', true]], $page($w), $w->log);
        $w->settings($set(['Win_11' => 'domains/new', 'Win 11' => 'domains/old']));
        same('usb two names: ... the earlier name is backed up again, the next run still to come: refused by the agent (the page offers nothing: former_on) and by the engine',
            [['VMs/Win_11' => ['Win 11', 1, true, 'Win 11', 'target_stale']], true, 'forget rc=1 why=still_backed_up n=0 left=0'], [$page($w), $units($w)['VMs/Win_11']['former_on'] ?? null, $forget($w, 'VMs/Win_11', 1)], $w->log);
        $r = $w->night('', [], $all);
        same('usb two names: ... after it: «Win 11» goes on in its folder, «Win_11» has one of its own', ['ok', ['VMs/Win_11' => ['Win 11', 2, true, null, 'target_stale'], 'VMs/' . $hash('Win_11', 'Win_11') => ['Win_11', 1, true, null, 'target_stale']]],
            [$r['result'], $page($w)], $w->log);
        $w->close('usb two names: renamed and back');

        // a first copy not finished yet is its VM's as well
        $w = new UsbWrite('twonames3', 400, [], $set(['Win_11' => 'domains/old']));
        $w->src('mkdir old new; head -c 3000000 /dev/urandom >old/vdisk1.img; echo new >new/vdisk1.img', 'maple/domains');
        $w->src('mkdir -p backup/vms/Win_11; echo "{}" >backup/vms/Win_11/manifest.json', 'maple/UnraidSecretaryOffice');
        $w->night('eval "$(declare -f files_read_judge | sed "1s/files_read_judge/_rj/")"; files_read_judge() { [[ "$FU_KIND" == vm ]] || { _rj "$@"; return; }; files_why test "" test; return 1; }', [], $all);
        $ino = trim($w->disk('stat -c %i Test/VMs/Win_11/.uso/neu/domains/old/vdisk1.img'));
        $w->settings($set(['Win_11' => 'domains/old', 'Win 11' => 'domains/new']));
        $r = $w->night('', [], $all);
        same('usb two names: an unfinished first copy of «Win_11», «Win 11» added: it goes on where it is', ['ok', true, $ino, 'Win 11'],
            [$r['result'], $ino !== '' && ctype_digit($ino), trim($w->disk("stat -c %i Test/VMs/Win_11/{$r['state']}/domains/old/vdisk1.img")), $w->record('VMs/' . $hash('Win_11', 'Win 11'), $r['state'])['unit']['name'] ?? null], $w->log);
        $w->close('usb two names: an unfinished copy');
    } finally {
        foreach (['formatCtx', 'formatDir', 'backupReady', 'backupLaunchTest'] as $k) {
            unset($GLOBALS[$k]);
            if (isset($keep[$k])) {
                $GLOBALS[$k] = $keep[$k];
            }
        }
    }
}

/** What is no loss: a log that was rotated; a share or an app's folder emptied on purpose - said once, with the same word as for a part that is gone */
function testUsbWriteMeant(): void
{
    if (($no = usbWriteNeeds()) !== '') {
        check("usb write: emptied on purpose - not run here ($no)", true);
        return;
    }
    $w = new UsbWrite('smallloss', 500, ['keep' => '3 0 0']);
    $w->src('mkdir log; for i in $(seq 1 30); do echo $i >log/$i; done; head -c 3000000 /dev/urandom >log/app.log');
    $w->night();
    $codes = [];
    for ($i = 0; $i < 6; $i++) {
        $w->src('head -c ' . ($i % 2 ? 4000000 : 1000) . ' /dev/urandom >log/app.log');
        $r = $w->night();
        $codes = [...$codes, ...$r['codes']];
    }
    same('usb write: a log that is rotated again and again (3 of 3 MB gone, no file): no suspicion, no warning, the retention as it is set', [[], 3, 0],
        [$codes, count($w->unit('Shares/Fotos')['states']), count(array_filter($w->json('states.json')['units'][0]['states'], fn ($x) => $x['suspect'] !== null))], $w->log);
    $w->src('head -c 1000 /dev/urandom >log/app.log');
    $r = $w->night('', ['UB_FILES_LOST' => 3900000]);
    same('usb write: ... from so much gone on it is one', [['target_files_suspect'], ['bytes']], [$r['codes'], $w->record('Shares/Fotos', $r['state'])['suspect']['why'] ?? null], $w->log);
    $w->src('head -c 110000000 /dev/zero | tr "\\0" x >log/app.log');
    $w->night();
    $w->src('head -c 1000 /dev/urandom >log/app.log');
    $r = $w->night();
    same('usb write: ... as delivered: 110 MB gone', ['bytes'], $w->record('Shares/Fotos', $r['state'])['suspect']['why'] ?? null, $w->log);
    $w->close('usb write: small losses');

    $w = new UsbWrite('meant', 400, ['keep' => '3 0 0'], "[share \"Fotos\"]\nmode = kopia\n[share \"UnraidSecretaryOffice\"]\nmode = snapshot\n[app \"db\"]\nkopia = yes\nfolder = appdata/db\nfolder = appdata/db-cache\n");
    $w->src('for i in $(seq 1 1500); do echo $i >$i; done');
    $w->src('mkdir -p backup/apps/db; echo "{}" >backup/apps/db/manifest.json', 'maple/UnraidSecretaryOffice');
    $w->src('mkdir db db-cache; echo d >db/d; echo c >db-cache/c', 'maple/appdata');
    $all = 'Fotos|maple|single UnraidSecretaryOffice|maple|single appdata|maple|single';
    $say = fn (string $how, string $p) => json_decode((string) strtok((string) preg_replace('/^(?!\{).*\n/m', '', $w->night('', ['MODE' => 'meant', 'HOW' => $how, 'UNIT' => "empty:$p"], $all, 0)['out']), "\n"), true) ?: [];
    $file = function () use ($w): array {
        $l = array_map(fn ($k) => preg_replace('/^empty:/', '', $k), array_keys((json_decode((string) @file_get_contents("{$w->t}/data/state/meant-empty.json"), true) ?: [])['accepted'] ?? []));
        sort($l);
        return $l;
    };
    $last = fn (string $u) => (fn ($l) => [$l['result'] ?? null, $l['code'] ?? null, $l['value'] ?? null])(array_column($w->json('states.json')['units'] ?? [], 'last', 'dir')[$u] ?? []);
    $w->night('', [], $all);
    $n2 = $w->night('', [], $all);
    same('usb write: «That\'s intended…» for a share nobody waits for: refused, nothing noted', [['ok' => false, 'why' => 'not_missing'], []], [$say('accept', 'Fotos'), $file()], $w->log);
    $w->src('find . -maxdepth 1 -type f -delete');
    $w->src('rm db-cache/c', 'maple/appdata');
    $r = $w->night('', [], $all);
    same('usb write: a share and a folder of an app are empty: both held, with the way out', [['held', 'empty', 'Fotos'], ['held', 'empty', 'appdata/db-cache'], true], [$last('Shares/Fotos'), $last('Apps/db'), str_contains($r['out'], 'Emptied on purpose? Say so')], $w->log);
    same('usb write: ... the user says that is intended', [true, 'empty:Fotos', true, ['Fotos', 'appdata/db-cache']], [($a = $say('accept', 'Fotos'))['ok'] ?? null, $a['key'] ?? null, $say('accept', 'appdata/db-cache')['ok'] ?? null, $file()], $w->log);
    same('usb write: ... taken back, and said again', [true, ['appdata/db-cache'], false, true], [$say('undo', 'Fotos')['ok'] ?? null, $file(), $say('undo', 'Fotos')['ok'] ?? null, $say('accept', 'Fotos')['ok'] ?? null], $w->log);
    $s = $w->sums();
    $r = $w->night('', [], $all);
    $rec = $w->record('Shares/Fotos', $r['state']);
    same('usb write: ... the next night has an empty state of the share and one of the app with its other folder: no error, no suspicion (1500 files fewer)', ['ok', [], 0, null, '', ['appdata/db-cache'], 'd'],
        [$r['result'], $r['codes'], $rec['files'] ?? null, $rec['suspect'] ?? null, $w->diff("Shares/Fotos/{$r['state']}", 'maple/Fotos'), $w->record('Apps/db', $r['state'])['empty'] ?? null, trim($w->disk("cat Test/Apps/db/{$r['state']}/appdata/db/d"))], $w->log);
    $w->same('usb write: ... emptied', array_filter($s, fn ($d) => str_contains($d, $n2['state']), ARRAY_FILTER_USE_KEY));
    for ($i = 0; $i < 3; $i++) {
        $r = $w->night('', [], $all);
    }
    same('usb write: ... nights later: nothing said, and the older states aged as the retention has it', [[], 3, false], [$r['codes'], count($w->unit('Shares/Fotos')['states']), in_array($n2['state'], $w->unit('Shares/Fotos')['states'], true)], $w->log);
    // something in it again: the word is over, with or without this disk - the next time somebody has to say so again
    $w->src('echo new >new');
    $r = $w->night('target_files_phase() { :; }', [], $all);
    same('usb write: something is in the share again: the word for it is over, also in a run without the disk; the app\'s stays', ['appdata/db-cache'], $file(), $w->log);
    $w->night('', [], $all);
    $w->src('rm new');
    $w->night('', [], $all);
    same('usb write: ... empty once more: held again', ['held', 'empty', 'Fotos'], $last('Shares/Fotos'), $w->log);
    $w->src('echo x >x');
    same('usb write: ... said while something is in it already: refused', 'not_missing', $say('accept', 'Fotos')['why'] ?? null, $w->log);
    $w->close('usb write: emptied on purpose');

    // half of it gone, then all of it: the word for the empty share is also one for the loss before
    $w = new UsbWrite('meant2', 400, ['keep' => '2 0 0']);
    $w->src('for i in $(seq 1 3000); do echo $i >$i; done');
    $w->night();
    $w->src('rm -f 1* 2*');
    $r = $w->night();
    $w->src('find . -maxdepth 1 -type f -delete');
    $w->night();
    file_put_contents("{$w->t}/data/state/meant-empty.json", json_encode(['v' => 1, 'accepted' => ['empty:Fotos' => time()]]));
    $w->night();
    $n = $w->night();
    same('usb write: a suspicion open, then the share empty and meant so: nothing stays frozen, the states age', [['target_files_suspect'], [], 2, 0],
        [$r['codes'], $n['codes'], count($w->unit('Shares/Fotos')['states']), count(array_filter($w->json('states.json')['units'][0]['states'], fn ($x) => $x['frozen']))], $w->log);
    $w->close('usb write: emptied after a loss');
}

/** A VM whose disk is read while it lies on a live share: off, running, started while it is read, started and off again */
function testUsbWriteVmLive(): void
{
    if (($no = usbWriteNeeds()) !== '') {
        check("usb write: a VM read live - not run here ($no)", true);
        return;
    }
    $w = new UsbWrite('vmlive', 400, ['keep' => '60 0 0', 'keep_vms' => '60'], "[share \"UnraidSecretaryOffice\"]\nmode = snapshot\n[vm \"win\"]\nkopia = yes\nfolder = domains/win\n");
    $w->src('mkdir -p backup/vms/win; echo "{\"disks\": []}" >backup/vms/win/manifest.json', 'maple/UnraidSecretaryOffice');
    $w->src('mkdir win; head -c 5000000 /dev/urandom >win/vdisk1.img', 'maple/domains');
    $virsh = fn (string $first, string $then) => 'timeout() { if [[ "$*" == *" virsh domstate "* ]]; then if [[ -e $T/asked ]]; then echo "' . $then . '"; else : >$T/asked; echo "' . $first . '"; fi; else command timeout "$@"; fi; }; rm -f $T/asked;';
    foreach (['off' => ['shut off', 'shut off', '', []], 'running' => ['running', 'running', '', ['domains/win']], 'started while its disk is read' => ['shut off', 'running', '', ['domains/win']],
              'started and off again while its disk is read' => ['shut off', 'shut off', 'rsync() { [[ "$1" == -n || "$1" == -aAXn ]] || command touch "$T/src/maple/domains/win/vdisk1.img"; command rsync "$@"; };', ['domains/win']]] as $what => [$a, $b, $more, $live]) {
        $w->src('printf X | dd of=win/vdisk1.img bs=1 seek=' . random_int(1, 4000000) . ' conv=notrunc 2>/dev/null', 'maple/domains');
        sleep(2);
        $r = $w->night($virsh($a, $b) . $more, [], 'UnraidSecretaryOffice|maple|single domains|maple|live');
        same("usb write: a VM on a share without snapshots, $what: its record says whether it was in use", ['ok', $live], [$r['result'], $w->record('VMs/win', $r['state'])['live'] ?? null], $w->log);
    }
    $w->close('usb write: a VM read live');
}

/** The second lines of defence, each with what it is there for: the disk asked before a delete, what is mounted in a half-deleted state, a huge record, an engine killed without its children, a list not read, a stage not empty, long names */
function testUsbWriteSecondLines(): void
{
    if (($no = usbWriteNeeds()) !== '') {
        check("usb write: second lines - not run here ($no)", true);
        return;
    }
    $w = new UsbWrite('second', 500, ['keep' => '60 0 0']);
    $w->src('mkdir a; for i in $(seq 1 20); do echo "a $i" >a/$i; done');
    for ($i = 0; $i < 4; $i++) {
        $w->src("echo $i >a/night");
        $w->night();
    }
    $s = $w->sums();
    // the marker is gone the moment the retention begins: it may be another disk
    $marker = $w->disk('cat ' . TARGET_MARKER);
    $w->target(['keep' => '1 0 0']);
    $r = $w->night('eval "$(declare -f files_prune | sed "1s/.*/real_prune()/")"; files_prune() { command rm -f "$FL_MP/.uso-target.json"; real_prune "$@"; }');
    same('usb write: the disk is asked before each state is put away: its marker gone, none goes', ['disk_error', $s], [$r['why'], $w->sums()], $w->log);
    $w->disk('printf %s ' . shellQuote($marker) . ' >' . TARGET_MARKER);
    // something is mounted in what is deleted: never followed. The room does not come back, and that is said
    mkdir("{$w->t}/precious");
    file_put_contents("{$w->t}/precious/photo", "mine\n");
    $w->target(['keep' => '3 0 0']);
    $r = $w->night('eval "$(declare -f _fl_rm | sed "1s/.*/real_rm()/")"; _fl_rm() { mount --bind "$T/precious" "$1/a" || return 1; real_rm "$1"; local rc=$?; umount "$1/a"; return $rc; }');
    same('usb write: something mounted in a state that is deleted: it is not touched; that something old can\'t go is a warning', ["mine\n", true, 'warnings'],
        [(string) @file_get_contents("{$w->t}/precious/photo"), in_array('target_files_undeleted', $r['codes'], true), $r['result']], $w->log);
    $r = $w->night();
    same('usb write: ... the next night deletes the rest', ['ok', [], []], [$r['result'], $r['codes'], $w->unit('Shares/Fotos')['rest']], $w->log);
    // a record far larger than any of ours
    $w->target(['keep' => '60 0 0']);
    $n = $w->night();
    $f = "Test/Shares/Fotos/.uso/{$n['state']}.json";
    $size = (int) trim($w->disk("stat -c %s $f"));
    $w->disk("head -c 1100000 /dev/zero | tr '\\0' ' ' >>$f");
    $r = $w->night();
    $u = $w->json('states.json')['units'][0];
    same('usb write: a record of more than 1 MiB is not read: its state is unclear - no base, never deleted', [[$n['state']], 'ok', ''], [$u['unclear'] ?? null, $r['result'], $w->diff("Shares/Fotos/{$r['state']}", 'maple/Fotos')], $w->log);
    $w->disk("truncate -s $size $f");
    // the engine alone is killed, its child goes on: it stops at its next step
    $s = $w->sums();
    $w->src('echo alone >a/night');
    $r = $w->night('sync() { if [[ "$*" == *"/.uso/2"*".json.tmp" ]]; then kill -9 "$ENGINE"; sleep 2; return 0; fi; command sync "$@"; }');
    sleep(3);
    $u = $w->unit('Shares/Fotos');
    same('usb write: the engine killed and its child left alone in the middle of the commit: no state comes of it', [false, count($s), count($s)], [str_contains($r['out'], 'result='), count($u['states']), count($u['records'])], $w->log . json_encode($u));
    $r = $w->night();
    same('usb write: ... the next night is right', ['ok', ''], [$r['result'], $w->diff("Shares/Fotos/{$r['state']}", 'maple/Fotos')], $w->log);
    $w->same('usb write: ... a child left alone', $s);
    // the records can't be read: not «no states»
    $s = $w->sums();
    $r = $w->night('xargs() { if [[ "$*" == *" jq "* ]]; then cat >/dev/null; echo "jq: error: it could not" >&2; return 123; fi; command xargs "$@"; }');
    same('usb write: the records can\'t be read: the step ends there, no first copy beside what is there', ['failed', 'disk_error', $s], [$r['result'], $r['why'], $w->sums()], $w->log);
    $w->close('usb write: second lines');

    // something of the unit before is still mounted where an app's folders are put together
    $w = new UsbWrite('stage', 400, [], "[share \"Fotos\"]\nmode = kopia\n[share \"UnraidSecretaryOffice\"]\nmode = snapshot\n[app \"db\"]\nkopia = yes\nfolder = appdata/db\n");
    $w->src('echo f >f');
    $w->src('mkdir -p backup/apps/db; echo "{}" >backup/apps/db/manifest.json', 'maple/UnraidSecretaryOffice');
    $w->src('mkdir db; echo d >db/d', 'maple/appdata');
    $r = $w->night('mkdir -p "$UB_STAGE/files/l0/Fotos"; mount --bind "$T/src/maple/Fotos" "$UB_STAGE/files/l0/Fotos"; umount_tree() { :; }', [], 'Fotos|maple|single UnraidSecretaryOffice|maple|single appdata|maple|single');
    $last = array_column($w->json('states.json')['units'] ?? [], 'last', 'dir');
    same('usb write: something is still mounted in the staging area: no state of the app with it inside; the shares are read where they are', [[], 1, 1, 'ok'],
        [$w->unit('Apps/db')['states'], preg_match('/item target_files_held .*unit=Apps\/db why=stage/', $r['out']), count($w->unit('Shares/Fotos')['states']), $last['Shares/Fotos']['result'] ?? null], $w->log);
    $w->close('usb write: the staging area');

    // sixty names of 3400 letters that can't be read: more than one argument of a command may be
    $w = new UsbWrite('long', 400);
    $w->src('p=$(printf "x%.0s" $(seq 1 200)); cd "$PWD"; for i in $(seq 1 16); do mkdir $p && cd $p || exit 1; done; for i in $(seq 1 60); do echo $i >"$i-$p"; done');
    $bad = 'rsync() { command rsync "$@"; local rc=$?; find "${FL_LAYERS[0]}" -type f -printf \'rsync: [sender] send_files failed to open "%p": Permission denied (13)\n\' >&2; return 23; }';
    $w->night();
    for ($i = 0; $i < 2; $i++) {
        $r = $w->night($bad, [], 'Fotos|maple|live');
        $m = $w->record('Shares/Fotos', $r['state'])['missed'] ?? [];
        same('usb write: sixty names of 3400 letters that can\'t be read: a state, all of them named', [60, true, ''], [count($m), strlen((string) json_encode($m)) > 200000, $w->diff("Shares/Fotos/{$r['state']}", 'maple/Fotos')], substr($w->log, 0, 3000));
    }
    $w->close('usb write: long names');

    // two names of one file, and rsync complains about one of them only (it names each itself as a rule)
    $w = new UsbWrite('onename', 400);
    $w->src('mkdir a b; echo one >a/x; ln a/x b/y; echo z >z');
    $n1 = $w->night('', [], 'Fotos|maple|live');
    $w->src('echo two, longer >a/x; echo zz >z');
    $r = $w->night('rsync() { command rsync "$@"; local rc=$?; printf \'rsync: [sender] send_files failed to open "%s": Permission denied (13)\n\' "${FL_LAYERS[0]}a/x" >&2; return 23; }', [], 'Fotos|maple|live');
    same('usb write: rsync names one of two names of a file: both are put back, both named', [['a/x' => $n1['state'], 'b/y' => $n1['state']], "one\none\nzz"],
        [array_column($w->record('Shares/Fotos', $r['state'])['missed'] ?? [], 'from', 'path'), trim($w->disk("cd Test/Shares/Fotos/{$r['state']} && cat a/x b/y z"))], $w->log);
    $w->close('usb write: one of two names');
}

/** The layout a share on several pools or disks without child datasets has: an overlay of their snapshots; one night it could not be mounted; a bad sector in it */
function testUsbWriteOverlay(): void
{
    if (($no = usbWriteNeeds('setfacl', 'dmsetup', 'xfs_bmap')) !== '') {
        check("usb write: overlay - not run here ($no)", true);
        return;
    }
    $w = new UsbWrite('overlay', 500, ['keep' => '60 0 0']);
    $s = new UsbBadSource($w);
    $w->src('mkdir -p both onlym; echo m >both/same; echo m1 >both/m1; head -c 300000 /dev/urandom >both/big; ln both/big onlym/link; setfacl -m u:99:rwx both/m1; setfattr -n user.a -v 1 both/m1; chown 99:100 both; chmod 2775 both; truncate -s 5M both/sparse; head -c 200000 /dev/urandom >both/bad');
    $w->src('mkdir -p both onlyd; echo d >both/same; echo d1 >both/d1; head -c 300000 /dev/urandom >onlyd/a; ln onlyd/a both/a2', 'disk1/Fotos');
    $w->disks(['disk1' => 'Mounted']);
    @mkdir("{$w->t}/ovl");
    $ov = 'umount $MOUNT_ROOT/Fotos/maple $MOUNT_ROOT/Fotos/disk1; mount -t overlay ub-Fotos -o "ro,lowerdir=$T/src/maple/Fotos:$T/src/disk1/Fotos" $MOUNT_ROOT/Fotos || echo NO OVERLAY; SHARE_MOUNTED[Fotos]=overlay;';
    $real = trim((string) shell_exec('command -v rsync'));
    $cmp = fn (string $st) => trim((string) shell_exec('unshare -m --propagation private bash -c ' . shellQuote("mount -t overlay x -o ro,lowerdir={$w->t}/src/maple/Fotos:{$w->t}/src/disk1/Fotos {$w->t}/ovl; mount -t xfs -o ro {$w->dev} {$w->t}/look; "
        . "$real -aHAXnci --delete --modify-window=-1 --filter='-x trusted.SGI_ACL_*' {$w->t}/ovl/ {$w->t}/look/Test/Shares/Fotos/$st/") . ' 2>&1'));
    foreach (['an overlay', 'an overlay, changed', 'the overlay could not be mounted: one folder per base', 'an overlay again'] as $i => $what) {
        if ($i) {
            $w->src("echo $i >both/m1; rm -f onlym/link; echo n$i >onlym/n$i");
            $w->src("rm -f both/a2; echo x$i >both/x$i; mv onlyd/a onlyd/b$i; ln onlyd/b$i onlyd/a", 'disk1/Fotos');
        }
        $sums = $w->sums();
        $r = $w->night($i === 2 ? '' : $ov, [], 'Fotos|maple,disk1|split');
        same("usb write: a share on two disks, $what: exactly what both hold together, the first one wins", ['ok', false, ''], [$r['result'], str_contains($w->log, 'NO OVERLAY'), $cmp($r['state'])], $w->log);
        $w->same("usb write: ... $what", $sums);
    }
    $w->src('touch both/bad; rm both/big');
    $s->bad(['Fotos/both/bad']);
    $r = $w->night($ov, [], 'Fotos|maple,disk1|split');
    same('usb write: ... a bad sector in an overlay: named, the rest is tonight\'s', [['both/bad'], 'no'], [array_column($w->record('Shares/Fotos', $r['state'])['missed'] ?? [], 'path'), trim($w->disk("[ -e Test/Shares/Fotos/{$r['state']}/both/big ] && echo yes || echo no"))], $w->log);
    $s->close();
    $w->close('usb write: overlay');
}

/** Nights of random changes (contents, holes, sizes, links, kinds, modes, ACLs), every second one cut off before: each state is the share, no older one ever changes. The seed is said, USB_WRITE_SEED=<n> repeats it */
function testUsbWriteFuzz(): void
{
    if (($no = usbWriteNeeds('setfacl', 'fallocate')) !== '') {
        check("usb write: random changes - not run here ($no)", true);
        return;
    }
    $seed = (int) (getenv('USB_WRITE_SEED') ?: random_int(1, 999999));
    $rounds = (int) (getenv('USB_WRITE_ROUNDS') ?: 8);
    mt_srand($seed);
    $w = new UsbWrite('fuzz', 900, ['keep' => '90 0 0']);
    $d = "{$w->t}/src/maple/Fotos";
    @mkdir("$d/sub", 0755, true);
    $blob = function (int $n): string {
        $b = '';
        for ($i = 0; $i < 64; $i++) {
            $b .= hash('sha512', (string) mt_rand(), true);
        }
        return $n < 1 ? '' : substr(str_repeat($b, intdiv($n, strlen($b)) + 1), 0, $n);
    };
    $patch = function (string $f, int $at, string $c): void {
        $h = fopen($f, 'r+');
        fseek($h, $at);
        fwrite($h, $c);
        fclose($h);
    };
    for ($i = 0; $i < 12; $i++) {
        file_put_contents("$d/f$i", $blob(mt_rand(0, 2000000)));
        file_put_contents("$d/sub/s$i", $blob(mt_rand(0, 40000)));
    }
    $faults = [];
    $sums = [];
    $cuts = 0;
    for ($n = 1; $n <= $rounds; $n++) {
        $ops = [];
        for ($k = 0; $k < 14; $k++) {
            $f = "$d/f" . mt_rand(0, 13);
            $g = "$d/f" . mt_rand(0, 13);
            [$q, $p] = [shellQuote($f), shellQuote($g)];
            clearstatcache();
            if (!is_file($f) || is_link($f)) {
                exec("rm -rf $q");
                file_put_contents($f, $blob(mt_rand(1, 1500000)));
                continue;
            }
            $size = (int) filesize($f);
            $at = mt_rand(0, $size);
            $len = mt_rand(1, 500000);
            $ops[] = $op = mt_rand(0, 15);
            match ($op) {
                0, 1 => $patch($f, $at, $blob($len)),
                2 => $patch($f, $at, str_repeat("\0", $len)),
                3 => exec('fallocate -p -o ' . (intdiv($at, 4096) * 4096) . ' -l ' . (intdiv($len, 4096) * 4096 + 4096) . " $q"),
                4 => exec("truncate -s $at $q"),
                5 => exec('truncate -s ' . ($size + $len * 2) . " $q"),
                6 => file_put_contents($f, substr((string) file_get_contents($f), $at)),
                7 => exec('touch -d @' . mt_rand(0, 2000000000) . ".$k $q"),
                8 => exec('chmod ' . decoct(mt_rand(0, 07777)) . " $q; chown " . mt_rand(0, 200) . ':' . mt_rand(0, 200) . " $q"),
                9 => exec("rm -f $q; ln $p $q 2>/dev/null"),
                10 => exec("cp -a $q $q.x && mv $q.x $q"),
                11 => exec("rm -f $q; mkdir $q; echo in >$q/in"),
                12 => exec("rm -f $q; ln -s ../../../../../etc/passwd $q"),
                13 => exec("rm -f $q; mkfifo $q"),
                14 => exec("setfattr -n user.k$k -v " . mt_rand(0, 99999) . " $q; setfacl -m u:" . mt_rand(1, 99) . ":rw $q 2>/dev/null"),
                15 => exec("[ -e $p ] && { mv $q $q.y; mv $p $q 2>/dev/null; mv $q.y $p 2>/dev/null; }"),
            };
        }
        if ($n % 2 === 0) {
            $c = $w->night('rsync() { if [[ "$1" == -n || "$1" == -aAXn ]]; then command rsync "$@"; return; fi; command rsync --bwlimit=' . mt_rand(2000, 9000) . ' "$@" & sleep ' . mt_rand(0, 2) . '.' . mt_rand(0, 9) . '; boom ' . ($n % 4 ? 'kill' : 'power') . '; }', ['UB_FILES_CHECKPOINT' => 1]);
            $cuts += (int) !str_contains($c['out'], 'result=');
            exec('printf changed | dd of=' . shellQuote("$d/sub/s" . mt_rand(0, 11)) . ' bs=1 seek=' . mt_rand(0, 30000) . ' conv=notrunc 2>/dev/null');
        }
        $r = $w->night();
        $x = $w->diff("Shares/Fotos/{$r['state']}", 'maple/Fotos');
        if ($r['result'] !== 'ok' || $x !== '') {
            $faults[] = "night $n: {$r['result']} {$r['why']} " . implode(',', $ops) . " $x" . substr($w->log, -900);
        }
        $now = $w->sums();
        foreach ($sums as $k => $h) {
            if (($now[$k] ?? '') !== $h) {
                $faults[] = "night $n: the older state $k changed";
            }
        }
        $sums = $now;
    }
    same("usb write: $rounds nights of random changes, half of them after a cut (seed $seed): every state is the share, no older one changed", [[], $rounds, intdiv($rounds, 2)], [$faults, count($sums), $cuts]);
    $w->close('usb write: random changes');
}

/** The whole backup.sh on a fixture server with a real btrfs pool: the step in its place, the status, the disk let go; --target-forget */
function testUsbWriteRun(): void
{
    if (($no = usbWriteNeeds('mkfs.btrfs')) !== '') {
        check("usb write: a whole run - not run here ($no)", true);
        return;
    }
    $w = new UsbWrite('run', 400);
    $t = $w->t;
    mkdir("$t/mnt/user");
    foreach (['docker' => 'case "$1" in info|version) exit 0 ;; ps|inspect) exit 0 ;; esac; exit 1', 'virsh' => 'exit 0', 'zfs' => 'exit 0', 'zpool' => 'exit 0', 'notify' => "echo \"\$*\" >>$t/notes"] as $b => $s) {
        file_put_contents("$t/bin/$b", "#!/bin/bash\n$s\n");
        chmod("$t/bin/$b", 0755);
    }
    foreach (['Fotos', 'UnraidSecretaryOffice', 'Film'] as $x) {
        file_put_contents("$t/shares/$x.cfg", "shareUseCache=\"only\"\nshareCachePool=\"maple\"\n");
    }
    $set = "[general]\nserver = Test\nsnap_prefix = uso-backup-\ndumps_share = UnraidSecretaryOffice\nmin_free_gb = 0\n[docker]\nstop = none\n[flash]\nmode = off\n[libvirt]\nmode = off\n[btrfs]\nkeep_days = 3\nmin_free_gb = 0\n[kopia]\nenabled = no\n[share \"UnraidSecretaryOffice\"]\nmode = snapshot\n";
    $settings = fn (string $more) => file_put_contents("$t/data/settings.ini", $set . $more);
    $settings("[share \"Fotos\"]\nmode = kopia\n[share \"Film\"]\nmode = kopia\n");
    $env = "export PATH=$t/bin:\$PATH UB_DATA=$t/data UB_MNT=$t/mnt UB_BOOT=$t/boot UB_SHARES_CFG=$t/shares UB_STAGE=$t/stage UB_LIBVIRT=$t/lv UB_DISKS_INI=$t/disks.ini UB_NOTIFY_BIN=$t/bin/notify UB_VAR_INI=$t/var.ini"
         . " UB_TGT_UUID_DIR=$t/by-uuid UB_TGT_ID_DIR=$t/by-id UB_TGT_ROOT=$t/targets UB_ARRAY_LOOK=1 UB_FILES_ROOM=8388608 UB_TGT_MIN_FREE_PCT=2 UB_DEV=$t/dev UB_UDEV_DATA=$t/udev";
    $engine = getenv('USB_WRITE_ENGINE') ?: OFFICE_DIR . '/backup';
    shell_exec("truncate -s 400M $t/pool.img; mkfs.btrfs -q $t/pool.img 2>&1; truncate -s 0 $t/out");
    // one namespace per call: the pool, its «user» share view, the command, everything gone with it
    $in = function (string $cmd) use ($t, $env): string {
        return (string) shell_exec('unshare -m --propagation private bash -c ' . shellQuote("mount -o loop $t/pool.img $t/mnt/maple || { mkdir -p $t/mnt/maple; mount -o loop $t/pool.img $t/mnt/maple; }; mount --bind $t/mnt/maple $t/mnt/user; $env; $cmd; umount $t/mnt/user; umount -R $t/mnt/maple") . ' 2>&1 </dev/null');
    };
    @mkdir("$t/mnt/maple");
    $in("cd $t/mnt/maple; mkdir -p Fotos/a Film UnraidSecretaryOffice/backup; for i in 1 2 3; do head -c 300000 /dev/urandom >Fotos/a/\$i; done; echo f >Film/f; cd /");
    $copy = fn () => $in("rm -rf $t/src/maple/Fotos; cp -a $t/mnt/maple/Fotos $t/src/maple/Fotos");
    $copy();
    $run = function (string $args = '') use ($in, $engine, $t): string {
        $o = $in('bash ' . shellQuote("$engine/backup.sh") . " $args; echo \"exit=\$?\"; echo left=\$(grep -c $t/targets /proc/mounts)");
        return $o . "\n-- log\n" . substr((string) @file_get_contents("$t/data/logs/latest.log"), -6000);
    };
    $o = $run();
    $st = json_decode((string) @file_get_contents("$t/data/state/status.json"), true) ?: [];
    $u = $w->json('states.json')['units'] ?? [];
    $fotos = $w->unit('Shares/Fotos')['states'];
    same('usb run: a whole run of the engine - exit 0, the three units with a state each, the copy is the share, the disk let go, its result in the target\'s own file',
        [1, 1, ['Shares/Film', 'Shares/Fotos', 'Shares/UnraidSecretaryOffice'], '', false],
        [preg_match('/^exit=0$/m', $o), preg_match('/^left=0$/m', $o), (function (array $x) { sort($x); return $x; })(array_column($u, 'dir')), $w->diff("Shares/Fotos/" . ($fotos[0] ?? 'x'), 'maple/Fotos'), $w->json('session.json')['open'] ?? null], $o);
    check('usb run: ... the status names the target and its result', str_contains((string) json_encode($st['targets'] ?? null), 'a0000001') && str_contains((string) json_encode($st['targets'] ?? null), '"ok"'), (string) json_encode($st['targets'] ?? null));
    $d = json_decode((string) @file_get_contents("$t/data/state/target-a0000001/disk.json"), true) ?: [];
    check('usb run: ... «may be unplugged»', ($d['safe_to_unplug'] ?? null) === true, (string) json_encode($d));
    $s = $w->sums();
    $in("echo more >$t/mnt/maple/Fotos/a/4; rm $t/mnt/maple/Fotos/a/1");
    $copy();
    $settings("[share \"Fotos\"]\nmode = kopia\n[share \"Film\"]\nmode = snapshot\n");
    sleep(61 - (int) date('s'));                // the engine never uses a run's name twice
    $o = $run();
    $fotos = $w->unit('Shares/Fotos')['states'];
    same('usb run: the second run - one more state of Fotos, none of the share that is local only now', [2, 1, ''], [count($fotos), count($w->unit('Shares/Film')['states']), $w->diff("Shares/Fotos/" . end($fotos), 'maple/Fotos')], $o);
    $w->same('usb run: ... second', $s);
    // --target-forget
    $s = $w->sums();
    $forget = function (string $a) use ($in, $engine): array {
        $o = $in('bash ' . shellQuote("$engine/backup.sh") . " $a 2>/dev/null");
        return [json_decode($o, true) ?: [], $o];
    };
    $st = (string) file_get_contents("$t/data/state/status.json");
    [$j, $x] = $forget('--target-forget=a0000001 --unit=Shares/Fotos');
    same('usb run: --target-forget of something still backed up - refused, one line of JSON', [false, 'still_backed_up'], [$j['ok'] ?? null, $j['why'] ?? null], $x);
    [$j, $x] = $forget('--target-forget=b0000001 --unit=Shares/Fotos');
    same('usb run: ... of a target nobody knows', [false, 'target'], [$j['ok'] ?? null, $j['why'] ?? null], $x);
    $w->same('usb run: ... refused', $s);
    $lock = proc_open(['flock', "$t/data/state/lock", 'sleep', '5'], [], $p);
    usleep(400000);
    [$j, $x] = $forget('--target-forget=a0000001 --unit=Shares/Film');
    same('usb run: ... while a run has the engine', [false, 'busy'], [$j['ok'] ?? null, $j['why'] ?? null], $x);
    proc_close($lock);
    [$j, $x] = $forget('--target-forget=a0000001 --unit=Shares/Film');
    same('usb run: ... of what is local only now: gone, forget.json says it, the run\'s status is untouched, the disk let go', [true, 1, 0, 'done', $st, [], true],
        [$j['ok'] ?? null, $j['states'] ?? null, $j['left'] ?? null, $w->json('forget.json')['state'] ?? null, (string) file_get_contents("$t/data/state/status.json"), array_filter(array_column($w->json('states.json')['units'], 'dir'), fn ($x) => $x === 'Shares/Film'),
         (json_decode((string) file_get_contents("$t/data/state/target-a0000001/disk.json"), true) ?: [])['safe_to_unplug'] ?? null], $x . substr((string) @file_get_contents("$t/data/logs/target-forget.log"), -2000));
    $w->same('usb run: ... the others', array_filter($s, fn ($d) => !str_contains($d, '/Film/'), ARRAY_FILTER_USE_KEY));
    // --part-accept=empty:...
    $in("mkdir $t/mnt/maple/Film/old; mv $t/mnt/maple/Fotos/* $t/mnt/maple/Film/old/");
    sleep(61 - (int) date('s'));
    $o = $run();
    $was = end($fotos);
    $now = $w->unit('Shares/Fotos')['states'];
    $last = array_column($w->json('states.json')['units'] ?? [], 'last', 'dir')['Shares/Fotos'] ?? [];
    same('usb run: a share emptied - the disk waits for it, its newest state stays the newest', ['held', 'empty', $was], [$last['result'] ?? null, $last['code'] ?? null, end($now)], $o);
    $bad = [];
    foreach (['Fotos', 'empty:', 'empty:/etc', 'empty:../x', 'empty:a//b', "empty:a\nb", 'base:', 'base:a/b', "base:a\nb", 'ds:', 'ds:1x', 'sub:x'] as $k) {
        [$j] = $forget(shellQuote("--part-accept=$k"));
        $bad[$k] = $j['why'] ?? $j;
    }
    same('usb run: --part-accept with a key that is none of its own - refused, one line of JSON', array_fill_keys(array_keys($bad), 'key'), $bad);
    $lock = proc_open(['flock', "$t/data/state/lock", 'sleep', '5'], [], $p);
    usleep(400000);
    [$j, $x] = $forget('--part-accept=empty:Fotos');
    same('usb run: ... while a run has the engine', [false, 'busy'], [$j['ok'] ?? null, $j['why'] ?? null], $x);
    proc_close($lock);
    [$j, $x] = $forget('--part-accept=empty:Fotos');
    [$j2] = $forget('--part-undo=empty:Film');
    $f = fn () => array_keys((json_decode((string) @file_get_contents("$t/data/state/meant-empty.json"), true) ?: [])['accepted'] ?? []);
    same('usb run: ... «that\'s intended»: noted, the key said; nothing to take back for another share', [true, 'empty:Fotos', ['empty:Fotos'], 'not_missing'], [$j['ok'] ?? null, $j['key'] ?? null, $f(), $j2['why'] ?? null], $x);
    $in("mv $t/mnt/maple/Film/old/* $t/mnt/maple/Fotos/; rmdir $t/mnt/maple/Film/old");
    $copy();
    sleep(61 - (int) date('s'));
    $o = $run();
    $fotos = $w->unit('Shares/Fotos')['states'];
    same('usb run: ... something is in it again: the next run ends the word by itself and has the share', [[], true, ''], [$f(), end($fotos) !== $was, $w->diff('Shares/Fotos/' . end($fotos), 'maple/Fotos')], $o);
    // what is mounted is noted by a run that ends at once, and by the plugin's own look
    $seen = fn () => array_keys((json_decode((string) @file_get_contents("$t/data/state/disks-seen.json"), true) ?: [])['disks'] ?? []);
    $had = $seen();
    $w->disks(['disk3' => 'Mounted']);
    file_put_contents("$t/data/settings.ini", "[general]\nthis is nothing\n");
    $o = $run();
    $early = $seen();
    $w->disks(['disk3' => 'Mounted', 'disk4' => 'Mounted', 'disk6' => 'Unmountable: Unsupported or no file system']);
    [, $x] = $forget('--seen; echo "seen=$?"');
    same('usb run: every run notes which disks are mounted - also one that ends at its start; --seen does, without a word; a disk without a file system is not among them', [['maple'], 0, ['disk3', 'maple'], "seen=0\n", ['disk3', 'disk4', 'maple']],
        [$had, preg_match('/^exit=0$/m', $o), (function (array $l) { sort($l); return $l; })($early), $x, (function (array $l) { sort($l); return $l; })($seen())], $o);
    unlink("$t/data/settings.ini");
    [$j] = $forget('--part-accept=base:disk6');
    $settings("[share \"Fotos\"]\nmode = kopia\n");
    [$j2] = $forget('--part-accept=base:disk4');
    [$j3] = $forget('--part-accept=base:disk6');
    [$j4] = $forget('--part-undo=base:disk6');
    same('usb run: --part-accept=base:<disk> - not without settings; only for one that is not mounted; taken back', ['no_settings', 'not_missing', [true, 'base:disk6'], true, []], [$j['why'] ?? null, $j2['why'] ?? null, [$j3['ok'] ?? null, $j3['key'] ?? null], $j4['ok'] ?? null, $f()]);
    $w->close('usb run');
}

/** The text of files.sh: never a global sync, never by name, no writer on a dated path, every state of the disk's side in a child */
function testUsbWriteText(): void
{
    $src = (string) file_get_contents(OFFICE_DIR . '/backup/lib/files.sh');
    $code = preg_replace('/^\s*#.*$|\s#\s.*$/m', '', $src);
    $bad = [];
    foreach (explode("\n", (string) $code) as $i => $l) {
        if (preg_match('/(^|[;&|({]\s*)sync\s*($|[;&|}])/', trim($l)) || preg_match('/\b(pkill|killall)\b/', $l) || preg_match('/\bumount\s+-[a-z]*l/', $l)) {
            $bad[] = ($i + 1) . ': ' . trim($l);
        }
    }
    same('usb text: never a global sync (an array disk asleep or dead would hang it), never a process by name, never a lazy unmount', [], $bad);
    preg_match_all('/^.*\brm -rf\b.*$/m', (string) $code, $m);
    $rm = array_values(array_filter(array_map('trim', $m[0]), fn ($l) => !str_contains($l, '$FL_TMP') && !str_contains($l, '/tmp') && !str_contains($l, '"$D/weg-lk"') && !str_contains($l, '-- "$1/weg-teil"')));
    same('usb text: one deleter of folders (_fl_rm), one that takes a half-read file out of the copy being made (_fl_back), the hardlinks\' own folder weg-lk and the one of the file being written, weg-teil', 2, count($rm), implode("\n", $rm));
    check('usb text: rsync hides the ACLs\' second face on both sides', substr_count((string) $code, "'--filter=-xsr trusted.SGI_ACL_*'") === 2 && substr_count((string) $code, 'trusted.SGI_ACL_') === 2);
    check('usb text: backup.sh ends the writers before the disk is let go', (bool) preg_match('/files_stop\b/', (string) file_get_contents(OFFICE_DIR . '/backup/backup.sh')));
}

/** M4: a share on two pools, a file on the first and a folder of the same name on the second - the first wins, as /mnt/user shows it, and the folder is named */
function testUsbWriteHidden(): void
{
    if (($no = usbWriteNeeds()) !== '') {
        check("usb write: a folder behind a file - not run here ($no)", true);
        return;
    }
    $w = new UsbWrite('hidden');
    $two = 'Fotos|maple,disk1|split';
    $w->disks(['disk1' => 'Mounted']);
    $w->src('echo first >x; mkdir -p deep both; echo first >deep/y; ln -s nowhere lnk; echo a >both/a');
    $w->src('mkdir -p x/sub deep/y lnk both; echo in >x/in; echo in >x/sub/in; echo in >deep/y/in; echo in >lnk/in; echo b >both/b; echo b2 >x2', 'disk1/Fotos');
    $look = fn (string $st) => trim($w->disk("cd Test/Shares/Fotos/$st && find . | LC_ALL=C sort | xargs; cat x deep/y 2>/dev/null | xargs"));
    $r = $w->night('', [], $two);
    $rec = $w->record('Shares/Fotos', $r['state']);
    same('usb write: a file on the first pool, a folder of its name on the second - the file is copied, the folder named, beside it everything of both', [
        'ok', '. ./both ./both/a ./both/b ./deep ./deep/y ./lnk ./x ./x2' . "\nfirst first", ['deep/y', 'lnk', 'x'], true],
        [$r['result'], $look($r['state']), $rec['hidden'] ?? null, in_array('target_files_hidden', $r['codes'], true)], $w->log);
    same('usb write: ... states.json names them for the page', [['deep/y', 'lnk', 'x'], 3], [$w->json('states.json')['units'][0]['hidden'] ?? null, $w->json('states.json')['units'][0]['states'][0]['hidden'] ?? null]);
    $old = $w->sums();
    // the file goes: the folder behind it is there now, whole
    $w->src('rm x', 'maple/Fotos');
    $r = $w->night('', [], $two);
    same('usb write: ... the file deleted on the first pool: the folder of the second is copied, the others still named', [
        'ok', '. ./both ./both/a ./both/b ./deep ./deep/y ./lnk ./x ./x/in ./x/sub ./x/sub/in ./x2' . "\nfirst", ['deep/y', 'lnk']],
        [$r['result'], $look($r['state']), $w->record('Shares/Fotos', $r['state'])['hidden'] ?? null], $w->log);
    $w->same('usb write: ... a folder behind a file', $old);
    // the other way round (a folder first, a file behind it) is what rsync does anyway: the folder, nothing named
    $w->src('rm -r deep/y lnk; mkdir deep/y; echo first-dir >deep/y/f', 'maple/Fotos');
    $w->src('rm -r deep/y lnk; echo behind >deep/y', 'disk1/Fotos');
    $r = $w->night('', [], $two);
    same('usb write: ... a folder on the first pool, a file behind it on the second: the folder, nothing named', ['ok', true, [], false],
        [$r['result'], str_contains($look($r['state']), './deep/y ./deep/y/f ./x'), $w->record('Shares/Fotos', $r['state'])['hidden'] ?? null, in_array('target_files_hidden', $r['codes'], true)], $w->log);
    $w->close('usb write: a folder behind a file');
}

/** M5: a time XFS can't hold (1601, 2600) is not compared again every night: noted once, then taken from the state before while the source holds the very same file */
function testUsbWriteClamped(): void
{
    if (($no = usbWriteNeeds()) !== '') {
        check("usb write: times the disk can't hold - not run here ($no)", true);
        return;
    }
    $w = new UsbWrite('clamped');
    $w->src('head -c 8000000 /dev/urandom >win; touch -d "1601-01-01 UTC" win; echo far >far; touch -d "2600-01-01 UTC" far; echo n >norm; mkdir d; echo m >d/more');
    if (trim($w->src('stat -c %Y win')) !== '-11644473600') {
        check('usb write: times the disk can\'t hold - not run here (the test\'s folder can\'t hold them)', true);
        $w->close('usb write: times the disk can\'t hold');
        return;
    }
    $ext = fn (string $st) => trim($w->disk("xfs_io -r -c 'fiemap' Test/Shares/Fotos/$st/win | tail -n +2 | awk '{ print \$3 }' | xargs"));
    $rec = fn (array $r) => $w->record('Shares/Fotos', $r['state']);
    // the share to the last attribute but for the two times the disk can't hold (the diff compares contents: «.f..t» is the time alone)
    $diff = fn (array $r) => trim((string) preg_replace('/^\.f\.\.t\.{6} (far|win)$/m', '', $w->diff("Shares/Fotos/{$r['state']}", 'maple/Fotos')));
    $n1 = $w->night();
    $n2 = $w->night();
    same('usb write: a file of 1601 and one of 2600 - the night after their first copy they are noted (the disk holds the nearest time), the copy is the share', [
        'ok', ['far', 'win'], 64, ''],
        [$n2['result'], array_column($rec($n2)['clamped']['files'] ?? [], 'path'), strlen($rec($n2)['clamped']['rules'] ?? ''), $diff($n2)], $w->log);
    $n3 = $w->night();
    same('usb write: ... the third night they are taken from the state before as they are: not read again, not one block written anew, counted all the same; still noted', [
        'ok', true, $ext($n2['state']), [4, 8000008], ['far', 'win'], ''],
        [$n3['result'], str_contains($w->log, '2 file(s) with a time the disk can\'t hold, unchanged in the source'), $ext($n3['state']), [$rec($n3)['files'] ?? 0, $rec($n3)['bytes'] ?? 0],
         array_column($rec($n3)['clamped']['files'] ?? [], 'path'), $diff($n3)], $w->log);
    $old = $w->sums();
    // a mode changed (the change time with it): read again, the state has the new mode; the other one is still taken as it was
    $w->src('chmod 600 win');
    $n4 = $w->night();
    same('usb write: ... its mode changed in the source: compared again, the copy is the share, the other one taken as it was', ['ok', true, '600', ''],
        [$n4['result'], str_contains($w->log, '1 file(s) with a time the disk can\'t hold'), trim($w->disk("stat -c %a Test/Shares/Fotos/{$n4['state']}/win")), $diff($n4)], $w->log);
    // the same size, written anew and set back to 1601 by hand: never taken from the state before
    $w->src('head -c 8000000 /dev/urandom >win; touch -d "1601-01-01 UTC" win; echo FAR >far; touch -d "2600-01-01 UTC" far');
    $n5 = $w->night();
    same('usb write: ... both written anew with the same size and set back to their old time: the new contents are in the copy', ['ok', ''],
        [$n5['result'], $diff($n5)], $w->log);
    // a rule changed since the state before: nothing is taken as it was that night
    $w->src('echo x >skip.tmp');
    $w->settings("[share \"Fotos\"]\nmode = kopia\nkopia_ignore = *.tmp\n");
    $n6 = $w->night();
    $l6 = $w->log;
    $n7 = $w->night();
    same('usb write: ... a new rule: the first night under it nothing is taken as it was, the next one again', ['ok', false, 'ok', true, ['far', 'win']],
        [$n6['result'], str_contains($l6, 'unchanged in the source'), $n7['result'], str_contains($w->log, '2 file(s) with a time the disk can\'t hold'),
         array_column($rec($n7)['clamped']['files'] ?? [], 'path')], $w->log);
    $w->same('usb write: ... times the disk can\'t hold', $old);
    // one more such file while two are already taken as they were: the check of those two must not eat the copy's list (review F1)
    $w->src('echo t >third; touch -d "1601-01-01 UTC" third');
    $n8 = $w->night();
    $n9 = $w->night();
    $n10 = $w->night();
    same('usb write: ... a third file of 1601 beside two already noted: noted the night after its first copy too, and taken as it was from then on', [
        'ok', 'ok', ['far', 'third', 'win'], 'ok', true, ''],
        [$n8['result'], $n9['result'], array_column($rec($n9)['clamped']['files'] ?? [], 'path'), $n10['result'], str_contains($w->log, '3 file(s) with a time the disk can\'t hold'),
         trim((string) preg_replace('/^(\.f\.\.t\.{6} (far|win|third)|>f\+{9} skip\.tmp)$/m', '', $w->diff("Shares/Fotos/{$n10['state']}", 'maple/Fotos')))], $w->log);        // skip.tmp: left out by the rule above
    $w->close('usb write: times the disk can\'t hold');
}

/**
 * 2.94: what never goes to Kopia never goes to an unencrypted disk either - Jack Streamer's copies under their temporary name (exactly the two
 * names of lib/common.sh KOPIA_NEVER, at any depth, also in a share with rules of its own) - and the packages another server left in the backup
 * place (found-<day>/, moved aside by the first run) stay off the disk and are never touched
 */
function testUsbWriteNever(): void
{
    if (($no = usbWriteNeeds()) !== '') {
        check("usb write: what never goes to a disk - not run here ($no)", true);
        return;
    }
    $w = new UsbWrite('never', 400, [], "[share \"Fotos\"]\nmode = kopia\n[share \"Zwei\"]\nmode = kopia\nkopia_ignore = *.tmp\n[share \"UnraidSecretaryOffice\"]\nmode = snapshot\n");
    $all = 'Fotos|maple|single Zwei|maple|single UnraidSecretaryOffice|maple|single';
    $names = ['.uso-jack-copy-0123456789ab', '..uso-jack-copy-0123456789ab.Ab12Cd', 'film.mkv', '.uso-gather-copy', 'uso-jack-copy-x', 'Urlaub.uso-jack-copy-2024.mkv', '.uso-jack-copy-notes',
              '.uso-jack-copy-0123456789abc', '.uso-jack-copy-0123456789AB', '..uso-jack-copy-0123456789ab.Ab12C', 'x.uso-jack-copy-0123456789ab'];
    $mk = 'mkdir -p deep/er; for d in . deep/er; do for n in ' . implode(' ', array_map('shellQuote', $names)) . '; do echo "$n" >"$d/$n"; done; done; echo t >skip.tmp';
    $w->src($mk);
    $w->src($mk, 'maple/Zwei');
    $w->src('mkdir -p backup/apps/mine backup/found-20261101/apps/theirs backup/found-20261101-0300-1/flash backup/found; echo "{}" >backup/apps/mine/manifest.json; echo "{}" >backup/found-20261101/apps/theirs/manifest.json; '
        . 'echo f >backup/found-20261101-0300-1/flash/flash.tar.gz; echo k >backup/found/keep; echo k >backup/found-notes.txt; echo k >found-20261101', 'maple/UnraidSecretaryOffice');
    $before = trim($w->src('find . -printf "%P %s %T@\n" | LC_ALL=C sort | sha256sum', 'maple/UnraidSecretaryOffice'));
    $n1 = $w->night('', [], $all);
    $ls = fn (string $unit) => array_values(array_filter(explode("\n", trim($w->disk("cd 'Test/$unit/{$n1['state']}' && find . -type f -printf '%P\\n' | LC_ALL=C sort")))));
    $kept = array_values(array_diff($names, array_slice($names, 0, 2)));
    $want = array_merge($kept, array_map(fn ($n) => "deep/er/$n", $kept));
    sort($want, SORT_STRING);
    same('usb write: Jack Streamer\'s copies under their temporary name stay off the disk - exactly his two names, at any depth; a name that only looks alike is copied', [
        'ok', $want], [$n1['result'], array_values(array_diff($ls('Shares/Fotos'), ['skip.tmp']))], $w->log);
    same('usb write: ... also in a share with rules of its own (in Kopia they would not hold there), beside its own rule', $want, $ls('Shares/Zwei'), $w->log);
    same('usb write: the packages another server left in the backup place (found-<day>/) stay off the disk - this server\'s place, and what only looks alike, are on it', [
        'backup/apps/mine/manifest.json', 'backup/found-notes.txt', 'backup/found/keep', 'found-20261101'], $ls('Shares/UnraidSecretaryOffice'), $w->log);
    same('usb write: ... and nothing in the backup place was touched', $before, trim($w->src('find . -printf "%P %s %T@\n" | LC_ALL=C sort | sha256sum', 'maple/UnraidSecretaryOffice')));
    // a second night (a clone of the first state, the rules read again): the same, the first state as it was
    $old = $w->sums();
    $n2 = $w->night('', [], $all);
    same('usb write: ... the next night the same', ['ok', $want], [$n2['result'], array_values(array_filter(explode("\n", trim($w->disk("cd 'Test/Shares/Zwei/{$n2['state']}' && find . -type f -printf '%P\\n' | LC_ALL=C sort")))))], $w->log);
    $w->same('usb write: ... what never goes to a disk', $old);
    $w->close('usb write: what never goes to a disk');
}

/** M6: two disks that are copies of each other (cloned block by block), used in turn - each has an id of its own, and the doubt of the one in the drawer is never dropped */
function testUsbWriteTwins(): void
{
    if (($no = usbWriteNeeds()) !== '') {
        check("usb write: two disks, copies of each other - not run here ($no)", true);
        return;
    }
    $w = new UsbWrite('twins');
    $marker = fn () => json_decode($w->disk('cat ' . TARGET_MARKER), true) ?: [];
    $a = $w->dev;
    $use = function (string $dev) use ($w): void {
        @unlink("{$w->t}/by-uuid/aaaa-0001");
        $w->dev = $dev;
        $w->plug();
    };
    $w->src('mkdir a; for i in 1 2 3 4 5 6; do head -c 100000 /dev/urandom >a/$i; done');
    $n1 = $w->night();
    $m1 = $marker();
    $se = $w->json('session.json');
    same('usb write: the first night gives the disk an id and a token of its own, noted on the server', ['ok', 1, 1, [$m1['token'] ?? '-'], false, 'a0000001', 'Test'],
        [$n1['result'], preg_match('/^[0-9a-f]{16}$/D', $m1['disk_id'] ?? ''), preg_match('/^[0-9a-f]{16}$/D', $m1['token'] ?? ''), $se['disks'][$m1['disk_id'] ?? '-']['tokens'] ?? null,
         $se['disks'][$m1['disk_id'] ?? '-']['open'] ?? null, $m1['id'] ?? null, $m1['folder'] ?? null], $w->log);
    // disk B: a copy of A, block by block, taken now (the same filesystem UUID, the same marker)
    exec('cp --sparse=always ' . shellQuote("{$w->t}/disk.img") . ' ' . shellQuote("{$w->t}/disk-b.img"));
    $b = trim((string) shell_exec('losetup -f --show ' . shellQuote("{$w->t}/disk-b.img")));
    @symlink('/sys/class/block/' . basename($b), "{$w->t}/sys/" . basename($b));
    // A's next night does not end cleanly (a bridge that lied): a file it wrote has the right size and time and other bytes
    $w->src('head -c 120000 /dev/urandom >a/new; head -c 110000 /dev/urandom >a/2');
    $n2 = $w->night();
    $w->disk("cd Test/Shares/Fotos/{$n2['state']}/a; touch -r new {$w->t}/ref/t; dd if=/dev/zero of=new bs=4096 count=3 seek=2 conv=notrunc 2>/dev/null; touch -r {$w->t}/ref/t new");
    $f = "{$w->t}/data/state/target-a0000001/session.json";
    $j = json_decode((string) file_get_contents($f), true);
    $j['disks'][$m1['disk_id']]['open'] = true;
    file_put_contents($f, json_encode(['open' => true] + $j));
    $sa = $w->sums();
    // B is plugged in instead: told apart, its own newest state compared; A's doubt stays where it is
    $use($b);
    $w->src('echo b >a/b');
    $n3 = $w->night();
    $mb = $marker();
    $se = $w->json('session.json');
    same('usb write: the copy is plugged in instead - told apart (an id of its own, said), its state is the share, the other disk\'s doubt kept on the server', [
        'ok', true, true, '', true, ($j['disks'][$m1['disk_id']]['tokens'] ?? null), true],
        [$n3['result'], in_array('target_files_twin', $n3['codes'], true), ($mb['disk_id'] ?? '') !== ($m1['disk_id'] ?? '') && preg_match('/^[0-9a-f]{16}$/D', $mb['disk_id'] ?? ''),
         $w->diff("Shares/Fotos/{$n3['state']}", 'maple/Fotos'), ($se['disks'][$m1['disk_id']]['open'] ?? null) === true, $se['disks'][$m1['disk_id']]['tokens'] ?? null,
         ($se['disks'][$mb['disk_id'] ?? '-']['open'] ?? null) === false], $w->log);
    $sb = $w->sums();
    // A again: what its session that did not end cleanly wrote is compared - the damaged file is right in the new state
    $use($a);
    $n4 = $w->night();
    same('usb write: ... the first disk again: its doubt was not dropped - what its unclean run wrote is compared, the new state is the share, no word of a copy', [
        'ok', true, '', false, $m1['disk_id'] ?? '-'],
        [$n4['result'], str_contains($n4['out'], 'did not end cleanly'), $w->diff("Shares/Fotos/{$n4['state']}", 'maple/Fotos'), in_array('target_files_twin', $n4['codes'], true), $marker()['disk_id'] ?? null], $w->log);
    $w->same('usb write: ... the first disk', $sa);
    // B again: the same disk as last time, nothing to compare, nothing said
    $use($b);
    $w->src('echo c >a/c');
    $n5 = $w->night();
    same('usb write: ... the copy again: known as itself (its id kept), nothing said', ['ok', false, true, ''],
        [$n5['result'], in_array('target_files_twin', $n5['codes'], true), ($marker()['disk_id'] ?? null) === ($mb['disk_id'] ?? ''), $w->diff("Shares/Fotos/{$n5['state']}", 'maple/Fotos')], $w->log);
    $w->same('usb write: ... the copy', $sb);
    $use($a);
    exec('losetup -d ' . shellQuote($b));
    // F4: the same token that isn't the one noted, when the server's notes were set back (the data folder restored from before that run)
    $why = fn (array $n) => preg_match('/^item target_files_twin .* why=(\w+)$/m', $n['out'], $m) ? $m[1] : null;
    $says = fn (array $n) => [str_contains($n['out'], 'is a copy of another disk'), str_contains($n['out'], 'notes were set back')];
    same('usb write: a copy plugged in is called one, nothing else', ['copy', [true, false]], [$why($n3), $says($n3)], $n3['out']);
    $w->night();
    $old = (string) file_get_contents($f);
    $w->src('echo d >a/d');
    $w->night();
    file_put_contents($f, $old);
    $w->src('echo e >a/e');
    $n6 = $w->night();
    same('usb write: the server\'s notes set back behind the disk - said as that, no word of a copy; its newest state compared, the new one is the share', ['ok', 'set_back', [false, true], true, ''],
        [$n6['result'], $why($n6), $says($n6), in_array('target_files_twin', $n6['codes'], true), $w->diff("Shares/Fotos/{$n6['state']}", 'maple/Fotos')], $w->log);
    $n7 = $w->night();
    same('usb write: ... once: the next night knows the disk', ['ok', null], [$n7['result'], $why($n7)], $w->log);
    // a marker that doesn't count its openings (the office wrote it anew, an engine before this one): both causes are named
    $old = (string) file_get_contents($f);
    $w->night();
    file_put_contents($f, $old);
    $w->disk('jq -c "del(.opens)" ' . TARGET_MARKER . ' >m && mv -f m ' . TARGET_MARKER);
    $n8 = $w->night();
    same('usb write: ... not to be told apart: both are named', ['ok', 'unknown', [true, true]], [$n8['result'], $why($n8), $says($n8)], $w->log);
    // F5: a disk the notes don't know, and its marker can't be written (full): no new id is noted night after night
    $old = (string) file_get_contents($f);
    $w->night();
    file_put_contents($f, $old);
    $had = $w->json('session.json')['disks'] ?? [];
    $no = 'eval "$(declare -f files_write | sed "1s/.*/real_write()/")"; files_write() { [[ "${3:-}" != */' . TARGET_MARKER . ' ]] || { echo "No space left on device" >"$FL_TMP/do"; return 1; }; real_write "$@"; }';
    $got = [];
    for ($i = 1; $i <= 3; $i++) {
        $w->src("echo $i >a/full");
        $n = $w->night($no);
        $got[] = [$n['result'], $why($n), str_contains($n['out'], 'could not be given an id of its own yet'), ($w->json('session.json')['disks'] ?? []) === $had, $w->diff("Shares/Fotos/{$n['state']}", 'maple/Fotos')];
    }
    same('usb write: a marker that can\'t be written, three nights: no disk is added to the notes, the others\' entries as they were, nothing said but in the log, the states are the share', array_fill(0, 3, ['ok', null, true, true, '']), $got, $w->log);
    $n9 = $w->night();
    $se = $w->json('session.json')['disks'] ?? [];
    same('usb write: ... once it can be written: one entry, the disk\'s own, and said', ['ok', 'set_back', 1, true], [$n9['result'], $why($n9), count($se) - count($had), isset($se[$marker()['disk_id'] ?? '-'])], $w->log);
    // an engine before the count opened the disk: it leaves the marker's as it is and writes its notes without one. Counted on, not from 1 - a copy made
    // before that would look like notes that were set back; the other way round (the office wrote the marker) the notes' counts
    $n = (int) ($marker()['opens'] ?? 0);
    $strip = fn (string $file, string $jq) => exec("jq -c '$jq' $file >{$w->t}/strip && cat {$w->t}/strip >$file");
    $strip($f, 'del(.disks[].opens)');
    $r1 = $w->night();
    $a = [$n > 0, $r1['result'], $r1['codes'], ($marker()['opens'] ?? 0) - $n, $w->json('session.json')['disks'][$marker()['disk_id'] ?? '-']['opens'] ?? null];
    $w->disk('jq -c "del(.opens)" ' . TARGET_MARKER . ' >strip && cat strip >' . TARGET_MARKER . '; rm strip');
    $r2 = $w->night();
    same('usb write: the count is missing in the notes or on the disk: nothing is said, it goes on from the one that has it', [[true, 'ok', [], 1, $n + 1], ['ok', [], $n + 2]],
        [$a, [$r2['result'], $r2['codes'], $marker()['opens'] ?? null]], $w->log);
    $w->close('usb write: two disks, copies of each other');
}

/** M8: one unit copied and the others held or failed is no «last copy» - the disk's record keeps its last whole one, and names the oldest unit's newest state */
function testUsbWriteOldest(): void
{
    if (($no = usbWriteNeeds()) !== '') {
        check("usb write: the oldest copy on the disk - not run here ($no)", true);
        return;
    }
    $w = new UsbWrite('oldest', 400, [], "[share \"Fotos\"]\nmode = kopia\n[share \"Zwei\"]\nmode = kopia\n");
    $two = 'Fotos|maple|single Zwei|maple|single';
    $w->src('echo a >a');
    $w->src('echo b >b', 'maple/Zwei');
    $n1 = $w->night('', [], $two);
    $t1 = $w->record('Shares/Zwei', $n1['state'])['source_time'] ?? -1;
    $d1 = $w->json('disk.json');
    $r1 = $w->json('result.json');
    same('usb write: both shares copied - the last copy is now, the oldest is tonight\'s, the run whole', ['ok', true, $t1, 'Shares/Fotos', true, $t1, 'Shares/Fotos', $t1],
        [$n1['result'], ($d1['last_copy'] ?? 0) > 0, $d1['oldest_copy'] ?? null, $d1['oldest_unit'] ?? null, $r1['whole'] ?? null, $r1['oldest_copy'] ?? null, $r1['oldest_unit'] ?? null, $w->json('states.json')['oldest']['time'] ?? null], $w->log);
    // the next night only Fotos gets its state: Zwei fails
    $w->src('echo a2 >a');
    $w->src('echo b2 >b', 'maple/Zwei');
    $n2 = $w->night('files_hidden() { FU_HIDDEN=(); [[ "$FU_KEY" != Zwei ]] || { files_failed hidden "" "the test says no"; return 1; }; }', [], $two);
    $d2 = $w->json('disk.json');
    $r2 = $w->json('result.json');
    same('usb write: ... one share copied, the other failed - no new «last copy», the oldest is Zwei of the night before, the run not whole, and the log says so', [
        'warnings', $d1['last_copy'] ?? -1, $t1, 'Shares/Zwei', false, $t1, 'Shares/Zwei', true, true],
        [$n2['result'], $d2['last_copy'] ?? null, $d2['oldest_copy'] ?? null, $d2['oldest_unit'] ?? null, $r2['whole'] ?? null, $r2['oldest_copy'] ?? null, $r2['oldest_unit'] ?? null,
         str_contains($n2['out'], 'copied longest ago: Shares/Zwei, its newest state of '), str_contains($n2['out'], 'stays at its last whole one')], $w->log);
    $n3 = $w->night('', [], $two);
    $t3 = $w->record('Shares/Zwei', $n3['state'])['source_time'] ?? -1;
    $d3 = $w->json('disk.json');
    same('usb write: ... both again: the last copy moves on, the oldest is tonight\'s', ['ok', true, $t3, true, $t3 > $t1],
        [$n3['result'], ($d3['last_copy'] ?? 0) > ($d1['last_copy'] ?? 0), $d3['oldest_copy'] ?? null, $w->json('result.json')['whole'] ?? null, true], $w->log);
    // Zwei is still set up and is not in tonight's plan (a pool left asleep): nothing failed, and still no «last copy» (review F2)
    $w->src('echo a3 >a');
    $n3b = $w->night('INV_LOCS[Zwei]="maple|zfs||"$\'\n\'', [], 'Fotos|maple|single');
    $d3b = $w->json('disk.json');
    same('usb write: ... one share copied, the other not in the plan (left asleep) - nothing failed, no new «last copy», the run not whole, the oldest is Zwei', [
        'ok', $d3['last_copy'] ?? -1, $t3, 'Shares/Zwei', false, true],
        [$n3b['result'], $d3b['last_copy'] ?? null, $d3b['oldest_copy'] ?? null, $d3b['oldest_unit'] ?? null, $w->json('result.json')['whole'] ?? null, str_contains($n3b['out'], 'stays at its last whole one')], $w->log);
    // a share new in the setup with no copy yet: the oldest is «none»
    $w->settings("[share \"Fotos\"]\nmode = kopia\n[share \"Zwei\"]\nmode = kopia\n[share \"Drei\"]\nmode = kopia\n");
    $w->src('echo c >c', 'maple/Drei');
    $n4 = $w->night('files_hidden() { FU_HIDDEN=(); [[ "$FU_KEY" != Drei ]] || { files_failed hidden "" "the test says no"; return 1; }; }', [], "$two Drei|maple|single");
    $d4 = $w->json('disk.json');
    same('usb write: ... a share that never got a copy there: the oldest is none (0), and named', ['warnings', 0, 'Shares/Drei', true],
        [$n4['result'], $d4['oldest_copy'] ?? null, $d4['oldest_unit'] ?? null, str_contains($n4['out'], 'Shares/Drei has no copy on it yet')], $w->log);
    $w->close('usb write: the oldest copy on the disk');
}

/** F3: why a unit was held stands in states.json until a run reaches it again - the page's reason, and what «That's intended…» goes by */
function testUsbWriteKeptReason(): void
{
    if (($no = usbWriteNeeds()) !== '') {
        check("usb write: the reason of a unit the run didn't reach - not run here ($no)", true);
        return;
    }
    $set = fn (string ...$s) => implode('', array_map(fn ($x) => "[share \"$x\"]\nmode = kopia\n", $s));
    $w = new UsbWrite('kept', 400, [], $set('Alt', 'Fotos', 'Zwei'));
    foreach (['Alt', 'Fotos', 'Zwei'] as $s) {
        $w->src('echo a >a', "maple/$s");
    }
    $all = 'Alt|maple|single Fotos|maple|single Zwei|maple|single';
    $two = 'Fotos|maple|single Zwei|maple|single';
    $last = fn (string $u = 'Shares/Fotos') => (fn ($l) => [$l['result'] ?? null, $l['code'] ?? null, $l['value'] ?? null, $l['run'] ?? null])(array_column($w->json('states.json')['units'] ?? [], 'last', 'dir')[$u] ?? []);
    $say = fn (string $p) => json_decode((string) strtok((string) preg_replace('/^(?!\{).*\n/m', '', $w->night('', ['MODE' => 'meant', 'HOW' => 'accept', 'UNIT' => "empty:$p"], $two, 0)['out']), "\n"), true) ?: [];
    $w->night('', [], $all);
    $w->settings($set('Fotos', 'Zwei'));
    $w->src('rm a');
    $h = $w->night('', [], $two);
    $held = ['held', 'empty', 'Fotos', $h['run']];
    same('usb write: an empty share is held, and states.json says why and since which run', [$held, [null, null, null, null]], [$last(), $last('Shares/Alt')], $w->log);
    $r1 = $w->night('INV_LOCS[Fotos]="maple|zfs||"$\'\n\'', [], 'Zwei|maple|single');
    same('usb write: ... its pool left asleep the night after: the reason stays, the other one\'s is tonight\'s', [$held, ['ok', null, null, $r1['run']], $r1['run']], [$last(), $last('Shares/Zwei'), $w->json('states.json')['run'] ?? null], $w->log);
    $r2 = $w->night('', ['UB_FILES_ROOM' => 1000000000], $two);
    same('usb write: ... the disk full before its turn: the same', ['full', $held, $r2['run']], [$r2['why'], $last(), $w->json('states.json')['run'] ?? null], $w->log);
    $f = $w->night('', ['MODE' => 'forget', 'UNIT' => 'Shares/Alt'], $two);
    same('usb write: ... another unit\'s states deleted by hand: the same', [true, $held], [str_contains($f['out'], 'forget rc=0'), $last()], $w->log);
    same('usb write: ... so «That\'s intended…» is taken, and the next run that reaches it says its own', [true, ['ok', null, null]], [$say('Fotos')['ok'] ?? null, $w->night('', [], $two) ? array_slice($last(), 0, 3) : null], $w->log);
    // what a reason is about is this disk, formatted once: nothing of it goes onto another one; nor does it outlive the unit's setup
    $w->src('echo b >b');
    $w->night('', [], $two);
    $w->src('rm b');
    $w->night('', [], $two);
    $j = $w->json('states.json');
    $f = "{$w->t}/data/state/target-" . UsbWrite::ID . '/states.json';
    file_put_contents($f, json_encode(['fs_uuid' => 'bbbb-0002'] + $j));
    $w->night('INV_LOCS[Fotos]="maple|zfs||"$\'\n\'', [], 'Zwei|maple|single');
    $a = $last();
    file_put_contents($f, json_encode($j));
    $w->settings($set('Zwei'));
    $w->night('', [], 'Zwei|maple|single');
    same('usb write: ... not a reason from another filesystem, nor one of a unit nobody copies any more', ['held', [null, null, null, null], [null, null, null, null]], [array_column($j['units'], 'last', 'dir')['Shares/Fotos']['result'] ?? null, $a, $last()], $w->log);
    $w->close('usb write: the reason stays');
}

/**
 * Found on a real server (2026-12-14): an app or VM without a folder of its own (an exporter: `kopia = yes`, no `folder`) was held every night
 * («settings.ini names no folder of it») and the disk never whole. Its package is all there is of it: a state of that, as Kopia does it;
 * held only without a package too. Nobody waits for what is left out (its only folder in a share set to off), for a flash that isn't on ZFS
 * (its archive lies in the place), or for a share that was empty at its setup and is nowhere: «last copy» moves on, none of them is the oldest
 */
function testUsbWriteOnlyPackage(): void
{
    if (($no = usbWriteNeeds()) !== '') {
        check("usb write: an app with its package only - not run here ($no)", true);
        return;
    }
    $set = "[share \"Fotos\"]\nmode = kopia\n[share \"UnraidSecretaryOffice\"]\nmode = snapshot\n[share \"Priv\"]\nmode = off\n[app \"exporter\"]\nkopia = yes\n[vm \"nodisk\"]\nkopia = yes\n"
        . "[app \"half\"]\nkopia = yes\nfolder = Priv/half\n";
    $w = new UsbWrite('pkgonly', 400, [], $set);
    $all = 'Fotos|maple|single UnraidSecretaryOffice|maple|single';
    $w->src('echo a >a');
    $w->src('mkdir -p backup/apps/exporter backup/vms/nodisk backup/apps/half; echo "{}" >backup/apps/exporter/manifest.json; echo "<x/>" >backup/apps/exporter/my-exporter.xml; echo "{}" >backup/vms/nodisk/manifest.json; echo "{}" >backup/apps/half/manifest.json',
        'maple/UnraidSecretaryOffice');
    $last = fn (string $u) => (fn ($l) => [$l['result'] ?? null, $l['code'] ?? null])(array_column($w->json('states.json')['units'] ?? [], 'last', 'dir')[$u] ?? []);
    $parts = fn (string $u) => array_column($w->json('states.json')['units'] ?? [], 'parts', 'dir')[$u] ?? null;
    // the night before, «half» still had its folder in a share that is backed up: a state of it, older than all others from now on
    $w->settings(str_replace('folder = Priv/half', 'folder = appdata/half', $set));
    $w->src('mkdir half; echo h >half/h', 'maple/appdata');
    $w->night('', [], "$all appdata|maple|single");
    $w->settings($set);
    $r = $w->night('', [], $all);
    same('usb write: an app and a VM without a folder of their own - each a state with its package, nothing held; the app whose only folder lies in a share set to off is left out (named in `left`); the disk whole, its last copy tonight, none of them the oldest',
        [['ok', null], ['ok', null], ['left_out', null], [], 'my-exporter.xml', ['UnraidSecretaryOffice/backup/apps/exporter'], true, true, ['Apps/half'], true],
        [$last('Apps/exporter'), $last('VMs/nodisk'), $last('Apps/half'), $r['codes'], trim($w->disk("ls Test/Apps/exporter/{$r['state']}/UnraidSecretaryOffice/backup/apps/exporter | grep xml")),
         $parts('Apps/exporter'), $w->json('result.json')['whole'] ?? null, ($w->json('disk.json')['last_copy'] ?? 0) > 0, $w->json('states.json')['left'] ?? null,
         !in_array($w->json('states.json')['oldest']['unit'] ?? '', ['Apps/half'], true)], $w->log);
    // no package either: held, and the disk not whole
    $w->src('rm -rf backup/apps/exporter', 'maple/UnraidSecretaryOffice');
    $w->settings($set . "[app \"ghost\"]\nkopia = yes\n");
    $was = $w->json('disk.json')['last_copy'] ?? -1;
    $r = $w->night('', [], $all);
    same('usb write: ... one with neither a folder nor a package is held (no_parts); one whose package went away is held as gone; the last copy stays',
        [true, ['held', 'gone'], false, $was], [str_contains($r['out'], 'unit=Apps/ghost why=no_parts'), $last('Apps/exporter'), $w->json('result.json')['whole'] ?? null, $w->json('disk.json')['last_copy'] ?? null], $w->log);
    // the flash set to snapshot on a server whose /boot isn't ZFS (the plan makes an archive of it); a share that was empty when it was set up and is nowhere
    $w->settings("[share \"Fotos\"]\nmode = kopia\n[share \"UnraidSecretaryOffice\"]\nmode = snapshot\n[share \"Leer\"]\nmode = kopia\n[flash]\nmode = snapshot\n");
    $r = $w->night('', ['FLASH' => 'tar'], $all);
    same('usb write: ... the flash as an archive and a share empty since its setup: nobody waits for them - the disk whole, the last copy tonight, the oldest one of the units copied',
        ['ok', true, true, true], [$r['result'], $w->json('result.json')['whole'] ?? null, ($w->json('disk.json')['last_copy'] ?? 0) > $was,
         in_array($w->json('states.json')['oldest']['unit'] ?? '', ['Shares/Fotos', 'Shares/UnraidSecretaryOffice'], true)], $w->log);
    $w->close('usb write: an app with its package only');
}

/**
 * Review F5 (1): a unit left out once was carried as «left out» into every later night that gave it no word of its own (a disk full from the
 * start) - also after the user had set it back. The oldest copy then looked newer than it was. Carried over now only while its reason can
 * still hold: settings.ini and the «That's intended…» unchanged since the run that said it began
 */
function testUsbWriteLeftKept(): void
{
    if (($no = usbWriteNeeds()) !== '') {
        check("usb write: a unit left out, carried over only while that holds - not run here ($no)", true);
        return;
    }
    $set = "[share \"Fotos\"]\nmode = kopia\n[share \"UnraidSecretaryOffice\"]\nmode = snapshot\n[share \"Priv\"]\nmode = off\n[app \"half\"]\nkopia = yes\nfolder = Priv/half\n";
    $w = new UsbWrite('leftkept', 400, [], str_replace('folder = Priv/half', 'folder = appdata/half', $set));
    $all = 'Fotos|maple|single UnraidSecretaryOffice|maple|single';
    $w->src('echo a >a');
    $w->src('mkdir -p backup/apps/half; echo "{}" >backup/apps/half/manifest.json', 'maple/UnraidSecretaryOffice');
    $w->src('mkdir half; echo h >half/h', 'maple/appdata');
    $old = fn () => touch("{$w->t}/data/settings.ini", time() - 120);
    $j = fn () => (fn ($s) => [$s['left'] ?? null, $s['oldest']['unit'] ?? null])($w->json('states.json'));
    $w->night('', [], "$all appdata|maple|single");
    $w->settings($set);
    $old();
    $b = $w->night('', ['CLOCK' => 'now'], $all);
    same('usb write: an app whose only folder lies in a share set to off is left out - not the oldest', ['ok', [['Apps/half'], 'Shares/Fotos']], [$b['result'], $j()], $w->log);
    $c = $w->night('', ['CLOCK' => 'now', 'UB_FILES_ROOM' => 1000000000], $all);
    same('usb write: ... a full disk the night after, nothing changed: still left out (carried over)', ['full', [['Apps/half'], 'Shares/Fotos']], [$c['why'], $j()], $w->log);
    $w->settings(str_replace('folder = Priv/half', 'folder = appdata/half', $set));
    $d = $w->night('', ['CLOCK' => 'now', 'UB_FILES_ROOM' => 1000000000], $all);
    same('usb write: ... set back to a folder that is backed up, the disk still full: no longer «left out» - its state of before is the oldest copy', ['full', [[], 'Apps/half']], [$d['why'], $j()], $w->log);
    $w->close('usb write: a unit left out, carried over only while that holds');
}

/**
 * Review F5b (6): a share left out because it was empty when it was set up (no id in settings.ini) and still is - carried over into a night
 * that gives it no word (a disk full from the start) only while it is still empty. Once it holds files, it counts again: nobody has a copy of it
 */
function testUsbWriteLeftShareFull(): void
{
    if (($no = usbWriteNeeds()) !== '') {
        check("usb write: a share left out as empty, carried over only while it is - not run here ($no)", true);
        return;
    }
    $set = "[share \"Fotos\"]\nmode = kopia\n[share \"UnraidSecretaryOffice\"]\nmode = snapshot\n[share \"Leer\"]\nmode = kopia\n";
    $w = new UsbWrite('leftfull', 400, [], $set);
    $all = 'Fotos|maple|single UnraidSecretaryOffice|maple|single';
    $w->src('echo a >a');
    $w->src('mkdir -p backup; echo k >backup/keep', 'maple/UnraidSecretaryOffice');
    $old = fn () => touch("{$w->t}/data/settings.ini", time() - 120);
    $j = fn () => (fn ($s) => [$s['left'] ?? null, $s['oldest']['unit'] ?? null])($w->json('states.json'));
    $old();
    $a = $w->night('', ['CLOCK' => 'now'], $all);
    same('usb write: a share empty since its setup and nowhere is left out - named in `left`', ['ok', ['Shares/Leer']], [$a['result'], $j()[0]], $w->log);
    $b = $w->night('', ['CLOCK' => 'now', 'UB_FILES_ROOM' => 1000000000], $all);
    same('usb write: ... a full disk the night after, still empty: still left out (carried over)', ['full', ['Shares/Leer']], [$b['why'], $j()[0]], $w->log);
    $w->src('echo x >x', 'maple/Leer');
    $c = $w->night('', ['CLOCK' => 'now', 'UB_FILES_ROOM' => 1000000000], "$all Leer|maple|single");
    same('usb write: ... it got files, the disk full from the start: no longer «left out» - it has no copy on the disk, so it is the oldest', ['full', [[], 'Shares/Leer']], [$c['why'], $j()], $w->log);
    $w->close('usb write: a share left out as empty, carried over only while it is');
}

/**
 * Review M2, K4: a disk taken over at Mr. Restori (state/target-<id>/marker.json `adopted`) that another server wrote on since this one
 * last did - its token on the disk is no copy's: never «a copy of another disk»; and a session that ended well notes its run beside its states
 * (Test/.uso-ended.json, round 5 - up to round 4 the marker's `closed`), so that whoever opens it next without notes of its own - another
 * server, a disk taken over - does not take the newest states for doubtful. Not noted when its end was not reached.
 */
function testUsbWriteTakenOver(): void
{
    if (($no = usbWriteNeeds()) !== '') {
        check("usb write: a disk taken over - not run here ($no)", true);
        return;
    }
    $w = new UsbWrite('taken');
    $marker = fn () => json_decode($w->disk('cat ' . TARGET_MARKER), true) ?: [];
    $put = fn (array $x) => $w->disk('printf %s ' . shellQuote((string) json_encode($x)) . ' >' . TARGET_MARKER);
    $ended = fn () => array_column(json_decode($w->disk('cat Test/.uso-ended.json'), true)['runs'] ?? [], 'server_id', 'run');
    $dir = "{$w->t}/data/state/target-" . UsbWrite::ID;
    $w->src('mkdir a; for i in 1 2 3; do echo "a $i" >a/$i; done');
    $n1 = $w->night();
    $m1 = $marker();
    same('usb write taken over (review K4, round 5): a session that ended well notes its run beside its states, with the server that made it; the marker says nothing of it',
        ['ok', [$n1['run'] => $w->server()], false], [$n1['result'], $ended(), array_key_exists('closed', $m1)], $w->log);

    // another server wrote on it (a new token; its run, noted above, is the newest on the disk); then this server took it over at Mr. Restori - after its notes
    $other = str_repeat('5', 16);
    $put(['token' => $other] + $m1);
    touch("$dir/session.json", time() - 100);
    $adopted = time() - 50;
    file_put_contents("$dir/marker.json", json_encode(['v' => 1, 'id' => UsbWrite::ID, 'whose' => 'mine', 'server_id' => $w->server(), 'name' => '', 'time' => $adopted, 'adopted' => $adopted]));
    $w->src('echo b >a/b');
    // round 4 (review C1, W1): what the other server's last session left on the disk is hurt - same size, same time (a bridge that lied)
    $hurt = $w->disk("cd 'Test/Shares/Fotos/{$n1['state']}/a' && t=\$(stat -c %y 2) && printf 'x 2\\n' >2 && touch -d \"\$t\" 2 && sync . && echo hurt");
    $n2 = $w->night();
    $m2 = $marker();
    $doubt = array_column($w->json('states.json')['units'][0]['states'] ?? [], 'doubt', 'state');
    same('usb write taken over (review M2, K4; rounds 4, 5): never called a copy of another disk - said as taken over; the run that made its newest state ended cleanly, '
        . 'as noted on the disk: that state is compared all the same (the hurt file is right in the new state), the states before it kept for it, and not called in doubt; '
        . 'the take-over kept in the note; this run noted beside the one before', ['hurt', 'ok', false, true, true, false, '', [$n1['run']], [$n2['state'] => false, $n1['state'] => false],
        [$n1['run'], $n2['run']], false, $adopted],
        [trim($hurt), $n2['result'], in_array('target_files_twin', $n2['codes'], true), str_contains($n2['out'], 'it was taken over here'), str_contains($n2['out'], 'ended cleanly, as noted on the disk'),
         str_contains($n2['out'], 'did not end cleanly'), $w->diff("Shares/Fotos/{$n2['state']}", 'maple/Fotos'), $w->json('session.json')['trusted'] ?? null, $doubt,
         array_keys($ended()), array_key_exists('closed', $m2), $w->json('marker.json')['adopted'] ?? null], $w->log);

    // another server again, its run's end not noted (it was cut off) - and no take-over since this server's notes: the old word, the old doubt
    $put(['token' => $other] + $m2);
    $w->disk('jq -c --arg r ' . shellQuote($n2['run']) . ' \'.runs |= map(select(.run != $r))\' Test/.uso-ended.json >e && mv -f e Test/.uso-ended.json');
    $w->src('echo c >a/c');
    $n3 = $w->night();
    same('usb write taken over: a token not this server\'s and no take-over since its notes - a copy of another disk or notes set back, as before; '
        . 'its end not said: its newest states compared', ['ok', true, false, true, ''],
        [$n3['result'], in_array('target_files_twin', $n3['codes'], true), str_contains($n3['out'], 'it was taken over here'), str_contains($n3['out'], 'did not end cleanly'),
         $w->diff("Shares/Fotos/{$n3['state']}", 'maple/Fotos')], $w->log);

    // a session cut off before its end (killed in its copy): its token on the disk, its end never said
    $w->src('echo d >a/d');
    $n4 = $w->night('rsync() { kill -9 "$ENGINE"; sleep 2; return 1; }');
    sleep(3);
    $m4 = $marker();
    same('usb write taken over (review K4, round 5): a session cut off - its run never noted on the disk', [false, true, true],
        [array_key_exists($n4['run'], $ended()), array_key_exists($n3['run'], $ended()), preg_match('/^[0-9a-f]{16}$/D', $m4['token'] ?? '') === 1], $n4['out'] . $w->log);
    $w->close('usb write: a disk taken over');
}


/**
 * Round 4 (the coordinator on reviews C1, C2, W1, W2), round 5 (K4 of the restore tester): the word that a run ended cleanly is only ever
 * SAID - it never stands in for comparing the newest states, nor for keeping the states before them. Since round 5 it is noted per run beside
 * the states (Test/.uso-ended.json), whatever else on the disk is in doubt; the marker's `closed` of round 4 is only taken off.
 */
function testUsbWriteClosedWord(): void
{
    if (($no = usbWriteNeeds()) !== '') {
        check("usb write: the disk's word of its clean end - not run here ($no)", true);
        return;
    }
    // C1 / W2: a doubt this server keeps from an earlier session - a later clean session that never reached that unit says nothing of its end on the disk
    $two = 'Fotos|maple|single Zwei|maple|single';
    $w = new UsbWrite('closedheld', 400, ['keep' => '60 0 0'], "[share \"Fotos\"]\nmode = kopia\n[share \"Zwei\"]\nmode = kopia\n");
    $w->src('for i in 1 2 3; do head -c 20000 /dev/urandom >f$i; done');
    $w->src('echo z >z', 'maple/Zwei');
    $n1 = $w->night('', [], $two);
    $w->src('head -c 20000 /dev/urandom >f4');
    $w->src('echo z2 >z2', 'maple/Zwei');
    $n2 = $w->night('files_let_go() { boom kill; }', [], $two);          // both units get a state, the run is killed before its session's end
    sleep(3);
    $hurt = $w->disk("cd 'Test/Shares/Fotos/{$n2['state']}' && t=\$(stat -c %y f4) && head -c 20000 /dev/zero >f4 && touch -d \"\$t\" f4 && sync . && echo hurt");
    $w->src('echo z3 >z3', 'maple/Zwei');
    $n3 = $w->night('', [], 'Zwei|maple|single');                      // Fotos not in this run: its state of night 2 stays in doubt
    $s3 = $w->json('session.json');
    $e3 = array_column(json_decode($w->disk('cat Test/.uso-ended.json'), true)['runs'] ?? [], 'run');
    @unlink("{$w->t}/data/state/target-" . UsbWrite::ID . '/session.json');   // whoever opens it next has no notes of it (a server after a take-over)
    $w->src('echo new >g');
    $n4 = $w->night('', [], $two);
    $doubt = fn (string $dir) => array_column(array_values(array_filter($w->json('states.json')['units'] ?? [], fn ($u) => $u['dir'] === $dir))[0]['states'] ?? [], 'doubt', 'state');
    same('usb write closed (round 4, C1/W2; round 5, K4): night 3 ended well while a state of night 2 is still in doubt here - night 3 is noted on the disk, night 2 not; '
        . 'opened without notes, night 2\'s state of Fotos is compared (the hurt file is right in the new state) and called in doubt, night 3\'s of Zwei is compared and not',
        ['hurt', 'warnings', [[$n2['run']], [$n1['run'], $n3['run']]], true, '', '', true, false],
        [trim($hurt), $n3['result'], [$s3['unclean'] ?? null, $e3], str_contains($n4['out'], 'did not end cleanly'),
         $w->diff("Shares/Fotos/{$n4['state']}", 'maple/Fotos'), $w->diff("Shares/Zwei/{$n4['state']}", 'maple/Zwei'), $doubt('Shares/Fotos')[$n2['state']] ?? null, $doubt('Shares/Zwei')[$n3['state']] ?? null],
        $n3['out'] . $w->log);
    $w->gone();

    // C2, round 5 (review W1): the marker can't be renewed (a full disk, the reserve gone too) and it says its last session ended cleanly (`closed`, as
    // an engine of round 4 left it): nothing rests on that word any more - the run goes on with the old token and takes the word off nowhere; deleting
    // states (Mr. Restori's «Delete states…», --target-forget) is not refused either
    $w = new UsbWrite('closedstale', 400, ['keep' => '60 0 0'], "[share \"Fotos\"]\nmode = kopia\n[share \"Zwei\"]\nmode = kopia\n");
    $marker = fn () => json_decode($w->disk('cat ' . TARGET_MARKER), true) ?: [];
    $w->src('for i in 1 2 3; do head -c 20000 /dev/urandom >f$i; done');
    $w->src('echo z >z', 'maple/Zwei');
    $n1 = $w->night('', [], $two);
    $w->disk('jq -c ".closed = .token" ' . TARGET_MARKER . ' >m && mv -f m ' . TARGET_MARKER);
    $m1 = $marker();
    $w->src('head -c 20000 /dev/urandom >f4');
    $refuse = 'eval "$(declare -f _fl_put | sed \'1s/^_fl_put/_rv_put/\')"; _fl_put() { if [[ "$1" == */marker.new ]]; then echo "No space left on device" >&2; return 1; fi; _rv_put "$@"; }';
    $n2 = $w->night($refuse, [], $two);
    $m2 = $marker();
    $after2 = $w->unit('Shares/Fotos')['states'];
    $w->settings("[share \"Fotos\"]\nmode = kopia\n");          // Zwei no longer backed up: its states may be deleted
    $f = $w->night($refuse, ['MODE' => 'forget', 'UNIT' => 'Shares/Zwei']);
    $n3 = $w->night();
    same('usb write closed (round 4, C2; round 5, W1): a marker that says «ended cleanly» and can\'t be renewed - the run writes all the same, with the old token; '
        . 'deleting a unit\'s states on such a disk is not refused; the next run writes again', [true, 'ok', [$n1['state'], $n2['state']], $m1['token'] ?? '-', true, 1, 'ok', ''],
        [($m1['closed'] ?? '') === ($m1['token'] ?? '-'), $n2['result'], $after2,
         $m2['token'] ?? null, str_contains($n2['out'], 'could not be renewed'), preg_match('/^forget rc=0 why= n=2 left=0$/m', $f['out']), $n3['result'], $w->diff("Shares/Fotos/{$n3['state']}", 'maple/Fotos')],
        $n2['out'] . $f['out'] . $w->log);
    $w->gone();

    // the retention: opened without notes, the newest state is in doubt - the one before it stays for it, also when the disk says its session ended cleanly
    $w = new UsbWrite('closedkeep', 400, ['keep' => '1 0 0']);
    $nights = [];
    foreach ([1, 2, 3] as $i) {
        $w->src("echo $i >f$i");
        $nights[$i] = $w->night();
    }
    $before = $w->unit('Shares/Fotos')['states'];
    @unlink("{$w->t}/data/state/target-" . UsbWrite::ID . '/session.json');
    $w->src('echo 4 >f4');
    $n4 = $w->night();
    same('usb write closed (round 4, N1): «1 0 0», the run that made the newest state ended cleanly (noted on the disk), opened without notes: that state (in doubt, '
        . 'not called so) and the one before it stay for this run', [[$nights[3]['state'], $nights[2]['state']], true, 'ok', [$n4['state'], $nights[3]['state'], $nights[2]['state']]],
        [array_values(array_reverse($before)), in_array($nights[3]['run'], array_column(json_decode($w->disk('cat Test/.uso-ended.json'), true)['runs'] ?? [], 'run'), true), $n4['result'],
         array_values(array_reverse($w->unit('Shares/Fotos')['states']))], $w->log);
    $w->gone();

    // round 5 (the restore tester's K4): A ends cleanly while an older state of its own is still in doubt -> B takes the disk over (no notes of it) and
    // ends cleanly -> A writes again. Neither A's nor B's last state is called in doubt; the one cut off stays so. A run name with a blank in a
    // record another tool wrote (review K3): the disk is not refused for it night after night
    $w = new UsbWrite('closedchain', 400, ['keep' => '60 0 0']);
    $notes = "{$w->t}/data/state/target-" . UsbWrite::ID . '/session.json';
    $doubt = fn () => array_column($w->json('states.json')['units'][0]['states'] ?? [], 'doubt', 'state');
    $w->src('for i in 1 2 3; do head -c 20000 /dev/urandom >f$i; done');
    $a1 = $w->night();
    $w->src('echo 2 >f2');
    $a2 = $w->night('files_let_go() { boom kill; }');                    // a state, then cut off before its session's end
    sleep(3);
    $w->src('echo 3 >f3');
    $a3 = $w->night();
    $sa = (string) file_get_contents($notes);                              // server A's notes
    unlink($notes);                                                        // server B: none of this disk
    $w->src('echo 4 >f4');
    $b4 = $w->night();
    $db = $doubt();
    $diff4 = $w->diff("Shares/Fotos/{$b4['state']}", 'maple/Fotos');
    $w->src('echo 4b >f4b');
    $b4b = $w->night();                                                    // B once more: A's state is still on the disk, but nothing of it is compared now
    $sb = (string) file_get_contents($notes);
    file_put_contents($notes, $sa);                                       // server A again, with its notes
    $w->src('echo 5 >f5');
    $a5 = $w->night();
    $da = $doubt();
    same('usb write closed (round 5, K4): A ends cleanly with a state of its own in doubt, B takes over and ends cleanly, A writes again - B calls A\'s last state not in doubt, '
        . 'A calls B\'s not in doubt; A\'s state cut off stays in doubt; each run compared what it had to (the new states are right)',
        [['ok', 'ok', 'ok'], [$b4['state'] => false, $a3['state'] => false], [$a5['state'] => false, $b4['state'] => false, $a3['state'] => false, $a2['state'] => true], '', '', false],
        [[$a3['result'], $b4['result'], $a5['result']], array_intersect_key($db, [$b4['state'] => 1, $a3['state'] => 1]),
         array_intersect_key($da, [$a5['state'] => 1, $b4['state'] => 1, $a3['state'] => 1, $a2['state'] => 1]),
         $diff4, $w->diff("Shares/Fotos/{$a5['state']}", 'maple/Fotos'), str_contains($b4['out'], 'did not end cleanly')],
        $b4['out'] . $a5['out'] . $w->log . $sb);
    same('usb write closed (round 5, review W2): B\'s next night - A\'s run still noted as taken over, its state still on the disk, but nothing of it compared: '
        . 'no word of comparing in the log', ['ok', true, false, false],
        [$b4b['result'], str_contains($b4['out'], 'each is compared'), str_contains($b4b['out'], 'each is compared'), str_contains($b4b['out'], 'did not end cleanly')],
        $b4['out'] . $a5['out'] . $w->log . $sb);
    // K3: the newest state's record names its run with a blank, the disk opened without notes
    $w->disk("jq -c '.run = \"x y\"' 'Test/Shares/Fotos/.uso/{$a5['state']}.json' >r && mv -f r 'Test/Shares/Fotos/.uso/{$a5['state']}.json'");
    unlink($notes);
    $w->src('echo 6 >f6');
    $k6 = $w->night();
    $k7 = $w->night();
    same('usb write closed (review K3): a run named with a blank in a record - the session is noted, the disk written, night after night', [['ok', 'ok'], false, ['x y']],
        [[$k6['result'], $k7['result']], str_contains($k6['out'] . $k7['out'], 'could not be noted'), $w->json('session.json')['unclean'] ?? null], $k6['out'] . $w->log);
    $w->close('usb write: the disk\'s word of its clean end');
}

/**
 * Round 6 (review 5 K2, K3): the note of the runs that ended cleanly (<folder>/.uso-ended.json) only says what is said of a state. «Delete states»
 * of ONE unit in another server's folder never takes that folder's note along (only forgetting the whole folder does); a note that can't be read
 * (a read error right there: `head` fails for it - the stand-in) never refuses the disk: taken as none, said in the log, written anew at the end.
 */
function testUsbWriteEndedNote(): void
{
    if (($no = usbWriteNeeds()) !== '') {
        check("usb write ended note: not run here ($no)", true);
        return;
    }
    $two = "[share \"Fotos\"]\nmode = kopia\n[share \"Alt\"]\nmode = kopia\n";
    $w = new UsbWrite('endednote', 400, ['keep' => '60 0 0'], $two);
    foreach (['Fotos', 'Alt'] as $x) {
        $w->src('for i in 1 2 3; do head -c 5000 /dev/urandom >$i; done', "maple/$x");
    }
    $all = 'Fotos|maple|single Alt|maple|single';
    $n1 = $w->night('', [], $all);
    $w->disk('cp -a Test Alt-Server; for f in Alt-Server/Shares/*/.uso/2*.json; do jq -c \'.server_id = "00112233445566ff"\' $f >t && mv t $f; done');
    $n2 = $w->night('', [], $all);
    $has = fn (): array => [trim($w->disk('test -f Alt-Server/.uso-ended.json && echo note')), trim($w->disk('ls Alt-Server/Shares 2>/dev/null | tr "\n" " "'))];
    $before = $has();
    $f1 = $w->night('', ['MODE' => 'forget', 'UNIT' => 'Shares/Alt', 'FOLDER' => 'Alt-Server'], $all);
    $after1 = $has();
    $f2 = $w->night('', ['MODE' => 'forget', 'UNIT' => '', 'FOLDER' => 'Alt-Server'], $all);
    same('ended note (round 6, review 5 K2): one unit of another server\'s folder forgotten - its note and the other unit stay; the whole folder forgotten - the note goes with it',
        [['ok', 'ok'], ['note', 'Alt Fotos'], 1, ['note', 'Fotos'], 1, false],
        [[$n1['result'], $n2['result']], $before, preg_match('/forget rc=0 why= n=1 /', $f1['out']), $after1, preg_match('/forget rc=0 why= n=1 /', $f2['out']),
         trim($w->disk('test -f Alt-Server/.uso-ended.json && echo note')) === 'note'], $f1['out'] . $f2['out'] . $w->log);

    // K3: this server's note can't be read (a read error on that file alone) - the run goes on, says so once, and notes its own clean end anew
    $w->src('echo x >x', 'maple/Fotos');
    $n3 = $w->night('head() { case "$*" in *.uso-ended.json*) echo "head: error reading: Input/output error" >&2; return 1;; esac; command head "$@"; }', [], $all);
    $runs = array_column(json_decode($w->disk('cat Test/.uso-ended.json'), true)['runs'] ?? [], 'run');
    same('ended note (round 6, review 5 K3): its note not to be read - the disk is not refused, the run is ok, the log says it was taken as none, this run noted anew',
        ['ok', true, false, true],
        [$n3['result'], str_contains($n3['out'], 'could not be read - taken as none'), str_contains($n3['out'], "what is on its disk can't be read"),
         in_array($n3['run'], $runs, true)], $n3['out'] . $w->log);
    $w->gone();
}

/**
 * Round 6 (review 5, H3 - the code reviewer's proof as a test): the note of clean ends with two REAL server ids (the chain of round 5 keeps one id
 * and only swaps the notes). A ends cleanly, B (another id, A its heir_of) writes and ends cleanly, A again (B its heir_of, its old notes): no state
 * in doubt. Then a run of B cut off, noted for A (the wrong server): opened without notes, that state stays in doubt.
 */
function testUsbWriteTwoServers(): void
{
    if (($no = usbWriteNeeds()) !== '') {
        check("usb write two servers: not run here ($no)", true);
        return;
    }
    $w = new UsbWrite('twoservers', 400, ['keep' => '60 0 0']);
    $notes = "{$w->t}/data/state/target-" . UsbWrite::ID . '/session.json';
    $marker = fn () => json_decode($w->disk('cat ' . TARGET_MARKER), true) ?: [];
    $put = fn (array $x) => $w->disk('printf %s ' . shellQuote((string) json_encode($x)) . ' >' . TARGET_MARKER);
    $ended = fn () => array_column(json_decode($w->disk('cat Test/.uso-ended.json'), true)['runs'] ?? [], 'server_id', 'run');
    $doubt = fn () => array_column($w->json('states.json')['units'][0]['states'] ?? [], 'doubt', 'state');
    $var = fn (string $guid) => file_put_contents("{$w->t}/var.ini", "mdState=\"STARTED\"\nfsState=\"Started\"\nregGUID=\"$guid\"\n");
    $A = $w->server();
    $B = substr(hash('sha256', 'uso-target:9999-5678-ABCD-0123456789AB'), 0, 16);
    $w->src('for i in 1 2 3; do head -c 20000 /dev/urandom >f$i; done');
    $a1 = $w->night();
    $sa = (string) file_get_contents($notes);
    // B takes it over as A's replacement
    $var('9999-5678-abcd-0123456789AB');
    $put(['server_id' => $B, 'heir_of' => [$A]] + $marker());
    unlink($notes);
    $w->src('echo b >fb');
    $b1 = $w->night();
    $db = $doubt();
    $eb = $ended();
    // A takes it back, with its old notes
    $var('1234-5678-abcd-0123456789AB');
    $put(['server_id' => $A, 'heir_of' => [$B]] + $marker());
    file_put_contents($notes, $sa);
    $w->src('echo a2 >fa2');
    $a2 = $w->night();
    $da = $doubt();
    same('two servers (round 6, review 5 H3): A, B, A all ok; B says of [its own, A\'s] state: not in doubt; A of [its new, B\'s, its old]: not in doubt; the note after B names both servers, '
        . 'after A all three runs; never «did not end cleanly»; each state carries its server\'s id',
        [['ok', 'ok', 'ok'], [false, false], [false, false, false], [$a1['run'] => $A, $b1['run'] => $B], [$a1['run'] => $A, $b1['run'] => $B, $a2['run'] => $A], false, false, [$A, $B, $A]],
        [[$a1['result'], $b1['result'], $a2['result']], [$db[$b1['state']] ?? null, $db[$a1['state']] ?? null], [$da[$a2['state']] ?? null, $da[$b1['state']] ?? null, $da[$a1['state']] ?? null],
         $eb, $ended(), str_contains($b1['out'], 'did not end cleanly'), str_contains($a2['out'], 'did not end cleanly'),
         array_map(fn ($s) => $w->record('Shares/Fotos', $s)['server_id'] ?? null, [$a1['state'], $b1['state'], $a2['state']])], $b1['out'] . $a2['out'] . $w->log);
    // B again: cut off after a state; someone notes that run for server A (the wrong one); then A without notes (B its heir_of)
    $var('9999-5678-abcd-0123456789AB');
    $put(['server_id' => $B, 'heir_of' => [$A]] + $marker());
    unlink($notes);
    $w->src('echo b2 >fb2');
    $b2 = $w->night('files_let_go() { boom kill; }');
    sleep(3);
    $w->disk('jq -c --arg r ' . shellQuote($b2['run']) . ' --arg s ' . shellQuote($A) . ' \'.runs += [{run: $r, server_id: $s}]\' Test/.uso-ended.json >e && mv -f e Test/.uso-ended.json');
    $var('1234-5678-abcd-0123456789AB');
    $put(['server_id' => $A, 'heir_of' => [$B]] + $marker());
    unlink($notes);
    $w->src('echo a3 >fa3');
    $a3 = $w->night();
    $d3 = $doubt();
    same('two servers: a run of B cut off, noted for A (the wrong server) - opened without notes: ok, that state in doubt, not trusted, «did not end cleanly» said',
        ['ok', true, false, true],
        [$a3['result'], $d3[$b2['state']] ?? null, in_array($b2['run'], (array) ($w->json('session.json')['trusted'] ?? []), true), str_contains($a3['out'], 'did not end cleanly')], $a3['out'] . $w->log);
    $w->gone();
}
