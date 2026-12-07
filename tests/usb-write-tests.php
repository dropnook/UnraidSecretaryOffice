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
        if (trim((string) shell_exec('command -v ' . escapeshellarg($b))) === '') {
            return "no $b";
        }
    }
    return '';
}

final class UsbWrite
{
    public const ID = 'a0000001';
    public string $t;
    public string $dev = '';
    public string $log = '';
    private int $clock;

    /** @param array<string, string> $targets further keys of the target */
    public function __construct(string $name, int $mb = 400, array $targets = [], string $settings = '')
    {
        $this->t = (string) realpath(sys_get_temp_dir()) . "/office-tests-usbwrite-$name-" . getmypid();
        exec('rm -rf ' . escapeshellarg($this->t));
        foreach (['bin', 'data/state', 'data/logs', 'mnt', 'stage', 'by-uuid', 'by-id', 'targets', 'shares', 'boot', 'src/maple', 'ref', 'look'] as $d) {
            mkdir("{$this->t}/$d", 0755, true);
        }
        $q = escapeshellarg("{$this->t}/disk.img");
        exec("truncate -s {$mb}M $q && mkfs.xfs -q -f " . implode(' ', FORMAT_XFS_OPTS) . " $q 2>&1", $o, $rc);
        $this->dev = trim((string) shell_exec("losetup -f --show $q"));
        if ($rc !== 0 || $this->dev === '') {
            throw new RuntimeException('no test disk: ' . implode(' ', $o));
        }
        symlink($this->dev, "{$this->t}/by-uuid/aaaa-0001");
        file_put_contents("{$this->t}/var.ini", "mdState=\"STARTED\"\nfsState=\"Started\"\nregGUID=\"1234-5678-abcd-0123456789AB\"\n");
        $this->disks([]);
        $this->target($targets);
        $this->settings($settings ?: "[share \"Fotos\"]\nmode = kopia\n");
        $this->disk('printf %s ' . escapeshellarg((string) json_encode(['v' => 1, 'id' => self::ID, 'mode' => 'files', 'server_id' => $this->server(), 'server_name' => 'Test', 'folder' => 'Test', 'created' => '2026-12-07T14:02'])) . ' >' . TARGET_MARKER);
        // every writer's arguments, for close(): none is ever given a dated path to write to
        foreach (['cp', 'mv', 'rm', 'rsync', 'touch', 'tee', 'truncate', 'chmod', 'chown', 'setfattr', 'ln'] as $b) {
            $real = trim((string) shell_exec("command -v $b"));
            file_put_contents("{$this->t}/bin/$b", "#!/bin/bash\n{ printf '%s\\x1f' $b \"\$@\"; echo; } >>{$this->t}/argv\nexec $real \"\$@\"\n");
            chmod("{$this->t}/bin/$b", 0755);
        }
        $this->clock = (int) strtotime('2026-11-02 03:00');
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

    /** disks.ini: maple mounted, and these as given (name => fsStatus) */
    public function disks(array $more): void
    {
        $ini = '';
        foreach (['maple' => 'Mounted'] + $more as $n => $st) {
            $type = str_starts_with($n, 'disk') ? 'Data' : 'Cache';
            $ini .= "[\"$n\"]\nname=\"$n\"\ntype=\"$type\"\nstatus=\"DISK_OK\"\nfsStatus=\"$st\"\n";
        }
        file_put_contents("{$this->t}/disks.ini", $ini);
    }

    /** A script in the source's folder of a share */
    public function src(string $script, string $share = 'maple/Fotos'): string
    {
        $d = "{$this->t}/src/$share";
        @mkdir($d, 0755, true);
        return (string) shell_exec('cd ' . escapeshellarg($d) . " && { $script\n} 2>&1");
    }

    /** A script on the disk, mounted in a place of its own for that moment */
    public function disk(string $script): string
    {
        $o = 'noatime,nodev,nosuid,noexec,nosymfollow';
        return (string) shell_exec('unshare -m --propagation private bash -c ' . escapeshellarg("mount -t xfs -o $o {$this->dev} {$this->t}/look && cd {$this->t}/look && { $script\n}; cd /; umount {$this->t}/look") . ' 2>&1');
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
        $e = "T={$this->t} RUN=$run ENGINE_DIR=" . escapeshellarg(OFFICE_DIR . '/backup') . ' SHARES=' . escapeshellarg($shares);
        foreach ($env as $k => $v) {
            $e .= " $k=" . escapeshellarg((string) $v);
        }
        $out = (string) shell_exec("$e timeout -k 5 600 unshare -m --propagation private bash " . escapeshellarg(OFFICE_DIR . '/tests/usb-write-night.sh') . ' </dev/null 2>&1');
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
        return trim($this->disk("$real -aHAXnci --delete --modify-window=-1 --filter='-x trusted.SGI_ACL_*' " . escapeshellarg("{$this->t}/src/$src/") . ' ' . escapeshellarg("Test/$state/") . ' 2>&1'));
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
            exec('losetup -d ' . escapeshellarg($this->dev) . ' 2>/dev/null');
            if (!str_contains((string) shell_exec('losetup -a'), "{$this->t}/")) {
                break;
            }
            usleep(200000);
        }
        check('usb write: its loop device is let go', !str_contains((string) shell_exec('losetup -a'), "{$this->t}/"));
        exec('rm -rf ' . escapeshellarg($this->t));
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
        $list = "U\tShares/x\t\n" . implode('', $lines);
        $js = '';
        foreach ($recs as $r) {
            $list .= "D\tShares/x\t{$r['state']}\nJ\tShares/x\t{$r['state']}\n";
            $js .= json_encode(['f' => "/r/Shares/x/.uso/{$r['state']}.json", 'j' => $r]) . "\n";
        }
        file_put_contents("$tmp/l", $list);
        file_put_contents("$tmp/j", $js . ($o['js'] ?? ''));
        file_put_contents("$tmp/p", $m[1]);
        $k = explode(' ', $keep);
        $a = ['jq', '-nc', '--rawfile', 'list', "$tmp/l", '--slurpfile', 'js', "$tmp/j", '--arg', 'root', '/r', '--argjson', 'ids', json_encode($o['ids'] ?? [$me]), '--arg', 'run', $o['run'] ?? 'now',
              '--argjson', 'd', $k[0], '--argjson', 'w', $k[1], '--argjson', 'm', $k[2], '--argjson', 'confirm', json_encode((object) ($o['confirm'] ?? [])),
              '--argjson', 'unclean', json_encode($o['unclean'] ?? []), '--argjson', 'norecord', json_encode($o['norecord'] ?? false), '-f', "$tmp/p"];
        return json_decode((string) shell_exec(implode(' ', array_map('escapeshellarg', $a)) . ' 2>&1'), true)[0] ?? [];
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
    // a loss nobody confirmed: everything older is frozen, what came after has its own retention
    $s = array_map(fn ($i) => $rec(sprintf('2026-11-%02d_0300', $i), $i), range(1, 30));
    $s[19]['suspect'] = ['why' => ['files']];
    $u = $judge($s);
    $frozen = count(array_filter($u['states'], fn ($x) => $x['frozen']));
    same('usb judge: a loss in night 20 - the 19 before it are frozen and stay whatever the numbers say; the last good one is night 19; the newer ones are thinned among themselves',
        [19, '2026-11-19_0300', 19, ['2026-11-20_0300', '2026-11-21_0300', '2026-11-23_0300']],
        [$frozen, $u['good'], count(array_filter($kept($u), fn ($x) => $x < '2026-11-20')), array_values(array_reverse(array_map(fn ($x) => $x['state'], array_filter($u['states'], fn ($x) => $x['drop']))))]);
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
    exec('rm -rf ' . escapeshellarg($tmp));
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
