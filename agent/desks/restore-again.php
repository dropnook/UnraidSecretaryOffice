<?php
/**
 * Mr. Restori, what an app needs besides its data and its template (2.0.1): the Docker networks of its own (F35: Unraid sets a
 * container whose network isn't there to «None», without a word), and the facts to make a container again that came from no
 * template and no compose file (F39). Both from the app's package, which has the container as Docker described it.
 */
declare(strict_types=1);

/** Networks Docker has always; never something to make */
const RSA_NET_BUILTIN = ['bridge', 'host', 'none', 'default'];

/** A network's name as Docker takes it: it goes into a command the user copies */
const RSA_NET_RE = '/^[A-Za-z0-9][A-Za-z0-9_.-]{0,127}$/D';

/** Unraid makes these itself (Settings → Docker, one per interface; wg… by its VPN Manager) */
function rsaUnraidNet(string $net): bool
{
    return preg_match('/^(br|eth|bond|vhost|wlan|wg)\d+(\.\d+)?$/D', $net) === 1;
}

/** The network address of a gateway with its prefix length: 172.18.0.1, 16 → 172.18.0.0/16; null: no IPv4 */
function rsaSubnet(mixed $gateway, mixed $prefix): ?string
{
    $ip = is_string($gateway) && filter_var($gateway, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ? ip2long($gateway) : false;
    if ($ip === false || !is_int($prefix) || $prefix < 8 || $prefix > 30) {
        return null;
    }
    return long2ip($ip & (0xFFFFFFFF << (32 - $prefix)) & 0xFFFFFFFF) . "/$prefix";
}

/**
 * The networks of its own a container is in, from its package: name, address range as it was, a fixed address in it.
 *
 * @return list<array{name: string, subnet: ?string, gateway: ?string, fixed: ?string}>
 */
function rsaNets(array $inspect): array
{
    $out = [];
    $add = function (string $name, array $ep) use (&$out): void {
        if (!isset($out[$name]) && !in_array($name, RSA_NET_BUILTIN, true) && preg_match(RSA_NET_RE, $name) && !preg_match('/^[0-9a-f]{64}$/D', $name)) {
            $fixed = $ep['IPAMConfig']['IPv4Address'] ?? null;
            $subnet = rsaSubnet($ep['Gateway'] ?? null, $ep['IPPrefixLen'] ?? null);
            $out[$name] = ['name' => $name, 'subnet' => $subnet, 'gateway' => $subnet !== null ? $ep['Gateway'] : null,
                           'fixed' => is_string($fixed) && filter_var($fixed, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ? $fixed : null];
        }
    };
    foreach ((array) ($inspect['NetworkSettings']['Networks'] ?? []) as $name => $ep) {
        $add((string) $name, (array) $ep);
    }
    $add(rsStr($inspect['HostConfig']['NetworkMode'] ?? ''), []);            // (a stopped container's: its networks can be empty)
    return array_values($out);
}

/**
 * Who uses an address range here already, by the kernel's routes: `lan` — this server's own network (or another of its own, a VPN) —,
 * `docker` — another Docker network —, null: nobody. A container with a fixed address in the LAN's own range was in a
 * macvlan/ipvlan network somebody made; made again as an ordinary one, the server itself would get the router's address and a
 * second way into its LAN (the review of 2.0.1, R3).
 */
function rsaTaken(string $subnet): ?string
{
    [$net, $bits] = explode('/', $subnet) + [1 => '32'];
    $mask = (0xFFFFFFFF << (32 - (int) $bits)) & 0xFFFFFFFF;
    $by = null;
    foreach (array_slice(@file($GLOBALS['rs']['routes_file'] ?? '/proc/net/route', FILE_IGNORE_NEW_LINES) ?: [], 1) as $l) {
        $f = preg_split('/\s+/', trim($l)) ?: [];
        if (count($f) < 8 || !preg_match('/^[0-9A-F]{8}$/D', $f[1]) || !preg_match('/^[0-9A-F]{8}$/D', $f[7])) {
            continue;
        }
        $num = fn (string $hex): int => (int) (unpack('N', strrev((string) hex2bin($hex)))[1] ?? 0);
        $both = $num($f[7]) & $mask;
        if ($num($f[7]) === 0 || ($num($f[1]) & $both) !== ((int) ip2long($net) & $both)) {
            continue;                       // the way out to everywhere, or another range
        }
        $by = preg_match('/^(docker\d+|br-[0-9a-f]{12})$/D', $f[0]) ? ($by ?? 'docker') : 'lan';
    }
    return $by;
}

/**
 * The networks a compose stack only uses, as its own files say it (`external: true`, `network_mode:`): the stack makes every
 * other itself, with its own marks on it - one made by hand under that name before would stop it (the review, R4).
 * Read as text: the top level's `networks:`, each with its `name` and `external`. A name out of a variable ($…): `open`.
 *
 * @param list<string> $files the package's compose files, whole paths
 * @return array{names: array<string, true>, made: array<string, true>, open: bool}
 */
function rsaStackNets(array $files): array
{
    $defs = $modes = [];
    $bare = fn (string $v): string => trim((string) preg_replace('/\s+#.*$/', '', $v), " \t\"'");
    foreach ($files as $file) {
        $in = false;
        $deep = $prop = 0;
        $key = $under = '';
        foreach (preg_split('/\R/', !is_link($file) && is_file($file) ? (string) @file_get_contents($file, false, null, 0, 1 << 20) : '') ?: [] as $l) {
            if (trim($l) === '' || preg_match('/^\s*#/', $l)) {
                continue;
            }
            if (preg_match('/^\s+network_mode:\s*(.+)$/', $l, $m)) {
                $modes[$bare($m[1])] = true;
            }
            if (preg_match('/^\S/', $l)) {
                $in = preg_match('/^["\']?networks["\']?:\s*(#.*)?$/', $l) === 1;
                $deep = $prop = 0;
                continue;
            }
            if (!$in || !preg_match('/^( +)(["\']?[A-Za-z0-9_.-]+["\']?):(?:\s+(.*))?$/', $l, $m)) {
                continue;
            }
            [$at, $name, $value] = [strlen($m[1]), $bare($m[2]), $m[3] ?? ''];
            $deep = $deep ?: $at;
            if ($at <= $deep) {
                [$key, $under, $prop] = [$name, '', 0];
                $defs[$key] ??= ['name' => null, 'external' => false];
                if (preg_match('/^\{.*\bexternal["\']?:\s*["\']?(true|yes|on)\b/i', $value)) {
                    $defs[$key]['external'] = true;
                }
                if (preg_match('/^\{.*\bname["\']?:\s*([^,}]+)/', $value, $x)) {
                    $defs[$key]['name'] = $bare($x[1]);
                }
                continue;
            }
            $prop = $prop ?: $at;
            if ($at === $prop) {
                $under = $name;
                if ($name === 'external' && ($value === '' || $value[0] === '#' || $value[0] === '{' || preg_match('/^(true|yes|on)$/iD', $bare($value)))) {
                    $defs[$key]['external'] = true;
                }
            }
            if ($name === 'name' && ($at === $prop || $under === 'external')) {
                $defs[$key]['name'] = $bare($value);
            }
        }
    }
    $out = ['names' => $modes, 'made' => [], 'open' => false];
    foreach ($defs as $key => $d) {
        $name = $d['name'] ?? (string) $key;
        $out[$d['external'] ? 'names' : 'made'][$name] = true;
        $out['open'] = $out['open'] || ($d['external'] && str_contains($name, '$'));
    }
    return $out;
}

/** The networks of an app's containers without those its own compose stack makes (rsaStackNets()); no file of the stack in the package: all */
function rsaOwnNets(array $containers, string $dir, array $paths): array
{
    $yml = array_values(array_filter($paths, fn ($p) => preg_match('#^compose(-files)?/.+\.ya?ml$#D', $p) && !str_contains("/$p/", '/../')));
    if (!$yml) {
        return $containers;
    }
    $s = rsaStackNets(array_map(fn ($p) => "$dir/$p", $yml));
    foreach ($containers as &$c) {
        $c['nets'] = array_values(array_filter($c['nets'], fn ($n) => isset($s['names'][$n['name']]) || ($s['open'] && !isset($s['made'][$n['name']]))));
    }
    unset($c);
    return $containers;
}

/** The networks Docker has now; null: Docker doesn't run or answer. @return list<string>|null */
function rsaNetsHere(): ?array
{
    if (array_key_exists('nets_here', $GLOBALS['rs'] ?? [])) {
        return $GLOBALS['rs']['nets_here'];                                    // tests
    }
    [$exit, $out] = houseDocker(['network', 'ls', '--format', '{{.Name}}']);
    return $exit === 0 ? array_values(array_filter(array_map('trim', explode("\n", $out)), fn ($n) => $n !== '')) : null;
}

/**
 * The networks of their own the packages' apps need, once each: is it here (null: Docker didn't answer), who needs it, the
 * command. The address range goes into the command only when a container has a fixed address in it — else Docker picks a free
 * one here (the old one can be this LAN's). `taken`: that range is in use here (rsaTaken()) — then there is no command. One a
 * compose stack makes itself is never among them (rsaOwnNets()).
 *
 * @param list<array> $apps the packages (rsAppPackage())
 */
function rsaNetworks(array $apps): array
{
    $list = [];
    foreach ($apps as $a) {
        foreach ($a['containers'] ?? [] as $c) {
            foreach ($c['nets'] ?? [] as $n) {
                $x = $list[$n['name']] ?? ['name' => $n['name'], 'here' => null, 'unraid' => rsaUnraidNet($n['name']), 'subnet' => null, 'gateway' => null, 'fixed' => false, 'apps' => [], 'containers' => []];
                $x['subnet'] ??= $n['subnet'];
                $x['gateway'] ??= $n['gateway'];
                $x['fixed'] = $x['fixed'] || $n['fixed'] !== null;
                $x['apps'][$a['id']] = $a['id'];
                $x['containers'][$c['name']] = $c['name'];
                $list[$n['name']] = $x;
            }
        }
    }
    if (!$list) {
        return ['known' => true, 'keep' => true, 'list' => []];
    }
    $here = rsaNetsHere();
    ksort($list, SORT_NATURAL | SORT_FLAG_CASE);
    foreach ($list as &$x) {
        $x['here'] = $here === null ? null : in_array($x['name'], $here, true);
        $taken = $x['unraid'] || !$x['fixed'] || $x['subnet'] === null ? null : rsaTaken($x['subnet']);
        $x['taken'] = $taken === 'docker' && $x['here'] === true ? null : $taken;          // (here already: the range is its own)
        $x['command'] = $x['unraid'] || $x['taken'] !== null ? null : 'docker network create ' . ($x['fixed'] && $x['subnet'] !== null ? "--subnet {$x['subnet']} --gateway {$x['gateway']} " : '') . $x['name'];
        $x['apps'] = array_values($x['apps']);
        $x['containers'] = array_values($x['containers']);
        unset($x['gateway']);
    }
    unset($x);
    return ['known' => $here !== null, 'keep' => (readCfg($GLOBALS['rs']['docker_cfg'] ?? '/boot/config/docker.cfg')['DOCKER_USER_NETWORKS'] ?? '') === 'preserve', 'list' => array_values($list)];
}

/** The plan's warnings: a network of its own this app needs and Docker here hasn't — before the template and «Apply» */
function rsaNetNotes(array $pkg): array
{
    $nets = rsaNetworks([$pkg]);
    $out = [];
    foreach ($nets['list'] as $n) {
        if ($n['here'] === false) {
            $out[] = ['key' => $n['unraid'] ? 'note.net_unraid' : ($n['taken'] === null ? 'note.net_missing' : "note.net_{$n['taken']}"), 'warn' => true,
                      'params' => ['net' => $n['name'], 'names' => implode(', ', $n['containers'])] + ($n['unraid'] ? [] : ($n['taken'] === null ? ['command' => $n['command']] : ['subnet' => $n['subnet']]))];
        }
    }
    return $out;
}

/**
 * What the package knows to make a container again: image, folders, ports, networks, how it restarts, devices — and the
 * variables' names only. Their values stay in the package (a password would stand on the page); so does a start command of its own.
 */
function rsaFacts(array $c): array
{
    $i = (array) ($c['inspect'] ?? []);
    $h = (array) ($i['HostConfig'] ?? []);
    $text = fn (mixed $x, int $max = 400): string => mb_substr((string) preg_replace('/[\x00-\x1f\x7f]+/', ' ', rsStr($x)), 0, $max);
    $folders = [];
    foreach ((array) ($i['Mounts'] ?? []) as $m) {
        if (is_array($m) && rsStr($m['Destination'] ?? '') !== '') {
            $volume = ($m['Type'] ?? '') === 'volume';
            $folders[] = ['from' => $text($volume ? ($m['Name'] ?? '') : ($m['Source'] ?? '')), 'to' => $text($m['Destination']), 'ro' => empty($m['RW']), 'volume' => $volume];
        }
    }
    $ports = [];
    foreach ((array) ($h['PortBindings'] ?? []) as $in => $list) {
        foreach ((array) $list as $p) {
            $ip = $text($p['HostIp'] ?? '', 64);
            $ports[] = ($ip !== '' && $ip !== '0.0.0.0' && $ip !== '::' ? "$ip:" : '') . $text($p['HostPort'] ?? '', 16) . ' → ' . $text((string) $in, 16);
        }
    }
    $vars = [];
    foreach ((array) ($i['Config']['Env'] ?? []) as $e) {
        $name = is_string($e) ? explode('=', $e, 2)[0] : '';
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_.-]{0,127}$/D', $name) && $name !== 'PATH') {
            $vars[] = $name;
        }
    }
    $devices = array_values(array_filter(array_map(fn ($d) => is_array($d) ? $text($d['PathOnHost'] ?? '') : '', (array) ($h['Devices'] ?? [])), fn ($d) => $d !== ''));
    $mode = rsStr($h['NetworkMode'] ?? '');
    return ['folders' => array_slice($folders, 0, 60), 'ports' => array_slice(array_values(array_unique($ports)), 0, 60), 'vars' => array_slice($vars, 0, 120), 'devices' => array_slice($devices, 0, 20),
            'networks' => array_column(rsaNets($i), 'name') ?: [$text(in_array($mode, ['', 'default'], true) ? 'bridge' : (str_starts_with($mode, 'container:') ? 'container' : $mode), 128)],
            'restart' => $text($h['RestartPolicy']['Name'] ?? '', 32), 'privileged' => !empty($h['Privileged'])];
}

/** The containers of a package that came from no template and no compose file: their data comes back, they don't. @return list<string> */
function rsaByHand(array $pkg): array
{
    return !empty($pkg['compose']['files']) ? [] : array_values(array_map(fn ($c) => $c['name'], array_filter($pkg['containers'] ?? [], fn ($c) => isset($c['again']))));
}

/** … said in a plan that brings the app's data back, while such a container isn't here ($now: rsContainersNow(); null: not known) */
function rsaByHandNote(array $pkg, ?array $now): ?array
{
    $names = array_values(array_filter(rsaByHand($pkg), fn ($n) => $now === null || !isset($now[$n])));
    return $names ? ['key' => 'note.by_hand', 'warn' => true, 'params' => ['n' => count($names), 'names' => implode(', ', $names), 'app' => $pkg['name']]] : null;
}
