<?php
declare(strict_types=1);

/*
 * The Night Watchman calls Unraid's own services by name (agent/desks/watchman-services.php, 2.0.3) — on what a real
 * server showed (tests/fixtures/watchman-services/, Unraid 7.4.0) — and «second time» for all he remembers since then:
 * the same key, the world changed (tests/second-time-tests.php has the rule).
 */

/**
 * A server of these tests in $tmp: $state's `ss` and processes (links in a stand-in /proc), Unraid's settings as given.
 * $more: rows added to `ss`; $procs: pid => [program, namespace] added. Returns watchmanPaths() as far as he needs it here.
 */
function watchServicesServer(string $tmp, string $state, array $set = [], string $more = '', array $procs = []): array
{
    $fix = __DIR__ . '/fixtures/watchman-services';
    $set += ['nfs' => 'no', 'smb' => 'yes', 'wsd' => 'yes', 'ssh' => 'yes', 'sshport' => '22', 'telnet' => 'no', 'ftp' => false, 'vm' => 'enable', 'rpc' => $state === 'nfs',
             'port' => '80', 'share_cfg' => true];
    hardeningRm("$tmp/proc");
    @mkdir("$tmp/proc", 0700, true);
    $put = function (int $pid, string $exe, string $ns) use ($tmp): void {
        @mkdir("$tmp/proc/$pid/ns", 0700, true);
        @symlink($exe, "$tmp/proc/$pid/exe");
        @symlink($ns, "$tmp/proc/$pid/ns/mnt");
    };
    foreach (file("$fix/$state-proc.txt", FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        if (preg_match('/^init (\S+)$/D', $line, $m)) {
            $put(1, '/sbin/init', $m[1]);
        } elseif (preg_match('/ (\d+) (\/\S+) (mnt:\S+) ppid=\d+$/D', $line, $m)) {
            $put((int) $m[1], $m[2], $m[3]);
        }
    }
    foreach ($procs as $pid => [$exe, $ns]) {
        $put($pid, $exe, $ns);
    }
    file_put_contents("$tmp/ss.txt", file_get_contents("$fix/$state-ss.txt") . $more);
    file_put_contents("$tmp/ss", "#!/bin/sh\ncat " . escapeshellarg("$tmp/ss.txt") . "\n");
    file_put_contents("$tmp/rpcinfo", "#!/bin/sh\n" . ($set['rpc'] ? 'cat ' . escapeshellarg("$fix/nfs-rpcinfo.txt") : "echo 'rpcinfo: can'\\''t contact rpcbind' >&2; exit 1") . "\n");
    chmod("$tmp/ss", 0755);
    chmod("$tmp/rpcinfo", 0755);
    @unlink("$tmp/share.cfg");
    if ($set['share_cfg']) {
        file_put_contents("$tmp/share.cfg", "shareSMBEnabled=\"{$set['smb']}\"\nshareNFSEnabled=\"{$set['nfs']}\"\n");
    }
    file_put_contents("$tmp/ident.cfg", "USE_WSD=\"{$set['wsd']}\"\nPORT=\"80\"\nPORTSSL=\"443\"\nUSE_TELNET=\"{$set['telnet']}\"\nPORTTELNET=\"23\"\nUSE_SSH=\"{$set['ssh']}\"\nPORTSSH=\"{$set['sshport']}\"\n");
    file_put_contents("$tmp/domain.cfg", "SERVICE=\"{$set['vm']}\"\n");
    file_put_contents("$tmp/nginx.ini", "NGINX_PORT=\"{$set['port']}\"\nNGINX_PORTSSL=\"443\"\n");
    file_put_contents("$tmp/inetd.conf", ($set['ftp'] ? '' : '#') . "ftp     stream  tcp     nowait  root    /usr/sbin/tcpd  vsftpd\n#telnet	stream  tcp     nowait  root    /usr/sbin/tcpd	in.telnetd\n");
    file_put_contents("$tmp/range", "32768\t60999\n");
    @unlink("$tmp/portlist");
    if ($state === 'nfs') {
        copy("$fix/nfs-portlist.txt", "$tmp/portlist");
    }
    return ['ss' => "$tmp/ss", 'proc' => "$tmp/proc", 'port_range' => "$tmp/range", 'ident' => "$tmp/ident.cfg", 'inetd' => "$tmp/inetd.conf", 'svc_share_cfg' => "$tmp/share.cfg",
            'svc_domain_cfg' => "$tmp/domain.cfg", 'nginx_ini' => "$tmp/nginx.ini", 'nfsd_ports' => ["$tmp/portlist"], 'rpcinfo' => "$tmp/rpcinfo", 'vm_addrs' => ['192.168.122.1']];
}

/** What 2.0.2 makes of the same `ss` (its loop over the listeners, as it was): new keys told, the rest refreshed */
function watchServicesAs202(array &$known, string $ss, array &$book, int $now): array
{
    $new = [];
    foreach (watchmanListenParse($ss, 32768) as $key => $x) {
        if (isset($known['listen'][$key])) {
            $known['listen'][$key] = $now;
        } elseif (watchmanSet($book, 'listen_new', "listen_new:$key", $now, $x + ['key' => (string) $key]) !== null) {
            $new[] = $key;
        }
    }
    return $new;
}

/** The look: a name only when switch, program (in the server's namespace) and port agree */
function testWatchmanServices(): void
{
    $tmp = sys_get_temp_dir() . '/office-tests-svc-' . getmypid();
    $look = function (string $state, array $set = [], string $more = '', array $procs = []) use ($tmp): array {
        return watchmanHostListen(watchServicesServer($tmp, $state, $set, $more, $procs)) ?? [];
    };
    $short = fn (array $l): array => [array_map(fn ($x) => $x['ports'], $l['svc']), array_map(fn ($x) => ($x['like'] ?? '') . ($x['sure'] ?? ''), $l['listen'])];
    same('services: a server as it stands — SMB with WSD, SSH, the web UI, the VMs\' network; only the container\'s program is left',
        [['smb' => [139, 445, 3702, 5355], 'ssh' => [22], 'vmnet' => [53], 'web' => [80]], ['tcp:9100' => '']], $short($look('base')));

    // NFS on: every one of its ports, the kernel's on IPv6 too (`rpcinfo -p` doesn't name that one)
    $rpc = (string) file_get_contents(__DIR__ . '/fixtures/watchman-services/nfs-rpcinfo.txt');
    same('services: the lock manager\'s ports from rpcinfo, IPv4 and IPv6, TCP only', [34493, 43223], watchmanSvcLockdParse($rpc));
    same('services: … never one an ordinary user registered', [], watchmanSvcLockdParse(str_replace('superuser', '1000', $rpc)));
    $l = $look('nfs', ['nfs' => 'yes']);
    same('services: NFS is one service: 2049, the lock manager, rpcbind, mountd, statd',
        [2049, ['lockd', 'nfsd', 'rpc.mountd', 'rpc.statd', 'rpcbind'], ['?:*', 'rpc.mountd:*', 'rpc.statd:*', 'tcp:111', 'tcp:2049'], ['tcp:9100' => '']],
        [$l['svc']['nfs']['port'], $l['svc']['nfs']['progs'], $l['svc']['nfs']['keys'], $short($l)[1]]);
    same('services: … and 13 ports of it', [111, 2049, 34493, 39365, 39791, 43223, 47323, 47451, 49789, 54519, 56765, 59807], $l['svc']['nfs']['ports']);
    $stray = $look('nfs', ['nfs' => 'yes'], "LISTEN 0 64 0.0.0.0:41111 0.0.0.0:*\n");
    same('services: another kernel port beside it is no NFS — a line of its own', ['?:*' => 'nfsno', 'tcp:9100' => ''], $short($stray)[1]);
    same('services: rpcbind doesn\'t answer — the kernel\'s port can\'t be told', 'nfsmaybe', $short($look('nfs', ['nfs' => 'yes', 'rpc' => false]))[1]['?:*'] ?? null);
    $off = $look('off');
    same('services: NFS off again — rpcbind and statd stay, no «NFS»', [false, ['rpc.statd:*' => 'nfsleft', 'tcp:111' => 'nfsleft', 'tcp:9100' => '']], [isset($off['svc']['nfs']), $short($off)[1]]);
    same('services: statd of a server that mounts others\' NFS shares, NFS switched on but not running — no «NFS»',
        [false, 'nfsmaybe'], [isset(($x = $look('off', ['nfs' => 'yes']))['svc']['nfs']), $short($x)[1]['rpc.statd:*'] ?? null]);

    same('services: FTP and Telnet, both inetd', [[21], [23], ['tcp:9100']],
        [$look('ftp', ['ftp' => true])['svc']['ftp']['ports'] ?? null, ($t = $look('telnet', ['telnet' => 'yes']))['svc']['telnet']['ports'] ?? null, array_keys($t['listen'])]);
    same('services: … with the switch off no name', ['tcp:21' => 'ftpleft', 'tcp:9100' => ''], $short($look('ftp'))[1]);

    // what only looks like one
    $fake = "LISTEN 0 50 192.168.1.9:445 0.0.0.0:* users:((\"smbd\",pid=9001,fd=30))\n";
    $x = $look('base', ['smb' => 'yes'], $fake, [9001 => ['/usr/sbin/smbd', 'mnt:[4026539999]']]);
    same('services: a container on the host\'s network with an /usr/sbin/smbd of its own is never «Unraid\'s SMB»', ['smbno', [139, 445, 3702, 5355], false],
        [$short($x)[1]['tcp:445'] ?? null, $x['svc']['smb']['ports'], in_array('192.168.1.9', $x['svc']['smb']['addr'], true)]);
    $x = $look('base', [], "LISTEN 0 50 192.168.1.9:445 0.0.0.0:* users:((\"smbd\",pid=9001,fd=30))\n", [9001 => ['/tmp/usr/sbin/smbd', 'mnt:[4026531832]']]);
    same('services: … nor a program of that name from another folder', 'smbno', $short($x)[1]['tcp:445'] ?? null);
    $x = $look('base', [], "LISTEN 0 50 192.168.1.9:445 0.0.0.0:* users:((\"smbd\",pid=9001,fd=30))\n");
    same('services: its process gone meanwhile — can\'t be told now', 'smbmaybe', $short($x)[1]['tcp:445'] ?? null);
    $x = $look('base', [], "LISTEN 0 50 0.0.0.0:2049 0.0.0.0:* users:((\"nc\",pid=9002,fd=3))\n", [9002 => ['/usr/bin/nc', 'mnt:[4026531832]']]);
    same('services: another program at a port of a service that is off — as ever, no grace', '', $short($x)[1]['tcp:2049'] ?? null);
    $x = $look('base', [], "LISTEN 0 50 0.0.0.0:2049 0.0.0.0:*\n");
    same('services: a kernel port 2049 with NFS off — as ever', '', $short($x)[1]['tcp:2049'] ?? null);
    $x = $look('base', [], "LISTEN 0 32 192.168.1.20:53 0.0.0.0:* users:((\"dnsmasq\",pid=9003,fd=3))\n", [9003 => ['/usr/sbin/dnsmasq', 'mnt:[4026531832]']]);
    same('services: dnsmasq on the LAN\'s address is not the VMs\' network', ['', [53], ['192.168.122.1']], [$short($x)[1]['tcp:53'] ?? null, $x['svc']['vmnet']['ports'], $x['svc']['vmnet']['addr']]);
    same('services: share.cfg can\'t be read — «maybe», never a name, never «off»', ['tcp:139' => 'smbmaybe', 'tcp:3702' => 'smbmaybe', 'tcp:445' => 'smbmaybe', 'tcp:5355' => 'smbmaybe', 'tcp:9100' => ''],
        $short($look('base', ['share_cfg' => false]))[1]);
    same('services: SMB «ads» is on, WSD off leaves wsdd2 its own', [[139, 445], 'smbleft'],
        [($x = $look('base', ['smb' => 'ads', 'wsd' => 'no']))['svc']['smb']['ports'], $short($x)[1]['tcp:3702'] ?? null]);
    same('services: the night shift looks at the same settings (the flash, RAM) — the same names as by day', [], array_values(array_diff(array_keys(watchmanSvcPaths() + ['ident' => 1, 'inetd' => 1]),
        array_keys(watchmanNightPaths()))));
    same('services: without the places (an older set of paths) as before', null, watchmanHostListen(array_diff_key(watchServicesServer($tmp, 'base'), ['svc_share_cfg' => 1]))['svc']);
    hardeningRm($tmp);
}

/** One service, one entry: new, growing, noted, taken back — what stays when it is switched off, what only pretends */
function testWatchmanServicesBook(): void
{
    $tmp = sys_get_temp_dir() . '/office-tests-svcbook-' . getmypid();
    $now = 1766500000;
    $prev = null;
    $known = null;
    $book = [];
    $seen = null;
    // a round over this server: what is new, by key
    $round = function (string $state, array $set = [], string $more = '', array $procs = []) use ($tmp, &$known, &$book, &$prev, &$seen, &$now): array {
        $paths = watchServicesServer($tmp, $state, $set, $more, $procs);
        $l = watchmanHostListen($paths);
        $seen = ['boot' => 'b1', 'logs' => null, 'users' => null, 'procs' => null, 'doors' => array_intersect_key(watchmanHostDoors($paths) ?? [], ['ssh' => 1])] + (array) $l;
        $had = array_column($book, 'id');
        watchmanHostCompare($known, $seen, $prev, [], $book, $now += 300);
        $prev = $seen;
        return array_map(fn ($e) => $e['key'] . (watchmanOpen($e) ? '' : ' noted'), array_values(array_filter($book, fn ($e) => !in_array($e['id'], $had, true))));
    };
    $open = function () use (&$book): array { return array_column(array_values(array_filter($book, 'watchmanOpen')), 'key'); };

    same('svc book: his first look — all of it normal', [[], ['svc:smb', 'svc:ssh', 'svc:vmnet', 'svc:web', 'tcp:139']],
        [$round('base'), array_slice(array_keys((function (array $l): array { ksort($l); return $l; })($known['listen'])), 0, 5)]);
    same('svc book: NFS on — one entry', ['listen_new:svc:nfs'], $round('nfs', ['nfs' => 'yes']));
    $e = $book[0];
    same('svc book: … in words', ['listen_svc', 'NFS (Unraid\'s shares) now accepts connections', 'NFS (Unraids Freigaben) nimmt neu Verbindungen an'],
        [watchmanEntryVariant($e), officeNotifyText('watchman', watchmanEntryKey($e), watchmanText($e, 'en'), 'en'), officeNotifyText('watchman', watchmanEntryKey($e), watchmanText($e, 'de'), 'de')]);
    same('svc book: … the next round nothing', [[], ['listen_new:svc:nfs']], [$round('nfs', ['nfs' => 'yes']), $open()]);
    same('svc book: NFS off before you answered — what it leaves running is no news either', [], [...$round('off'), ...$round('off')]);
    $round('nfs', ['nfs' => 'yes']);

    // 2.0.2 on this baseline: its open entry stays (one it can read), nothing told anew
    $k202 = $known;
    $b202 = $book;
    same('svc book: back on 2.0.2 with it open — nothing new, the entry stays, in its words', [[], ['listen_new:svc:nfs'], ['NFS', 2049]],
        [watchServicesAs202($k202, (string) file_get_contents("$tmp/ss.txt"), $b202, $now), array_column(array_filter($b202, 'watchmanOpen'), 'key'), [$book[0]['p']['prog'], $book[0]['p']['port']]]);
    $k202['listen']['svc:nfs'] = $now;          // … its «All right, remember this» (2.0.2 keeps the entry's key)
    $b202[0]['noted'] = $now;
    [$k0, $b0] = [$known, $book];
    [$known, $book] = [$k202, $b202];
    same('svc book: … answered there, and up again: known', [], $round('nfs', ['nfs' => 'yes']));
    [$known, $book] = [$k0, $b0];

    $b = ['host' => $known];
    watchmanAdopt($b, $book[0], ['host' => $seen], $now);
    $known = $b['host'];
    $book = [];
    same('svc book: noted — known, off and on again too', [], [...$round('nfs', ['nfs' => 'yes']), ...$round('off'), ...$round('off'), ...$round('nfs', ['nfs' => 'yes'])]);
    // «NFS is all right» is no word about another kernel service on a changing port (up to 2.0.2 it was: «? on port *»)
    $stray = "LISTEN 0 64 0.0.0.0:41111 0.0.0.0:*\n";
    same('svc book: another kernel port, rpcbind says it isn\'t NFS\'s — told at once', ['listen_new:?:*'], $round('nfs', ['nfs' => 'yes'], $stray));
    $book = [];
    $round('nfs', ['nfs' => 'yes']);
    same('svc book: rpcbind silent for long — nothing told (he can\'t tell them apart then)', [], [...$round('nfs', ['nfs' => 'yes', 'rpc' => false]), ...$round('nfs', ['nfs' => 'yes', 'rpc' => false])]);
    same('svc book: share.cfg unreadable for long — nothing told', [], [...$round('nfs', ['nfs' => 'yes', 'share_cfg' => false]), ...$round('nfs', ['nfs' => 'yes', 'share_cfg' => false])]);
    $k202 = $known;
    $b202 = [];
    same('svc book: noted, then back on 2.0.2 — nothing told', [], watchServicesAs202($k202, (string) file_get_contents("$tmp/ss.txt"), $b202, $now));
    $b = ['host' => $known];
    watchmanUnadopt($b, 'listen_new', ['svc' => 'nfs', 'key' => 'svc:nfs']);
    $known = $b['host'];
    same('svc book: taken back — the next round tells it', ['listen_new:svc:nfs'], $round('nfs', ['nfs' => 'yes']));

    // the others
    $book = [];
    same('svc book: Telnet and FTP each its entry', [['listen_new:svc:telnet'], ['listen_new:svc:ftp']], [$round('telnet', ['telnet' => 'yes']), $round('ftp', ['ftp' => true])]);
    same('svc book: a part of SMB coming later (WSD switched on) — no news', [], (function () use ($round, &$known): array {
        unset($known['listen']['tcp:3702'], $known['listen']['tcp:5355'], $known['listen_by']['tcp:3702'], $known['listen_by']['tcp:5355']);
        return $round('base');
    })());

    // SSH is told as a way in, never twice; the VMs' network quietly
    [$known, $book, $prev] = [null, [], null];
    $noSsh = fn (string $s): string => (string) preg_replace('/^.*(?:"sshd"|"dnsmasq").*\n/m', '', $s);
    $paths = watchServicesServer($tmp, 'base', ['ssh' => 'no', 'vm' => 'disable']);
    file_put_contents("$tmp/ss.txt", $noSsh((string) file_get_contents("$tmp/ss.txt")));
    $seen = ['boot' => 'b1', 'logs' => null, 'users' => null, 'procs' => null, 'doors' => watchmanHostDoors($paths)] + (array) watchmanHostListen($paths);
    watchmanHostCompare($known, $seen, null, [], $book, $now);
    $prev = $seen;
    $new = $round('base');
    same('svc book: SSH switched on — one entry, the way in; the VMs\' network a quiet line', ['door_new:ssh', 'listen_new:svc:vmnet noted'], $new);
    same('svc book: … in words', ['listen_vmnet', 'Unraids VM-Netz ist an', 'vmnet'], [watchmanEntryVariant($book[1]), officeNotifyText('watchman', watchmanEntryKey($book[1]), [], 'de'), $book[1]['by']]);
    same('svc book: … the next round nothing', [], $round('base'));
    $b = ['host' => $known];
    watchmanAdopt($b, $book[0], ['host' => $seen], $now);
    $known = $b['host'];
    same('svc book: … the way in noted, its port with it', [true, false], [isset($known['listen']['svc:ssh']) || $round('base') === [] && isset($known['listen']['svc:ssh']), isset($known['listen_by']['tcp:22'])]);

    // what pretends: a container's own smbd while Unraid's SMB is off — one round's grace, then by program and port as before
    [$known, $book, $prev] = [null, [], null];
    $smbOff = fn (): array => watchServicesServer($tmp, 'base', ['smb' => 'no']);
    $strip = fn (): int|false => file_put_contents("$tmp/ss.txt", (string) preg_replace('/^.*(?:"smbd"|"wsdd2").*\n/m', '', (string) file_get_contents("$tmp/ss.txt")));
    $paths = $smbOff();
    $strip();
    $at = function (array $paths) use (&$known, &$prev, &$book, &$now): array {
        $seen = ['boot' => 'b1', 'logs' => null, 'users' => null, 'procs' => null, 'doors' => null] + (array) watchmanHostListen($paths);
        $r = watchmanHostCompare($known, $seen, $prev, [], $book, $now += 300);
        $prev = $seen;
        return $r;
    };
    $at($paths);
    file_put_contents("$tmp/ss.txt", "LISTEN 0 50 0.0.0.0:445 0.0.0.0:* users:((\"smbd\",pid=9001,fd=30))\n", FILE_APPEND);
    @mkdir("$tmp/proc/9001/ns", 0700, true);
    symlink('/usr/sbin/smbd', "$tmp/proc/9001/exe");
    symlink('mnt:[4026539999]', "$tmp/proc/9001/ns/mnt");
    same('svc book: a container\'s own smbd (Unraid\'s SMB is off, or on) — told at once as «smbd … 445», never «SMB (Unraid\'s shares)»', [['listen_new'], 'smbd now listens on port 445'],
        [$at($paths), officeNotifyText('watchman', watchmanEntryKey(end($book)), watchmanText(end($book), 'en'), 'en')]);
    hardeningRm($tmp);
}

/** From 2.0.2: what it knows and what is open there — nothing told anew, one entry in the end */
function testWatchmanServicesUpdate(): void
{
    $tmp = sys_get_temp_dir() . '/office-tests-svcup-' . getmypid();
    $now = 1766500000;
    $paths = watchServicesServer($tmp, 'nfs', ['nfs' => 'yes']);
    $ss = (string) file_get_contents("$tmp/ss.txt");
    $raw = watchmanListenParse($ss, 32768);
    $door = watchmanHostDoors($paths);
    $look = ['boot' => 'b1', 'logs' => null, 'users' => null, 'procs' => null, 'doors' => $door] + (array) watchmanHostListen($paths);
    $old = fn (array $without = []): array => ['listen' => array_map(fn () => $now - 300, array_diff_key($raw, array_flip($without))), 'doors' => $door];
    $go = function (array $known, array $book = []) use ($look, $raw, $now): array {
        $r = watchmanHostCompare($known, $look, ['listen' => $raw], [], $book, $now);
        return [$r, array_column(array_values(array_filter($book, 'watchmanOpen')), 'key'), $known, $book];
    };
    [$r, $open, $known] = $go($old());
    same('svc update: a server with NFS, SMB, SSH, the web UI and VMs — nothing new', [[], []], [$r, $open]);
    same('svc update: … all of them known, what you had answered (each port) stays yours', [['svc:nfs', 'svc:smb', 'svc:ssh', 'svc:vmnet', 'svc:web'], []],
        [(function (array $k): array { sort($k); return $k; })(array_values(array_filter(array_keys($known['listen']), fn ($k) => str_starts_with($k, 'svc:')))), $known['listen_by']]);

    // the five entries of 2.0.2 still open, one of them told: one entry, told, the others done
    $five = ['?:*', 'rpc.mountd:*', 'rpc.statd:*', 'tcp:111', 'tcp:2049'];
    $book = [];
    foreach ($five as $i => $k) {
        $book[] = ['told' => $i === 2 ? $now - 60 : null] + watchmanEntry('listen_new', "listen_new:$k", $now - 100 - $i, $raw[$k] + ['key' => $k]);
    }
    [$r, $open, $known, $after] = $go($old($five), $book);
    same('svc update: 2.0.2\'s five open entries become the service\'s one — told already, first seen as the first of them',
        [[], ['listen_new:svc:nfs'], $now - 60, $now - 104, 5, array_fill(0, 4, 'svc')],
        [$r, $open, $after[0]['told'], $after[0]['time'], count($after), array_column(array_slice($after, 1), 'by')]);
    // … some answered: its main port (it is known, the rest done), or only a helper (one entry stays)
    same('svc update: 2049 answered, the others open — NFS is known, nothing open', [[], []], array_slice($go($old(array_diff($five, ['tcp:2049'])), array_slice($book, 0, 4)), 0, 2));
    same('svc update: only rpcbind answered — one entry', [[], ['listen_new:svc:nfs']], array_slice($go($old(array_diff($five, ['tcp:111'])), array_values(array_diff_key($book, [3 => 1]))), 0, 2));
    // open from a night shift that began from the flash: entries without their words
    $stubs = array_map(fn ($e) => ['p' => []] + $e, $book);
    same('svc update: … without their words too (a night from the flash)', ['listen_new:svc:nfs'], $go($old($five), $stubs)[1]);
    // SSH open twice in 2.0.2 (the way in and its port): the port's entry ends, the way in stays
    $known = $old(['tcp:22']);
    $known['doors']['ssh']['on'] = false;
    $two = [watchmanEntry('door_new', 'door_new:ssh', $now - 60, ['key' => 'ssh', 'door' => 'ssh', 'name' => 'SSH', 'port' => 22]), watchmanEntry('listen_new', 'listen_new:tcp:22', $now - 60, ['key' => 'tcp:22'])];
    same('svc update: SSH open twice — the way in stays', [[], ['door_new:ssh']], array_slice($go($known, $two), 0, 2));
    // the same as a serious incident stays open
    $again = $book;
    $again[4]['again'] = 'w0000000001';
    $r = $go($old($five), $again);
    same('svc update: one marked «the same as a serious incident» — the one entry carries it on', 'w0000000001', $r[3][0]['again'] ?? null);

    // your exceptions and answers of before: by the port's key, by the program
    $nfs = watchmanEntry('listen_new', 'listen_new:svc:nfs', $now, watchmanSvcParams('nfs', $look['svc']['nfs']));
    $smb = watchmanEntry('listen_new', 'listen_new:svc:smb', $now, watchmanSvcParams('smb', $look['svc']['smb']));
    $cov = fn (array $on, array $e): bool => watchmanRuleCovers(['kinds' => ['listen_new'], 'on' => $on], $e);
    same('svc rules: «Port 2049 may be open» holds for NFS, «smbd …» for SMB — a helper\'s never', [true, false, true, false, false, true],
        [$cov(['key' => 'listen_new:tcp:2049'], $nfs), $cov(['key' => 'listen_new:tcp:111'], $nfs), $cov(['prog' => 'smbd'], $smb), $cov(['prog' => 'wsdd2'], $smb),
         $cov(['prog' => 'rpcbind'], $nfs), $cov(['key' => 'listen_new:svc:nfs'], $nfs)]);
    same('svc rules: a service offers itself, never «this program on any port»', ['key'], array_column(watchmanRuleOffers($nfs, [$nfs]), 'type'));
    $bk = [$nfs];
    $b = ['host' => ['listen' => [], 'doors' => []]];
    same('svc rules: an answer to its port of before is one to NFS', [true, 'known', true],
        [watchmanKnownMeet($bk, 0, $b, ['host' => $look], [['id' => 'k0000000001', 'kind' => 'listen_new', 'key' => 'listen_new:tcp:2049', 'sig' => '', 'at' => 5]], $now), $bk[0]['by'],
         isset($b['host']['listen']['svc:nfs'], $b['host']['listen']['tcp:2049'])]);
    hardeningRm($tmp);
}

/** Whole rounds: NFS switched on by day is one mail; the array stopped and a reboot with it (the night shift) tell nothing */
function testWatchmanServicesRound(): void
{
    $now = strtotime('2026-12-20 12:00:00');
    $tmp = sys_get_temp_dir() . '/office-tests-svcround-' . getmypid();
    $src = "$tmp/src";
    [$day, $night, $ram, $flash, $lock] = ["$tmp/data/watchman", "$tmp/run/nightshift", "$tmp/run/watchman-mirror.json", "$tmp/flash/watchman-mirror.json", "$tmp/run/nightshift.lock"];
    foreach (["$src/plugins", "$src/extra", "$src/ssh/root", "$tmp/flash", "$tmp/run"] as $d) {
        @mkdir($d, 0700, true);
    }
    foreach (['syslog' => '', 'go' => "#!/bin/bash\n", 'passwd' => "root:x:0:0::/root:/bin/bash\n", 'shadow' => 'root:$6$aa$bb:20000:0:99999:7:::' . "\n", 'sec_nfs.ini' => '',
              'sec.ini' => "[\"appdata\"]\nexport=\"e\"\nsecurity=\"private\"\n", 'share.cfg' => "shareSMBEnabled=\"yes\"\n"] as $f => $text) {
        file_put_contents("$src/$f", $text);
    }
    $boot = 'aaaaaaaa-0000-4000-8000-000000000001';
    file_put_contents("$tmp/boot_id", "$boot\n");
    $base = ['syslog' => "$src/syslog", 'plugins' => "$src/plugins", 'go' => "$src/go", 'extra' => "$src/extra", 'passwd' => "$src/passwd", 'shadow' => "$src/shadow", 'ssh' => "$src/ssh",
             'sec' => "$src/sec.ini", 'sec_nfs' => "$src/sec_nfs.ini", 'share_cfg' => "$src/share.cfg", 'etc_passwd' => "$src/passwd", 'boot_id' => "$tmp/boot_id"];
    $notified = "$tmp/notified";
    file_put_contents("$tmp/notify", "#!/bin/bash\n{ printf '%s|' \"\$@\"; echo '#'; } >> " . escapeshellarg($notified) . "\n");
    chmod("$tmp/notify", 0755);
    $envBefore = getenv('OFFICE_NOTIFY_BIN');
    putenv("OFFICE_NOTIFY_BIN=$tmp/notify");
    $calls = fn (): array => array_values(array_filter(explode("|#\n", (string) @file_get_contents($notified))));
    $docker = fn (): array => [];
    $round = fn (string $state, array $set, int $t): array => watchmanRound(watchServicesServer("$tmp/svc", $state, $set) + $base, $day, 1000, $t, $docker, true, "$tmp/acks.json");
    $openKeys = fn (string $dir): array => array_column(array_values(array_filter(watchmanLoad($dir)['book'], 'watchmanOpen')), 'key');
    @mkdir("$tmp/svc", 0700, true);

    $round('base', [], $now);
    $r = $round('nfs', ['nfs' => 'yes'], $now + 300);
    $lang = officeNotifyLang();
    same('svc round: NFS switched on — one entry, one notification', [['listen_new'], ['listen_new:svc:nfs'], 1], [$r['added'], $openKeys($day), count($calls())]);
    check('svc round: … by its name, with where Unraid switches it off', str_contains($calls()[0] ?? '', officeNotifyText('watchman', 'svc.nfs', [], $lang))
        && str_contains($calls()[0] ?? '', officeNotifyText('watchman', 'svc_where.nfs', [], $lang)), $calls()[0] ?? '');
    $page = watchmanPageState($day, $now + 301, false);
    same('svc round: the page has it by name; what he keeps an eye on lists the known services', ['listen_svc', 'nfs', ['smb', 'ssh', 'vmnet', 'web']],
        [$page['book'][0]['v'], $page['book'][0]['p']['svc'] ?? null, array_column($page['watch']['host']['services'], 'svc')]);
    watchmanAck($page['book'][0]['id'], $day, $now + 400, false);
    same('svc round: noted — known', [[], []], [$round('nfs', ['nfs' => 'yes'], $now + 600)['added'], $openKeys($day)]);
    $undo = watchmanAckUndo($page['book'][0]['id'], $day, $now + 610, false);
    same('svc round: undone at once — open again, nothing told twice', [true, [], ['listen_new:svc:nfs'], 1],
        [$undo['ok'] ?? null, $round('nfs', ['nfs' => 'yes'], $now + 900)['added'], $openKeys($day), count($calls())]);

    // the array stops: the night shift with its own paths — SMB and NFS gone, back, half there; from RAM, then from the flash
    $nightBase = array_diff_key($base, array_flip(['sec', 'sec_nfs', 'share_cfg']));
    $atNight = fn (string $state, array $set, int $t, string $bid) => watchmanNightRound(watchServicesServer("$tmp/svc", $state, $set) + $nightBase, $night, $t, true, $docker, $ram, $flash, $bid);
    watchmanMirrorWrite($day, $ram, $flash, $now + 900, $boot);
    $a = $atNight('off', ['nfs' => 'yes'], $now + 1200, $boot)['added'] ?? null;
    $b = $atNight('nfs', ['nfs' => 'yes'], $now + 1500, $boot)['added'] ?? null;
    $c = $atNight('nfs', ['nfs' => 'yes', 'share_cfg' => false], $now + 1800, $boot)['added'] ?? null;
    same('svc night: the array stopped, NFS still to answer — nothing new, whatever can be read', [[], [], [], 1], [$a, $b, $c, count($calls())]);
    watchmanNightHandover($day, $night, $now + 1900, $lock);
    same('svc night: … handed over: still the one entry', [[], ['listen_new:svc:nfs']], [$round('nfs', ['nfs' => 'yes'], $now + 2100)['added'], $openKeys($day)]);
    watchmanAck('*', $day, $now + 2200, false);
    @unlink($flash);
    watchmanMirrorWrite($day, $ram, $flash, $now + 2200, $boot);
    $boot2 = 'aaaaaaaa-0000-4000-8000-000000000002';
    file_put_contents("$tmp/boot_id", "$boot2\n");
    $a = $atNight('base', ['nfs' => 'yes'], $now + 4000, $boot2);
    $b = $atNight('nfs', ['nfs' => 'yes', 'share_cfg' => false], $now + 4300, $boot2);
    $c = $atNight('nfs', ['nfs' => 'yes'], $now + 4600, $boot2);
    same('svc night: a reboot, from the flash — nothing', ['flash', [], [], [], []], [$a['begun']['from'] ?? null, array_values(array_diff($a['added'] ?? ['?'], ['flash_password'])), $b['added'] ?? null,
        $c['added'] ?? null, array_values(array_filter($openKeys($night), fn ($k) => str_starts_with($k, 'listen_new')))]);
    putenv($envBefore === false ? 'OFFICE_NOTIFY_BIN' : "OFFICE_NOTIFY_BIN=$envBefore");
    foreach ([$day, $night] as $dir) {
        @unlink(watchmanLockFile($dir, 'book'));
        @unlink(watchmanLockFile($dir, 'round'));
    }
    hardeningRm($tmp);
}

/** «Private» over NFS with a rule for everyone; a tunnel only set up */
function testWatchmanOpenRule(): void
{
    same('nfs rule: * with and without rights, among others, every address written out; a net or a host is none', [2, 1, 1, 2, 2, 0, 0, 0],
        array_map('watchmanNfsRule', ['*(rw,sec=sys,insecure,anongid=100)', '*', '*(ro)', '192.168.1.0/24(rw) *(sec=sys,rw)', '0.0.0.0/0(rw)', '192.168.1.0/24(rw)', '*.lan(rw)', '']));
    $tmp = sys_get_temp_dir() . '/office-tests-openrule-' . getmypid();
    @mkdir($tmp, 0700, true);
    file_put_contents("$tmp/sec.ini", implode('', array_map(fn ($s) => "[\"$s\"]\nexport=\"-\"\nsecurity=\"public\"\n", ['Fotos', 'Musik', 'Video'])));
    file_put_contents("$tmp/share.cfg", "shareSMBEnabled=\"yes\"\nshareNFSEnabled=\"yes\"\n");
    $look = function (array $nfs) use ($tmp): array {
        file_put_contents("$tmp/sec_nfs.ini", implode('', array_map(fn ($s, $x) => "[\"$s\"]\nexport=\"e\"\nsecurity=\"{$x[0]}\"\nhostList=\"{$x[1]}\"\n", array_keys($nfs), $nfs)));
        return watchmanShares(['sec' => "$tmp/sec.ini", 'sec_nfs' => "$tmp/sec_nfs.ini", 'share_cfg' => "$tmp/share.cfg"]) ?? [];
    };
    $star = $look(['Fotos' => ['private', '*(rw)'], 'Musik' => ['private', '192.168.1.0/24(rw)'], 'Video' => ['public', '']]);
    same('nfs rule: open like «Public»; «Public» itself has no rule', [[2, 2], [0, 0], [2, 0]], array_map(fn ($s) => [$star[$s]['nfs'], $star[$s]['nfs_rule']], ['Fotos', 'Musik', 'Video']));
    // from 2.0.2: Fotos was «closed» there — learned, not told
    $known = ['Fotos' => ['smb' => 0, 'nfs' => 0, 'seen' => 1], 'Musik' => ['smb' => 0, 'nfs' => 0, 'seen' => 1], 'Video' => ['smb' => 0, 'nfs' => 2, 'seen' => 1]];
    $book = [];
    same('nfs rule: there before the update — nothing told', [[], []], [watchmanSharesCompare($known, $star, $book, 100), $book]);
    $k202 = $known;
    $k202['Fotos']['nfs'] = 0;              // 2.0.2 takes it for closed and keeps that
    same('nfs rule: back on 2.0.2 and up again — nothing told', [], watchmanSharesCompare($k202, $star, $book, 200));
    $now = $look(['Fotos' => ['private', '*(rw)'], 'Musik' => ['private', '*(ro)'], 'Video' => ['public', '']]);
    same('nfs rule: a * coming in is told', [['share_public'], 'share_rule', 'Musik is «Private» over NFS, but its rule lets everyone in'],
        [watchmanSharesCompare($known, $now, $book, 300), watchmanEntryVariant($book[0]), officeNotifyText('watchman', watchmanEntryKey($book[0]), watchmanText($book[0], 'en'), 'en', 'en')]);
    $b = ['shares' => $known];
    watchmanAdopt($b, $book[0], ['shares' => $now], 400);
    $known = $b['shares'];
    $book = [];
    same('nfs rule: noted; second time — taken out and in again it is told again, writing too', [[], [], ['share_public'], 'public'],
        [watchmanSharesCompare($known, $now, $book, 500), watchmanSharesCompare($known, $star, $book, 600),
         watchmanSharesCompare($known, $look(['Musik' => ['private', '*(rw)']]) + $now, $book, 700), $book[0]['p']['level'] ?? null]);

    // the tip: its own, the «Public» one as it was (its «I know, thanks» holds)
    $tips = fn (array $shares, array $meant = []): array => array_column(watchmanPosture([], ['shares' => $shares], [], $meant), null, 'id');
    $was = $tips(['Video' => ['smb' => 0, 'nfs' => 2]]);
    $t = $tips($star);
    same('nfs rule: a tip of its own beside «Public»', [['public', 'nfs_any'], 'Fotos', $was['public']['sig']], [array_keys($t), $t['nfs_any']['p']['names'], $t['public']['sig']]);
    same('nfs rule: your exception for the share means it too', ['public'], array_keys($tips($star, ['public' => ['Fotos:NFS' => true]])));

    // WireGuard: set up is not open
    @mkdir("$tmp/wg", 0700);
    @mkdir("$tmp/net", 0700);
    $peer = fn (int $i): string => base64_encode(str_repeat(chr($i), 32));
    file_put_contents("$tmp/ident.cfg", "USE_SSH=\"no\"\n");
    $conf = fn (int ...$p): int|false => file_put_contents("$tmp/wg/wg0.conf", implode('', array_map(fn ($i) => "[Peer]\nPublicKey = {$peer($i)}\n", $p)));
    $conf(1);
    $doors = fn (): array => ['boot' => 'b', 'logs' => null, 'users' => null, 'listen' => null, 'procs' => null,
                              'doors' => watchmanHostDoors(['ident' => "$tmp/ident.cfg", 'wireguard' => "$tmp/wg", 'net_class' => "$tmp/net"])];
    [$known, $book] = [null, []];
    watchmanHostCompare($known, $first = $doors(), null, [], $book, 100);
    same('wg: only set up — no open way, not listed as one', [false, []], [watchmanDoorOpen($known['doors']['wg:wg0']), watchmanHostSummary($known, $first['doors'] ? ['listen' => []] + $first : null)['doors']]);
    mkdir("$tmp/net/wg0");
    same('wg: up for the first time — told', [['door_new'], 1], [watchmanHostCompare($known, $doors(), null, [], $book, 200), $book[0]['p']['new_peers'] ?? null]);
    $up = $doors();
    rmdir("$tmp/net/wg0");
    $b = ['host' => $known];
    watchmanAdopt($b, $book[0], ['host' => $doors()], 300);         // answered while it is down again
    $known = $b['host'];
    $book = [];
    same('wg: noted — down (a restart) and up again is no news', [[], []], [watchmanHostCompare($known, $doors(), null, [], $book, 400), watchmanHostCompare($known, $up, null, [], $book, 500)]);
    $conf(1, 2);
    $r1 = watchmanHostCompare($known, $doors(), null, [], $book, 600);
    mkdir("$tmp/net/wg0");
    same('wg: a new peer while it is down is told once it is up', [[], ['door_new'], 1], [$r1, watchmanHostCompare($known, $doors(), null, [], $book, 700), $book[0]['p']['new_peers'] ?? null]);
    $known = ['doors' => ['wg:wg0' => ['what' => 'wg', 'name' => 'wg0', 'on' => true, 'peers' => $up['doors']['wg:wg0']['peers']]]];      // 2.0.2: known as open, never up
    $conf(1);
    rmdir("$tmp/net/wg0");
    $book = [];
    $r1 = watchmanHostCompare($known, $doors(), null, [], $book, 800);
    mkdir("$tmp/net/wg0");
    same('wg: known to 2.0.2 — nothing after the update, nothing when it comes up; 2.0.2 still finds it on', [[], [], true],
        [$r1, watchmanHostCompare($known, $doors(), null, [], $book, 900), $known['doors']['wg:wg0']['on']]);
    hardeningRm($tmp);
}

/** «Second time»: what he remembers and then holds something back — the same key, the world changed */
function testSecondTimeWatchman(): void
{
    $now = 1766500000;
    $ip = '192.168.20.66';
    // failed logins from an address you answered: $n in a burst, a second apart
    $fail = fn (int $t, int $n): array => array_map(fn (int $i): array => ['ok' => false, 'service' => 'ssh', 'user' => 'root', 'ip' => $ip, 'time' => $t + $i], range(0, $n - 1));
    $b = ['ips' => [], 'fail_ips' => [$ip => ['since' => $now, 'last' => $now, 'n' => 6, 'quiet' => 0, 'rate' => 6]]];
    $book = $st = [];
    same('second time: a known address at its usual rate, day after day — counted, never told', [[], [], [], 60],
        [watchmanLogins($b, $book, $st, $fail($now + 100, 20), false), watchmanLogins($b, $book, $st, $fail($now + 86400 + 200, 20), false),
         watchmanLogins($b, $book, $st, $fail($now + 2 * 86400 + 300, 20), false), $b['fail_ips'][$ip]['quiet']]);
    same('second time: clearly more in a day (over 4 × its usual day) — told, with how many', [['login_failures'], 300, 6, false],
        [watchmanLogins($b, $book, $st, $fail($now + 5 * 86400, 300), false), $book[0]['count'] ?? null, $book[0]['p']['known_n'] ?? null, isset($b['fail_ips'][$ip])]);
    same('second time: … in words', 'login_failures_more', watchmanEntryVariant($book[0]));
    $e = $book[0];
    // an answer of before must not swallow it
    $k = [['id' => 'k0000000001', 'kind' => 'login_failures', 'key' => "login_failures:$ip", 'sig' => '', 'at' => 5]];
    same('second time: your old answer doesn\'t note it', [false, true], [watchmanKnownMeet($book, 0, $b, [], $k, $now), watchmanOpen($book[0])]);
    watchmanAdopt($b, $e, [], $now + 5 * 86400);
    $book = [];
    same('second time: answered anew — that many are its usual now', [300, []], [$b['fail_ips'][$ip]['rate'], watchmanLogins($b, $book, $st, $fail($now + 7 * 86400, 300), false)]);
    $b0 = ['ips' => [], 'fail_ips' => [$ip => ['since' => 0, 'last' => 0, 'n' => 0, 'quiet' => 0]]];
    same('second time: a mirror of 2.0.2 says no number — counted as before', [], watchmanLogins($b0, $book, $st, $fail($now, 500), false));

    // 30 quiet days: forgotten, and your answer with it — the address belongs to another machine by then
    $last = $b['fail_ips'][$ip]['last'];
    $gone = [watchmanTidy($b, $st, $last + WATCH_FORGET)];
    foreach (range(1, 25) as $h) {
        $gone[] = watchmanTidy($b, $st, $last + WATCH_FORGET + $h * 3600);
    }
    same('second time: 30 days quiet — kept; once that has held for a day of rounds — forgotten', [array_fill(0, 25, []), ['login_failures' => [$ip]]], [array_slice($gone, 0, 25), $gone[25]]);
    $tmp = sys_get_temp_dir() . '/office-tests-second-watch-' . getmypid();
    @mkdir($tmp, 0700, true);
    $other = ['id' => 'k0000000002', 'kind' => 'login_failures', 'key' => 'login_failures:10.0.0.1', 'sig' => '', 'at' => 5];
    writeAtomic("$tmp/rules.json", jsonEncode(['v' => 1, 'known' => [...$k, $other, 'odd']]));
    watchmanKnownForget($tmp, ['login_failures' => [$ip]]);
    same('second time: … your answer about it goes, others and what he doesn\'t know stay', [$other, 'odd'], readJson("$tmp/rules.json")['known'] ?? null);
    same('second time: … then a burst is told again', ['login_failures'], watchmanLogins($b, $book, $st, $fail($last + WATCH_FORGET + 90000, 5), false));
    $b = ['fail_ips' => [$ip => ['since' => 1, 'last' => $now + 90 * 86400, 'n' => 6, 'quiet' => 0, 'rate' => 6]]];
    watchmanTidy($b, $st, $now);
    same('second time: last seen in the future (the clock was ahead, or is behind now) — never set back', $now + 90 * 86400, $b['fail_ips'][$ip]['last'] ?? null);
    // the flash's mirror keeps the number (no times): the night shift tells «clearly more» too, and forgets nothing at once
    $m = watchmanMirror(['baseline' => ['hired' => 5, 'time' => 5] + $b, 'state' => [], 'book' => []], 'boot-1', $now, true);
    same('second time: the night\'s mirror on the flash knows its usual day', [6, 0], [$m['baseline']['fail_ips'][$ip]['rate'] ?? null, $m['baseline']['fail_ips'][$ip]['last'] ?? null]);
    writeAtomic("$tmp/mirror.json", jsonEncode($m));
    @mkdir("$tmp/night", 0700);
    watchmanNightBegin(['etc_passwd' => '/dev/null', 'go' => "$tmp/none", 'extra' => "$tmp/none", 'passwd' => "$tmp/none", 'shadow' => "$tmp/none", 'ssh' => "$tmp/none"], "$tmp/night", $now, "$tmp/none.json", "$tmp/mirror.json", 'boot-2');
    $nb = readJson("$tmp/night/baseline.json") ?? [];
    same('second time: … begun from it, nothing is forgotten in its first round', [[], 6], [watchmanTidy($nb, $st, $now), $nb['fail_ips'][$ip]['rate'] ?? null]);

    // the router's failures the same way
    [$net, $ns, $book] = [['fail_ips' => ['10.77.3.50' => ['since' => $now, 'last' => $now, 'n' => 5, 'quiet' => 0, 'rate' => 5]], 'admins' => []], ['fails' => []], []];
    $r = [];
    foreach (range(0, 60) as $i) {
        $r[] = watchnetLoginFail($net, $ns, $book, '10.77.3.10', 'edge', ['ip' => '10.77.3.50', 'admin' => 'x', 'method' => 'ssh', 'line' => 'x'], $now + $i, false, []);
    }
    same('second time: the router — far more than answered is told once, then counted on', [['net_router_login_failures'], 1, 5, 'net_router_login_failures_more'],
        [array_values(array_filter($r)), count($book), $book[0]['p']['known_n'] ?? null, watchmanEntryVariant($book[0])]);

    // «told»: only once Unraid took it, three tries; a clock set back holds nothing
    $marker = "$tmp/calls";
    $bin = fn (int $exit): int|false => file_put_contents("$tmp/notify", "#!/bin/bash\necho x >> " . escapeshellarg($marker) . "\nexit $exit\n");
    $bin(1);
    chmod("$tmp/notify", 0755);
    $envBefore = getenv('OFFICE_NOTIFY_BIN');
    putenv("OFFICE_NOTIFY_BIN=$tmp/notify");
    $calls = fn (): int => substr_count((string) @file_get_contents($marker), 'x');
    $book = [watchmanEntry('flash_go', 'flash_go', $now, ['added' => 1])];
    $st = [];
    $one = watchmanNotifyDue($book, $st, $now, true, 'en');
    same('told: Unraid didn\'t take it — not told, no quiet hour, tried again at the next round', [[], null, 1, false], [$one, $book[0]['told'], $book[0]['tries'] ?? null, isset($st['notified']['flash_go'])]);
    $bin(0);
    sleep(1);
    same('told: … then it goes', [[['kind' => 'flash_go', 'n' => 1, 'sent' => true]], $now + 300, false],
        [watchmanNotifyDue($book, $st, $now + 300, true, 'en'), $book[0]['told'], isset($book[0]['tries'])]);
    $bin(1);
    [$book, $st, $n0] = [[watchmanEntry('flash_go', 'flash_go', $now, ['added' => 2])], [], $calls()];
    foreach (range(1, 6) as $i) {
        watchmanNotifyDue($book, $st, $now + $i * 300, true, 'en');
    }
    same('told: never taken — three tries in all, then it counts as told', [OFFICE_NOTIFY_TRIES, $now + 900], [$calls() - $n0, $book[0]['told']]);
    $e = watchmanEntry('flash_go', 'flash_go', $now, ['added' => 3]);
    $kinds = function (int $last) use ($e, $now): array {
        [$book, $st] = [[$e], ['notified' => ['flash_go' => $last]]];
        return array_column(watchmanNotifyDue($book, $st, $now, false, 'en'), 'kind');
    };
    same('told: a last time in the future (the clock was ahead) holds nothing back; a real one still an hour', [['flash_go'], []], [$kinds($now + 90 * 86400), $kinds($now - 60)]);

    // a chain likewise
    $chain = [watchmanEntry('login_new_ip', 'login_new_ip:203.0.113.7', $now, ['ip' => '203.0.113.7']), watchmanEntry('cron_new', 'cron_new', $now + 60, ['jobs' => ['x'], 'lines' => 1])];
    $st = ['notified' => ['chain' => $now + 90 * 86400]];
    $n0 = $calls();
    $told = [];
    foreach (range(1, 5) as $i) {
        $told[] = count(watchmanChainsDue($chain, $st, $now + $i * 300, true, 'en'));
    }
    same('told: a chain — clock ahead: due; not taken: three tries, then done', [[0, 0, 1, 0, 0], OFFICE_NOTIFY_TRIES, false], [$told, $calls() - $n0, isset($st['chain_tries'])]);
    putenv($envBefore === false ? 'OFFICE_NOTIFY_BIN' : "OFFICE_NOTIFY_BIN=$envBefore");
    hardeningRm($tmp);

    // a service known: another program at its port once it is off is no «NFS» (services: testWatchmanServicesBook, shares and tunnels: testWatchmanOpenRule)
    $known = ['listen' => ['svc:nfs' => $now, '?:*' => $now, 'rpc.statd:*' => $now], 'listen_by' => ['?:*' => 'nfs', 'rpc.statd:*' => 'nfs']];
    $x = ['listen' => ['rpc.statd:*' => ['prog' => 'rpc.statd', 'port' => null, 'addr' => ['*'], 'like' => 'nfs', 'sure' => 'no']], 'svc' => []];
    $book = [];
    same('second time: known only through NFS, now another program of that name — told', ['listen_new'], array_values(array_filter(watchmanListenCompare($known, $x, [], $book, $now, false))));
    same('second time: a service gone for 30 days is forgotten', false, (function () use ($known, $now): bool {
        $book = [];
        watchmanListenCompare($known, ['listen' => [], 'svc' => []], null, $book, $now + WATCH_FORGET + 1, false);
        return isset($known['listen']['svc:nfs']);
    })());
}

/**
 * An address you answered for, trying day and night (a computer with an old password): never again a word — a sudden multiple
 * is told. Compared by the day (review of 2.0.3: the sum up to the answer against a day told four times in 28 h)
 */
function testSecondTimeWatchmanFails(): void
{
    $ip = '192.168.20.66';
    $t0 = 1766500000;
    // rounds of five minutes from $from for $secs, a try every $every seconds: [times told, the baseline after, its entry open]
    $run = function (array &$b, array &$book, int $from, int $secs, int $every) use ($ip): int {
        static $st = [];
        $told = 0;
        for ($t = $from; $t < $from + $secs; $t += 300) {
            $b['fail_ips'] = (array) $b['fail_ips'];
            if (function_exists('watchmanFailUsual')) {
                watchmanFailUsual($b['fail_ips'], (int) $b['time'], $t);
            }
            $ev = [];
            for ($x = $t - ($t - $from) % $every; $x < $t + 300; $x += $every) {
                if ($x >= $t) {
                    $ev[] = ['ok' => false, 'service' => 'ssh', 'user' => 'root', 'ip' => $ip, 'time' => $x];
                }
            }
            $told += count(watchmanLogins($b, $book, $st, $ev, false));
            watchmanTidy($b, $st, $t + 299);
        }
        return $told;
    };
    // new: a try a minute, answered after ten
    [$b, $book] = [['time' => 1000, 'ips' => [], 'fail_ips' => []], []];
    $first = $run($b, $book, $t0, 600, 60);
    watchmanAdopt($b, $book[0], [], $t0 + 600);
    $book = [];
    same('fails: a try a minute, answered after 10 minutes — told once, then never in ten days', [1, 0], [$first, $run($b, $book, $t0 + 600, 10 * 86400, 60)]);
    same('fails: … a sudden multiple of it is told, once', 1, $run($b, $book, $t0 + 600 + 10 * 86400, 86400, 10));
    // answered in 2.0.2, counted there for 20 days: from the update on a try a minute is its usual
    [$b, $book] = [['time' => 1000, 'ips' => [], 'fail_ips' => [$ip => ['since' => $t0, 'last' => $t0 + 20 * 86400, 'n' => 9, 'quiet' => 28800]]], []];
    same('fails: the update — 28 800 counted quietly in 20 days are 1440 a day: nothing told in five days', 0, $run($b, $book, $t0 + 20 * 86400, 5 * 86400, 60));
    same('fails: … its usual day (measured or counted)', true, abs(($b['fail_ips'][$ip]['rate'] ?? 0) - 1440) <= 5);
    same('fails: … a sudden multiple is told', 1, $run($b, $book, $t0 + 25 * 86400, 86400, 10));
    // answered in 2.0.2 an hour before the update: a day measured first
    [$b, $book] = [['time' => 1000, 'ips' => [], 'fail_ips' => [$ip => ['since' => $t0, 'last' => $t0 + 3000, 'n' => 9, 'quiet' => 50]]], []];
    same('fails: answered just before the update — nothing told', 0, $run($b, $book, $t0 + 3600, 5 * 86400, 60));
    // learned from the log at the take-over: its number is the log's, over the days it names
    [$b, $book] = [['time' => $t0, 'ips' => [], 'fail_ips' => [$ip => ['since' => $t0 - 14 * 86400, 'last' => $t0, 'n' => 20160, 'quiet' => 0]]], []];
    same('fails: learned from 14 days of log — 1440 a day, nothing told', [0, true], [$run($b, $book, $t0 + 300, 3 * 86400, 60), abs(($b['fail_ips'][$ip]['rate'] ?? 0) - 1440) < 5]);
    // 40 a day, open for 21 days, then answered: 40 are usual, not 840 — 200 in a day are clearly more
    [$b, $st] = [['time' => 1000, 'ips' => [], 'fail_ips' => []], []];
    $e = ['time' => $t0, 'last' => $t0 + 21 * 86400] + watchmanEntry('login_failures', "login_failures:$ip", $t0, ['ip' => $ip, 'users' => [], 'services' => ['ssh']], 840);
    watchmanAdopt($b, $e, [], $t0 + 21 * 86400);
    $burst = fn (int $t, int $n): array => array_map(fn (int $i): array => ['ok' => false, 'service' => 'ssh', 'user' => null, 'ip' => $ip, 'time' => $t + $i], range(0, $n - 1));
    $book = [];
    same('fails: 840 in 21 days answered — 40 a day stay quiet, 200 a day are told', [[], ['login_failures'], 40],
        [watchmanLogins($b, $book, $st, $burst($t0 + 24 * 86400, 40), false), watchmanLogins($b, $book, $st, $burst($t0 + 27 * 86400, 200), false), $book[0]['p']['known_n'] ?? null]);
    // the night after your answer, begun from the flash: still measuring — only counted
    $b = ['hired' => 5, 'time' => 5, 'ips' => [], 'fail_ips' => []];
    $quick = ['time' => $t0, 'last' => $t0 + 540] + watchmanEntry('login_failures', "login_failures:$ip", $t0, ['ip' => $ip, 'users' => [], 'services' => ['ssh']], 10);
    watchmanAdopt($b, $quick, [], $t0 + 600);
    $m = watchmanMirror(['baseline' => $b, 'state' => [], 'book' => []], 'boot-1', $t0, true)['baseline'];
    [$book, $st] = [[], []];
    same('fails: the night from the flash while the day is still measured — within its pace counted only, far over it told', [[], ['login_failures']],
        [watchmanLogins($m, $book, $st, $burst($t0 + 700, 2000), false), watchmanLogins($m, $book, $st, $burst($t0 + 3000, 5000), false)]);

    // the measured day has a bound: an attack on it is told, and never becomes what is usual
    [$b, $book, $st] = [['time' => 1000, 'ips' => [], 'fail_ips' => []], [], []];
    watchmanAdopt($b, $quick, [], $t0 + 600);
    $r = watchmanLogins($b, $book, $st, $burst($t0 + 900, 20000), false);
    same('fails: 10 in ten minutes answered, 20 000 the same day — told (over 4 × 1440), nothing kept as usual', [['login_failures'], 1440, false],
        [$r, $book[0]['p']['known_n'] ?? null, isset($b['fail_ips'][$ip])]);
    // the computer off for five days after your answer: the day begins with its first failure
    [$b, $book] = [['time' => 1000, 'ips' => [], 'fail_ips' => []], []];
    watchmanAdopt($b, $quick, [], $t0 + 600);
    same('fails: answered, off for five days, then a try a minute — nothing told', 0, $run($b, $book, $t0 + 5 * 86400, 4 * 86400, 60));
    same('fails: … its usual day', true, abs(($b['fail_ips'][$ip]['rate'] ?? 0) - 1440) <= 5);
    // 2.0.2: a computer on one day a week — 206 a day on average, 1440 on a day it is on
    [$b, $book] = [['time' => 1000, 'ips' => [], 'fail_ips' => [$ip => ['since' => $t0, 'last' => $t0 + 27 * 86400, 'n' => 9, 'quiet' => 4 * 1440]]], []];
    same('fails: the update — on one day a week only: measured too, nothing told', [0, 0], [$run($b, $book, $t0 + 28 * 86400, 86400, 60), $run($b, $book, $t0 + 35 * 86400, 86400, 60)]);
    [$b, $book, $st] = [['time' => 1000, 'ips' => [], 'fail_ips' => [$ip => ['since' => $t0, 'last' => $t0 + 27 * 86400, 'n' => 9, 'quiet' => 0]]], [], []];
    watchmanFailUsual($b['fail_ips'], 1000, $t0 + 28 * 86400);
    same('fails: … an attack right after the update is told', ['login_failures'], watchmanLogins($b, $book, $st, $burst($t0 + 28 * 86400, 5000), false));

    // the clock once 400 days ahead: nobody forgotten, no answer gone
    $line = fn (int $last): array => ['since' => $t0, 'last' => $last, 'n' => 6, 'quiet' => 0, 'rate' => 6];
    $b = ['ips' => [], 'fail_ips' => array_combine($all = array_map(fn ($i) => "10.0.0.$i", range(1, 40)), array_fill(0, 40, $line($t0)))];
    $st = [];
    $far = [watchmanTidy($b, $st, $t0 + 400 * 86400), watchmanTidy($b, $st, $t0 + 402 * 86400), watchmanTidy($b, $st, $t0 + 600)];
    same('fails: two rounds with the clock 400 days ahead forget nobody', [[[], [], []], 40, 0], [$far, count($b['fail_ips']), count(array_filter($b['fail_ips'], fn ($k) => isset($k['idle'])))]);
    // started with the clock years behind, NTP sets it right: nothing looks like years of quiet
    foreach (range(0, 11) as $i) {
        watchmanTidy($b, $st, $t0 - 2000 * 86400 + $i * 300);
    }
    $right = [];
    foreach (range(0, 30) as $h) {
        $right = array_merge($right, watchmanTidy($b, $st, $t0 + 86400 + $h * 3600));
    }
    same('fails: an hour with the clock years behind, then right — nobody forgotten', [[], 40, $t0], [$right, count($b['fail_ips']), $b['fail_ips']['10.0.0.1']['last'] ?? null]);
    $many = [];
    foreach (range(0, 11) as $i) {
        $many[] = watchmanTidy($b, $st, $t0 + 400 * 86400 + $i * 300);
    }
    same('fails: … an hour of rounds neither', [array_fill(0, 12, []), $all], [$many, array_keys($b['fail_ips'])]);
}

/** Taken back, moved, foreign, gone: what the review of 2.0.3 found in the shares' rule and the services */
function testWatchmanServicesMoved(): void
{
    // «take back» on a share whose NFS rule lets everyone in: told again
    $open = ['Fotos' => ['smb' => 0, 'nfs' => 2, 'nfs_rule' => 2]];
    $b = ['shares' => ['Fotos' => ['smb' => 0, 'nfs' => 2, 'nfs_rule' => 2, 'seen' => 1]]];
    watchmanUnadopt($b, 'share_public', ['share' => 'Fotos', 'proto' => 'nfs']);
    $book = [];
    same('taken back: the NFS rule for everyone is told again', ['share_public'], watchmanSharesCompare($b['shares'], $open, $book, 100));

    $tmp = sys_get_temp_dir() . '/office-tests-svcmoved-' . getmypid();
    $now = 1766500000;
    [$known, $prev, $book] = [null, null, []];
    $round = function (string $state, array $set = [], string $more = '', array $procs = [], ?callable $ss = null, array $conf = []) use ($tmp, &$known, &$prev, &$book, &$now): array {
        $paths = watchServicesServer($tmp, $state, $set, $more, $procs);
        foreach ($conf as $file => $text) {
            file_put_contents("$tmp/$file", $text);
        }
        if ($ss !== null) {
            file_put_contents("$tmp/ss.txt", $ss((string) file_get_contents("$tmp/ss.txt")));
        }
        $seen = ['boot' => 'b1', 'logs' => null, 'users' => null, 'procs' => null, 'doors' => null] + (array) watchmanHostListen($paths);
        $had = array_column($book, 'id');
        watchmanHostCompare($known, $seen, $prev, [], $book, $now += 300);
        $prev = $seen;
        return array_map(fn ($e) => officeNotifyText('watchman', watchmanEntryKey($e), watchmanText($e, 'de'), 'de'),
            array_values(array_filter($book, fn ($e) => watchmanOpen($e) && !in_array($e['id'], $had, true))));
    };
    $ack = function () use (&$known, &$book, &$now): void {
        foreach ($book as $i => $e) {
            if (watchmanOpen($e)) {
                $b = ['host' => $known];
                watchmanAdopt($b, $e, [], $now);
                $known = $b['host'];
                [$book[$i]['noted'], $book[$i]['by']] = [$now, 'page'];
            }
        }
    };
    $web = fn (string $port): callable => fn (string $s): string => str_replace(':80 ', ":$port ", $s);
    $round('base');
    $moved = ['port' => '8080'];
    same('moved: the web UI on another port is told, by its name and port', ['Unraids Weboberfläche, Port 8080 nimmt neu Verbindungen an'], $round('base', $moved, '', [], $web('8080')));
    same('moved: … once', [[], 1], [$round('base', $moved, '', [], $web('8080')), count(array_filter($book, 'watchmanOpen'))]);
    $e = array_values(array_filter($book, 'watchmanOpen'))[0] ?? null;
    check('moved: … with where Unraid sets it back', $e !== null && str_contains(watchmanSvcHow($e['p'], 'de'), 'stell ihn unter'), $e === null ? 'no entry' : watchmanSvcHow($e['p'], 'de'));
    // 2.0.2 meanwhile answers it: known when this version is back
    $k = $known;
    $k['listen']['svc:web'] = $now;
    [$k0, $b0] = [$known, $book];
    [$known, $book] = [$k, array_map(fn ($e) => ['noted' => $e['noted'] ?? $now] + $e, $book)];
    same('moved: … answered in 2.0.2 — known', [], $round('base', $moved, '', [], $web('8080')));
    [$known, $book] = [$k0, $b0];
    $ack();
    same('moved: answered — known; back on 80 (known) too', [[], []], [$round('base', $moved, '', [], $web('8080')), $round('base')]);
    same('moved: … a third port is news again', ['Unraids Weboberfläche, Port 8443 nimmt neu Verbindungen an'], $round('base', ['port' => '8443'], '', [], $web('8443')));
    $round('base');
    same('moved: … never answered, gone, there again — its entry still stands, nothing known quietly', 1, count(array_filter([...$round('base', ['port' => '8443'], '', [], $web('8443')), ...array_filter($book, 'watchmanOpen')], 'is_array')));

    // a port from the changing range (2.0.2 knows it as «nginx:*»): named by its number, each one its own
    [$known, $prev, $book] = [null, null, []];
    $round('base');
    same('moved: to a port from the changing range — its number, never 0', ['Unraids Weboberfläche, Port 40080 nimmt neu Verbindungen an'], $round('base', ['port' => '40080'], '', [], $web('40080')));
    $ack();
    same('moved: … answered, then to another of them — news again', [[], ['Unraids Weboberfläche, Port 40081 nimmt neu Verbindungen an']],
        [$round('base', ['port' => '40080'], '', [], $web('40080')), $round('base', ['port' => '40081'], '', [], $web('40081'))]);
    [$known, $prev, $book] = [null, null, []];
    $round('base');
    unset($known['listen']['svc:web'], $known['listen']['tcp:80'], $known['listen_by']);
    $known['listen']['nginx:*'] = $now;
    same('moved: … 2.0.2 knows it as nginx:* — nothing told after the update; another one later is', [[], [], 1],
        [$round('base', ['port' => '40080'], '', [], $web('40080')), $round('base', ['port' => '40080'], '', [], $web('40080')), count($round('base', ['port' => '40081'], '', [], $web('40081')))]);

    // Telnet: on, answered, moved to 2323 — your answer was for 23
    [$known, $prev, $book] = [null, null, []];
    $round('base');
    same('moved: Telnet on', ['Telnet (unverschlüsselt), Port 23 nimmt neu Verbindungen an'], $round('telnet', ['telnet' => 'yes']));
    $was = $book[0];
    $ack();
    $ident = "USE_WSD=\"yes\"\nPORT=\"80\"\nPORTSSL=\"443\"\nUSE_TELNET=\"yes\"\nPORTTELNET=\"2323\"\nUSE_SSH=\"yes\"\nPORTSSH=\"22\"\n";
    $at2323 = fn (string $s): string => str_replace(':23 ', ':2323 ', $s);
    same('moved: Telnet on another port', ['Telnet (unverschlüsselt), Port 2323 nimmt neu Verbindungen an'], $round('telnet', ['telnet' => 'yes'], '', [], $at2323, ['ident.cfg' => $ident]));
    $i = array_key_last($book);
    $answer = [['id' => 'k0000000001', 'kind' => 'listen_new', 'key' => 'listen_new:svc:telnet', 'sig' => (string) watchmanKnownSig($was, []), 'at' => 5]];
    $b = ['host' => $known];
    $bk = $book;
    same('moved: … your lasting answer for port 23 doesn\'t note it; one for this port does', [false, true],
        ($bk[$i]['p']['port'] ?? null) !== 2323 ? null : [watchmanKnownMeet($bk, $i, $b, [], $answer, $now), watchmanKnownMeet($bk, $i, $b, [], [['key' => 'listen_new:tcp:2323', 'sig' => ''] + $answer[0]], $now)]);

    // surely foreign: told at once, also when it is there only every second round
    [$known, $prev, $book] = [null, null, []];
    $round('base');
    $nc = "LISTEN 0 1 0.0.0.0:23 0.0.0.0:* users:((\"nc\",pid=9002,fd=3))\n";
    same('foreign: nc on Telnet\'s port with Telnet switched on — told the first time he sees it', ['nc lauscht jetzt auf Port 23'],
        $round('base', ['telnet' => 'yes'], $nc, [9002 => ['/usr/bin/nc', 'mnt:[4026531832]']]));

    // NFS answered, switched off, rpcbind gone: another kernel port is no part of it
    [$known, $prev, $book] = [null, null, []];
    $round('base');
    $round('nfs', ['nfs' => 'yes']);
    $ack();
    $stray = "LISTEN 0 64 0.0.0.0:41111 0.0.0.0:*\n";
    same('gone: NFS off and rpcbind with it — a kernel port is told', ['? lauscht jetzt auf Port *'], $round('base', ['rpc' => false], $stray));
    // rpcbind started anew with an empty list, a helper moved to another of Unraid's folders: no news
    [$known, $prev, $book] = [null, null, []];
    $round('nfs', ['nfs' => 'yes']);
    $empty = function () use ($tmp): void {
        file_put_contents("$tmp/rpcinfo", "#!/bin/sh\necho '    100000    4    tcp       0.0.0.0.0.111          portmapper superuser'\n");
    };
    $r = [];
    foreach ([1, 2] as $_) {
        $paths = watchServicesServer($tmp, 'nfs', ['nfs' => 'yes']);
        $empty();
        $seen = ['boot' => 'b1', 'logs' => null, 'users' => null, 'procs' => null, 'doors' => null] + (array) watchmanHostListen($paths);
        $r = [...$r, ...watchmanHostCompare($known, $seen, $prev, [], $book, $now += 300)];
        $prev = $seen;
    }
    same('gone: rpcbind started anew, its list empty — nothing told', [], $r);
    $wsd = watchServicesServer($tmp, 'base');
    unlink("$tmp/proc/241656/exe");
    symlink('/usr/bin/wsdd2', "$tmp/proc/241656/exe");
    same('gone: wsdd2 from /usr/bin is still SMB\'s', [139, 445, 3702, 5355], watchmanHostListen($wsd)['svc']['smb']['ports'] ?? null);
    hardeningRm($tmp);
}
