<?php
declare(strict_types=1);

/*
 * The Night Watchman calls Unraid's own services by their name (2.0.3): one service = one entry = one notification.
 * Functions only, in a file of their own beside his desk (like watchman-rules.php).
 *
 * Switching NFS on opens a dozen TCP ports: the kernel's 2049 and its lock manager (no process at all in `ss`), rpcbind,
 * rpc.mountd and rpc.statd on ports they pick anew — up to 2.0.2 five entries nobody understood. Now they are one,
 * «NFS (Unraid's shares) now accepts connections», under the key svc:nfs. What is measured (Tower, Unraid 7.4.0, 2026-12-23):
 * tests/fixtures/watchman-services/.
 *
 * A name only when all three agree (watchmanSvcJudge()), else he tells it as before, by program and port:
 *   the switch   Unraid's settings say «on» (share.cfg, ident.cfg, domain.cfg on the flash; inetd.conf, nginx.ini in RAM)
 *   the program  every process holding the port runs /usr/sbin/<name> (or /sbin, /usr/bin, /bin) in the SERVER's mount namespace — a container on the
 *                host's network with an /usr/sbin/smbd of its own shows the same path, but another namespace. The kernel's
 *                ports have no process: 2049 must be in nfsd's portlist, the lock manager's in rpcbind's list (`rpcinfo`
 *                without -p: -p leaves the IPv6 ports out)
 *   the port     the one the settings say
 * That keeps things apart that look alike; whoever is root can fake all of it. A service's helpers count only beside its
 * main port: rpc.statd alone is what a server that mounts others' NFS shares runs, never «NFS».
 *
 * Something that can't be told apart now waits one round — a service half started, a process gone between two looks, what a
 * service switched off left — then it is told as before; what surely isn't Unraid's is told at once.
 *
 * A known service on another port of Unraid's settings (the web UI, Telnet) is news again, as the port was before: its
 * `svc:<service>` goes until you answer. (SSH's port is the way in's, door_new:ssh.)
 *
 * The baseline (host.listen: key => last seen) holds `svc:<service>` once it is known, and always the ports' own keys of
 * before 2.0.3 (tcp:2049, rpc.mountd:* …): an older version then finds them known and tells nothing. Those that are there
 * only through their service are in host.listen_by (key => service): for this version such a key alone makes nothing known
 * — «NFS is all right» is no word about any kernel service on a changing port — except for what the service leaves behind:
 * Unraid keeps rpcbind and rpc.statd running when NFS is switched off again (seen on Tower).
 * A baseline of before: its tcp:2049 is known, so svc:nfs is; single entries still open go into the service's one.
 */

/** Never an entry to answer: SSH is told as a way in (door_new:ssh); the VMs' network only the VMs reach (a quiet line) */
const WATCH_SVC_QUIET = ['ssh', 'vmnet'];
/** The names an older version shows (its entry reads «{prog} now listens on port {port}»), and a line in the log */
const WATCH_SVC_NAMES = ['nfs' => 'NFS', 'smb' => 'SMB', 'ssh' => 'SSH', 'telnet' => 'Telnet', 'ftp' => 'FTP', 'web' => 'WebGUI', 'vmnet' => 'VM network'];
/** The main ports of a service with helpers: without one of them its helpers have no name */
const WATCH_SVC_MAIN  = ['nfs' => [2049], 'smb' => [445, 139]];
const WATCH_SVC_RPC   = ['rpcbind', 'rpc.mountd', 'rpc.statd', 'rpc.rquotad'];
const WATCH_SVC_WSD   = [3702, 5355];
const WATCH_SVC_EXE   = '#^(?:/usr)?/s?bin/([A-Za-z0-9._-]{1,64})$#D';
const WATCH_SVC_MAX   = 32;             // ports kept per service

/** Where he reads for it — the flash and RAM, the night shift too (its own names: `share_cfg` and `domain_cfg` are left out at night) */
function watchmanSvcPaths(): array
{
    return [
        'svc_share_cfg'  => '/boot/config/share.cfg',
        'svc_domain_cfg' => '/boot/config/domain.cfg',
        'nginx_ini'      => '/var/local/emhttp/nginx.ini',
        'nfsd_ports'     => ['/proc/fs/nfsd/portlist', '/proc/fs/nfs/portlist'],
        'rpcinfo'        => 'rpcinfo',
    ];
}

/**
 * What Unraid's settings say: service => on (null: its file can't be read now) and its ports.
 *
 * @return array<string, array{on: ?bool, ports: list<int>}>
 */
function watchmanSvcConf(array $paths): array
{
    $cfg = fn (string $k): array => isset($paths[$k]) ? readCfg((string) $paths[$k]) : [];
    [$share, $ident, $domain, $nginx] = [$cfg('svc_share_cfg'), $cfg('ident'), $cfg('svc_domain_cfg'), $cfg('nginx_ini')];
    $inetd = isset($paths['inetd']) ? @file_get_contents((string) $paths['inetd'], false, null, 0, 65536) : false;
    $is = fn (array $c, string $k, string $unset): ?bool => $c ? ($c[$k] ?? $unset) === 'yes' : null;
    $port = fn (mixed $v, int $else): int => is_string($v) && ctype_digit($v) && (int) $v > 0 && (int) $v < 65536 ? (int) $v : $else;
    $smb = $is($share, 'shareSMBEnabled', 'yes');
    $smb = $share && ($share['shareSMBEnabled'] ?? 'yes') !== 'no' ? true : $smb;       // «yes» or «ads»
    $web = $nginx ? [$port($nginx['NGINX_PORT'] ?? null, 0), $port($nginx['NGINX_PORTSSL'] ?? null, 0)]
        : ($ident ? [$port($ident['PORT'] ?? null, 80), $port($ident['PORTSSL'] ?? null, 443)] : []);
    $web = array_values(array_unique(array_filter($web)));
    return [
        'nfs'    => ['on' => $is($share, 'shareNFSEnabled', 'no'), 'ports' => [2049, 111]],
        'smb'    => ['on' => $smb, 'ports' => [445, 139]],
        'wsd'    => ['on' => $smb === false ? false : ($smb === null ? null : $is($ident, 'USE_WSD', 'yes')), 'ports' => WATCH_SVC_WSD],     // SMB's
        'ssh'    => ['on' => $is($ident, 'USE_SSH', 'no'), 'ports' => [$port($ident['PORTSSH'] ?? null, 22)]],
        'telnet' => ['on' => $is($ident, 'USE_TELNET', 'no'), 'ports' => [$port($ident['PORTTELNET'] ?? null, 23)]],
        'ftp'    => ['on' => is_string($inetd) ? preg_match('/^\s*ftp\s/m', $inetd) === 1 : null, 'ports' => [21]],
        'web'    => ['on' => $web ? true : null, 'ports' => $web],
        'vmnet'  => ['on' => $domain ? ($domain['SERVICE'] ?? '') === 'enable' : null, 'ports' => [53]],
    ];
}

/** Who holds a port: 'ok' and the program's name (Unraid's own place, the server's namespace), 'other', or 'gone' (can't be read now) */
function watchmanSvcWho(string $proc, array $pids): array
{
    $init = @readlink("$proc/1/ns/mnt");
    $names = [];
    foreach ($pids as $pid) {
        $exe = @readlink("$proc/$pid/exe");
        $ns = @readlink("$proc/$pid/ns/mnt");
        if ($init === false || $exe === false || $ns === false) {
            return ['gone', null];
        }
        // a binary replaced while it runs (an update) shows «(deleted)»: the same program
        $exe = str_ends_with($exe, ' (deleted)') ? substr($exe, 0, -10) : $exe;
        if ($ns !== $init || !preg_match(WATCH_SVC_EXE, $exe, $m)) {
            return ['other', null];
        }
        $names[$m[1]] = true;
    }
    return count($names) === 1 ? ['ok', (string) array_key_first($names)] : ['other', null];
}

/** The TCP ports rpcbind names for the kernel's lock manager (`rpcinfo`: «100021 4 tcp6 ::.168.215 nlockmgr superuser»); null: no answer */
function watchmanSvcLockd(array $paths): ?array
{
    $bin = (string) ($paths['rpcinfo'] ?? '');
    if ($bin === '' || ($bin === 'rpcinfo' && bin('rpcinfo') === null)) {
        return null;
    }
    [$exit, $out] = hostNet([$bin], 5);
    return $exit === 0 ? watchmanSvcLockdParse($out) : null;
}

/** @return list<int> */
function watchmanSvcLockdParse(string $text): array
{
    $ports = [];
    foreach (explode("\n", $text) as $line) {
        if (preg_match('/^\s*100021\s+\d+\s+tcp6?\s+\S*\.(\d{1,3})\.(\d{1,3})\s+\S+\s+superuser\s*$/D', $line, $m)) {
            $ports[(int) $m[1] * 256 + (int) $m[2]] = true;
        }
    }
    return array_keys($ports);
}

/** Does nfsd itself say it listens on TCP 2049 (`portlist`, one «tcp 2049» per address)? null: no such file to read */
function watchmanSvcNfsd(array $paths): ?bool
{
    $read = null;
    foreach ((array) ($paths['nfsd_ports'] ?? []) as $f) {
        $text = @file_get_contents((string) $f, false, null, 0, 4096);
        if (is_string($text) && preg_match('/^tcp 2049$/m', $text)) {
            return true;
        }
        $read = is_string($text) ? false : $read;
    }
    return $read;
}

/** The addresses of libvirt's own bridges (virbr0 …): only the VMs on them reach a port there */
function watchmanSvcVmAddrs(array $paths): array
{
    if (is_array($paths['vm_addrs'] ?? null)) {
        return $paths['vm_addrs'];          // the tests' stand-in
    }
    $out = [];
    foreach (@net_get_interfaces() ?: [] as $name => $if) {
        if (preg_match('/^virbr\d+$/D', (string) $name)) {
            foreach ((array) ($if['unicast'] ?? []) as $u) {
                if (is_string($u['address'] ?? null)) {
                    $out[] = preg_replace('/%.*$/', '', $u['address']);
                }
            }
        }
    }
    return $out;
}

/**
 * One row of `ss` (watchmanListenRows()): whose service it looks like, and how sure — 'yes' (switch, program and port agree),
 * 'left' (Unraid's own program at its port, its switch off: what a service leaves running), 'maybe' (couldn't be read now),
 * 'no' (at the service's port, but not Unraid's program). Null: none of Unraid's services.
 *
 * @param array{conf: array, proc: string, nfsd: callable, lockd: callable, vm: callable} $ctx
 * @return array{0: string, 1: string}|null
 */
function watchmanSvcJudge(array $row, array $ctx): ?array
{
    $conf = $ctx['conf'];
    $port = (int) $row['port'];
    $by = fn (string $c): string => $conf[$c]['on'] === null ? 'maybe' : ($conf[$c]['on'] ? 'yes' : 'left');
    if (!$row['pids']) {
        // the kernel's own port (or `ss` couldn't say whose)
        if ($port === 2049) {
            $nfsd = $ctx['nfsd']();
            return $nfsd ? ['nfs', $by('nfs')] : ($conf['nfs']['on'] === false ? null : ['nfs', $nfsd === null ? 'maybe' : 'no']);
        }
        $lockd = $ctx['lockd']();
        if ($lockd === null || ($lockd === [] && $conf['nfs']['on'])) {
            // no answer, or a list that has forgotten NFS (rpcbind started anew) — NFS off: a kernel port like any other
            return $conf['nfs']['on'] === false ? null : ['nfs', 'maybe'];
        }
        return in_array($port, $lockd, true) ? ['nfs', $by('nfs')] : ($conf['nfs']['on'] ? ['nfs', 'no'] : null);
    }
    [$state, $name] = watchmanSvcWho($ctx['proc'], $row['pids']);
    $name ??= (string) preg_replace('/^(smbd|nginx|sshd)\W.*$/D', '$1', (string) $row['prog']);
    $at = fn (string $c): bool => in_array($port, $conf[$c]['ports'], true);
    $vm = fn (): bool => in_array($row['addr'], $ctx['vm'](), true);
    // the service this program is at this port, and the switch that counts for it
    [$svc, $switch] = match (true) {
        in_array($name, WATCH_SVC_RPC, true) && ($name !== 'rpcbind' || $port === 111) => ['nfs', 'nfs'],
        $name === 'smbd' && $at('smb')         => ['smb', 'smb'],
        $name === 'wsdd2' && $at('wsd')        => ['smb', 'wsd'],
        $name === 'sshd' && $at('ssh')         => ['ssh', 'ssh'],
        $name === 'inetd' && $at('telnet')     => ['telnet', 'telnet'],
        $name === 'inetd' && $at('ftp')        => ['ftp', 'ftp'],
        $name === 'nginx' && $at('web')        => ['web', 'web'],
        $name === 'dnsmasq' && $at('vmnet') && $vm() => ['vmnet', 'vmnet'],
        default                                => [null, null],
    };
    if ($svc !== null) {
        return [$svc, $state === 'ok' ? $by($switch) : ($state === 'gone' ? 'maybe' : 'no')];
    }
    // another program at the port of a service that is switched on
    foreach (['nfs', 'smb', 'wsd', 'ssh', 'telnet', 'ftp', 'web'] as $c) {
        if ($conf[$c]['on'] && $at($c)) {
            return [$c === 'wsd' ? 'smb' : $c, 'no'];
        }
    }
    return null;
}

/**
 * The listeners of a round: Unraid's services by name, everything else by program and port as before — such an item says
 * which service it looks like (`like`) and how sure (`sure`: left, maybe, no; the least sure of its rows; a row of no
 * service at all: neither).
 *
 * @return array{listen: array<string, array>, svc: array<string, array>}
 */
function watchmanSvcLook(array $rows, array $paths): array
{
    $once = function (callable $fn): callable {
        $done = false;
        $v = null;
        return function () use (&$done, &$v, $fn) {
            if (!$done) {
                [$done, $v] = [true, $fn()];
            }
            return $v;
        };
    };
    $ctx = ['conf' => watchmanSvcConf($paths), 'proc' => (string) ($paths['proc'] ?? '/proc'), 'nfsd' => $once(fn () => watchmanSvcNfsd($paths)),
            'lockd' => $once(fn () => watchmanSvcLockd($paths)), 'vm' => $once(fn () => watchmanSvcVmAddrs($paths))];
    $main = [];
    foreach ($rows as $i => $row) {
        $rows[$i]['is'] = $is = watchmanSvcJudge($row, $ctx);
        if ($is !== null && $is[1] === 'yes' && in_array((int) $row['port'], WATCH_SVC_MAIN[$is[0]] ?? [(int) $row['port']], true)) {
            $main[$is[0]] = true;
        }
    }
    $svc = $rest = [];
    foreach ($rows as $row) {
        [$s, $sure] = $row['is'] ?? [null, null];
        if ($s === null || $sure !== 'yes' || !isset($main[$s])) {
            $rest[] = $s === null ? $row : ['is' => [$s, $sure === 'yes' ? 'maybe' : $sure]] + $row;     // a helper whose service isn't there (yet)
            continue;
        }
        $x = $svc[$s] ?? ['port' => null, 'ports' => [], 'progs' => [], 'addr' => [], 'keys' => []];
        $port = (int) $row['port'];
        if ($x['port'] === null || (in_array($port, WATCH_SVC_MAIN[$s] ?? [], true) && !in_array($x['port'], WATCH_SVC_MAIN[$s], true))) {
            $x['port'] = $port;
        }
        $put = function (string $k, int|string $v, int $max) use (&$x): void {
            if (!in_array($v, $x[$k], true) && count($x[$k]) < $max) {
                $x[$k][] = $v;
            }
        };
        $put('ports', $port, WATCH_SVC_MAX);
        $put('progs', $row['pids'] ? (string) $row['prog'] : ($port === 2049 ? 'nfsd' : 'lockd'), WATCH_LIST_MAX);
        $put('addr', $row['addr'], WATCH_LIST_MAX);
        $put('keys', watchmanListenKey($row), WATCH_SVC_MAX);
        if (!isset(WATCH_SVC_MAIN[$s])) {
            $put('keys', "tcp:$port", WATCH_SVC_MAX);       // a port Unraid's settings choose counts by its number, from the changing range too
        }
        $svc[$s] = $x;
    }
    foreach ($svc as $s => $x) {
        foreach (['ports', 'progs', 'addr', 'keys'] as $k) {
            sort($svc[$s][$k]);
        }
    }
    ksort($svc);
    return ['listen' => watchmanListenItems($rest), 'svc' => $svc];
}

/** The keys that make a service known (its main ports'): of what a round saw or an entry says */
function watchmanSvcMainKeys(string $svc, array $keys): array
{
    $main = array_map(fn (int $p): string => "tcp:$p", WATCH_SVC_MAIN[$svc] ?? []);
    return $main ?: array_values(array_filter($keys, fn ($k) => is_string($k) && str_starts_with($k, 'tcp:')));
}

/** … and the others of a service without helpers: «nginx:*», what an older version knows its port by when it is from the changing range */
function watchmanSvcOldKeys(string $svc, array $keys): array
{
    return isset(WATCH_SVC_MAIN[$svc]) ? [] : array_values(array_filter($keys, fn ($k) => is_string($k) && !str_starts_with($k, 'tcp:')));
}

/** Does an exception for a program («smbd may listen on changing ports») mean this service? By its main program only */
function watchmanSvcSameProg(array $e, string $prog): bool
{
    $s = watchmanSvcOf($e);
    return $s !== null && ($s === 'smb' ? $prog === 'smbd' : $s !== 'nfs' && in_array($prog, (array) ($e['p']['progs'] ?? []), true));
}

/** A service whose port Unraid's settings choose (Telnet, the web UI): each port of it is one you know or not */
function watchmanSvcMoves(array $e): bool
{
    return in_array(watchmanSvcOf($e), ['telnet', 'web'], true);
}

/** An entry's words for a service — `prog` and `port` for a version that doesn't know services */
function watchmanSvcParams(string $svc, array $x): array
{
    return ['prog' => WATCH_SVC_NAMES[$svc], 'port' => $x['port'], 'addr' => $x['addr'], 'key' => "svc:$svc", 'svc' => $svc,
            'progs' => $x['progs'], 'ports' => $x['ports'], 'keys' => $x['keys']];
}

/** The service an entry tells of, or null */
function watchmanSvcOf(array $e): ?string
{
    $s = ($e['kind'] ?? '') === 'listen_new' ? ($e['p']['svc'] ?? null) : null;
    return is_string($s) && isset(WATCH_SVC_NAMES[$s]) ? $s : null;
}

/**
 * Is an entry about what this key names? Its own key — or, for a service, the key of its main port as it was before 2.0.3:
 * an exception, an answer or a serious incident about «Port 2049» counts for NFS
 */
function watchmanSvcSameKey(array $e, string $key): bool
{
    if (($e['key'] ?? null) === $key) {
        return true;
    }
    $s = watchmanSvcOf($e);
    $main = $s === null ? [] : (watchmanSvcMoves($e) ? ['tcp:' . (int) ($e['p']['port'] ?? 0), ...watchmanSvcOldKeys($s, (array) ($e['p']['keys'] ?? []))] : watchmanSvcMainKeys($s, (array) ($e['p']['keys'] ?? [])));
    return str_starts_with($key, 'listen_new:') && in_array(substr($key, 11), $main, true);
}

/**
 * What listens against what is normal ($known: baseline host, its listen and listen_by) — $seen, $prev: this round's look and
 * the last one's; $first: his first look, all of it normal.
 *
 * @return list<?string>  the kinds of new entries
 */
function watchmanListenCompare(array &$known, array $seen, ?array $prev, array &$book, int $now, bool $first): array
{
    $svc = is_array($seen['svc'] ?? null) ? $seen['svc'] : [];
    $first = $first || !is_array($known['listen'] ?? null);
    $listen = $first ? [] : $known['listen'];
    $by = $first || !is_array($known['listen_by'] ?? null) ? [] : $known['listen_by'];
    $added = [];
    foreach ($svc as $s => $x) {
        $main = watchmanSvcMainKeys($s, $x['keys']);
        $mine = array_filter($main, fn ($k) => isset($listen[$k]) && !isset($by[$k]));       // main ports known by themselves
        if (!isset(WATCH_SVC_MAIN[$s])) {
            // its port is Unraid's setting: one never seen — it isn't the service you know any more; one it left unanswered goes
            if (array_diff_key(array_flip($main), $listen)) {
                unset($listen["svc:$s"]);
            }
            foreach (array_keys($by, $s, true) as $k) {
                if (!in_array($k, $x['keys'], true)) {
                    unset($listen[$k], $by[$k]);
                }
            }
        }
        $older = watchmanSvcOldKeys($s, $x['keys']);
        $ok = $first || isset($listen["svc:$s"]) || (isset(WATCH_SVC_MAIN[$s]) ? (bool) $mine : count($mine) === count($main))
            || (bool) array_filter($older, fn ($k) => isset($listen[$k]) && !isset($by[$k]));       // known to 2.0.2 by its program
        $door = $known['doors']['ssh'] ?? null;
        $sure = $ok || ($s === 'ssh' ? !empty($door['on']) && ($door['port'] ?? null) === $x['port'] : $s === 'vmnet');
        $old = [];                  // open entries of before 2.0.3 about its ports, and its own (that one first)
        foreach ($book as $i => $e) {
            if (($e['kind'] ?? '') === 'listen_new' && watchmanOpen($e) && ($e['key'] === "listen_new:svc:$s" || in_array(substr((string) $e['key'], 11), $x['keys'], true))) {
                $e['key'] === "listen_new:svc:$s" ? array_unshift($old, $i) : $old[] = $i;
            }
        }
        foreach ($x['keys'] as $k) {
            if (!isset($listen[$k])) {
                $by[$k] = $s;       // known only through its service
            }
            $listen[$k] = $now;
        }
        if ($ok || in_array($s, WATCH_SVC_QUIET, true)) {
            // (the same as a serious incident stays open; so does its own entry: a port it had meanwhile, still to answer)
            foreach (array_filter($old, fn ($i) => !isset($book[$i]['again']) && $book[$i]['key'] !== "listen_new:svc:$s") as $i) {
                $book[$i]['noted'] = $now;
                $book[$i]['by'] = 'svc';
            }
            if (!$ok && $s === 'vmnet' && !$old) {
                $e = watchmanEntry('listen_new', "listen_new:svc:$s", $now, watchmanSvcParams($s, $x));
                $book[] = ['noted' => $now, 'by' => 'vmnet'] + $e;
            }
            if ($sure) {
                $listen["svc:$s"] = $now;
                // you know it: its main port by itself too (an older version may forget the service) — never the quiet network's
                $by = $s === 'vmnet' ? $by : array_fill_keys($older, $s) + array_diff_key($by, array_flip($main));
            }
            continue;
        }
        // the port you don't know yet is the one to name
        foreach (isset(WATCH_SVC_MAIN[$s]) ? [] : array_intersect($main, array_keys($by, $s, true)) as $k) {
            $x['port'] = (int) substr($k, 4);
            break;
        }
        // new: one entry — the first of those already open becomes it (told once, told for all), the others end
        $keep = array_shift($old);
        if ($keep !== null) {
            foreach ($old as $i) {
                $book[$keep]['time'] = min((int) $book[$keep]['time'], (int) $book[$i]['time']);
                foreach (['told', 'muted', 'again', 'important', 'serious'] as $k) {
                    if (empty($book[$keep][$k]) && !empty($book[$i][$k])) {
                        $book[$keep][$k] = $book[$i][$k];
                    }
                }
                $book[$i]['noted'] = $now;
                $book[$i]['by'] = 'svc';
            }
            $book[$keep]['key'] = "listen_new:svc:$s";
        }
        $added[] = watchmanSet($book, 'listen_new', "listen_new:svc:$s", $now, watchmanSvcParams($s, $x));
    }
    foreach ($seen['listen'] as $key => $x) {
        $like = $x['like'] ?? null;
        $sure = $x['sure'] ?? null;
        // known — a key that is there only through its service: only what that service left running, or couldn't be told apart now
        if ($first || (isset($listen[$key]) && (!isset($by[$key]) || ($like === $by[$key] && $sure !== 'no')))) {
            $listen[$key] = $now;
            continue;
        }
        $open = (bool) array_filter($book, fn ($e) => ($e['key'] ?? '') === "listen_new:$key" && watchmanOpen($e));
        if ($like !== null && $sure !== 'no' && !$open && !isset($prev['listen'][$key])) {
            continue;               // can't be told apart now, or what a service left: one round's grace
        }
        $added[] = watchmanSet($book, 'listen_new', "listen_new:$key", $now, array_diff_key($x, ['like' => 1, 'sure' => 1]) + ['key' => (string) $key]);
    }
    foreach ($listen as $key => $t) {
        $there = isset($seen['listen'][$key]) || (str_starts_with((string) $key, 'svc:') && isset($svc[substr((string) $key, 4)]));
        if ($now - (int) $t > WATCH_FORGET && !$there) {
            unset($listen[$key], $by[$key]);
        }
    }
    $known['listen'] = $listen;
    $known['listen_by'] = $by;
    return $added;
}

/** «I know, thanks» on a listener or a service: known from now on, a service with its ports */
function watchmanListenAdopt(array &$b, array $p, int $now): void
{
    if (!is_string($p['key'] ?? null) || !is_array($b['host']['listen'] ?? null)) {
        return;
    }
    $b['host']['listen'][$p['key']] = $now;
    unset($b['host']['listen_by'][$p['key']]);
    $s = $p['svc'] ?? null;
    if (is_string($s) && isset(WATCH_SVC_NAMES[$s])) {
        foreach (array_filter((array) ($p['keys'] ?? []), 'is_string') as $k) {
            if (!isset($b['host']['listen'][$k])) {
                $b['host']['listen_by'][$k] = $s;
            }
            $b['host']['listen'][$k] = $now;
        }
        foreach (watchmanSvcMainKeys($s, (array) ($p['keys'] ?? [])) as $k) {
            unset($b['host']['listen_by'][$k]);
        }
    }
}

/** … taken back: his next round tells it again */
function watchmanListenUnadopt(array &$b, array $p): void
{
    $key = is_string($p['key'] ?? null) ? $p['key'] : '';
    $key = str_starts_with($key, 'listen_new:') ? substr($key, 11) : $key;
    unset($b['host']['listen'][$key], $b['host']['listen_by'][$key]);
    $s = str_starts_with($key, 'svc:') ? substr($key, 4) : '';
    if (isset(WATCH_SVC_NAMES[$s])) {
        $keys = array_filter((array) ($p['keys'] ?? []), 'is_string');
        foreach (watchmanSvcMainKeys($s, $keys) as $k) {
            if (isset($b['host']['listen'][$k])) {
                $b['host']['listen_by'][$k] = $s;       // its ports are there only through it again
            }
        }
    }
}

/** A service's name in words of $lang, with its port where Unraid's settings choose it ('' without $lang: the page writes it itself) */
function watchmanSvcName(array $p, ?string $lang): string
{
    if ($lang === null) {
        return '';
    }
    $name = officeNotifyText('watchman', "svc.{$p['svc']}", [], $lang);
    return in_array($p['svc'], ['telnet', 'web'], true) && is_int($p['port'] ?? null) ? officeNotifyText('watchman', 'svc_at', ['svc' => $name, 'port' => $p['port']], $lang) : $name;
}

/** What to do about a service, in words of $lang: in order — or where Unraid switches it off (adopt.listen_svc, the web UI: listen_web) */
function watchmanSvcHow(array $p, string $lang): string
{
    return officeNotifyText('watchman', $p['svc'] === 'web' ? 'adopt.listen_web' : 'adopt.listen_svc',
        ['where' => officeNotifyText('watchman', "svc_where.{$p['svc']}", [], $lang)], $lang);
}
