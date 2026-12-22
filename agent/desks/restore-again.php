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
 * one here (the old one can be this LAN's). One a compose stack makes itself (<project>_…, its files are in the package) never.
 *
 * @param list<array> $apps the packages (rsAppPackage())
 */
function rsaNetworks(array $apps): array
{
    $list = [];
    foreach ($apps as $a) {
        $own = !empty($a['compose']['files']) ? ($a['compose']['project'] ?? '') : '';
        foreach ($a['containers'] ?? [] as $c) {
            foreach ($c['nets'] ?? [] as $n) {
                if ($own !== '' && str_starts_with($n['name'], "{$own}_")) {
                    continue;
                }
                $x = &$list[$n['name']];
                $x ??= ['name' => $n['name'], 'here' => null, 'unraid' => rsaUnraidNet($n['name']), 'subnet' => null, 'gateway' => null, 'fixed' => false, 'apps' => [], 'containers' => []];
                $x['subnet'] ??= $n['subnet'];
                $x['gateway'] ??= $n['gateway'];
                $x['fixed'] = $x['fixed'] || $n['fixed'] !== null;
                $x['apps'][$a['id']] = $a['id'];
                $x['containers'][$c['name']] = $c['name'];
                unset($x);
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
        $x['command'] = $x['unraid'] ? null : 'docker network create ' . ($x['fixed'] && $x['subnet'] !== null ? "--subnet {$x['subnet']} --gateway {$x['gateway']} " : '') . $x['name'];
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
            $out[] = ['key' => $n['unraid'] ? 'note.net_unraid' : 'note.net_missing', 'warn' => true, 'params' => ['net' => $n['name'], 'names' => implode(', ', $n['containers'])] + ($n['unraid'] ? [] : ['command' => $n['command']])];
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
