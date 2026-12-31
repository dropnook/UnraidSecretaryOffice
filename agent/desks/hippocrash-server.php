<?php
declare(strict_types=1);

/*
 * Dr. Hippocrash: the server itself — mainboard, CPU, memory and the cards in it, in words (desk.js: state.server). Read, never tested: from /sys, /proc and what the BIOS
 * wrote down (dmidecode, out of RAM). Nothing is asked of a card or a disk; one that saves power is left asleep, its link isn't read (the kernel would wake it for that).
 * What goes wrong in it — memory errors, machine checks, PCIe errors, hours of heat, known faults of a CPU — counts and tells the Night Watchman (watchman-hw.php,
 * watchman-heat.php); here stands how it is built and how fast it runs. Only two things are called noticeable (HIPPO_SERVER_ODD). Speeds are none of them: what a chip or a port says it
 * could do is not how its card or slot is wired, and memory runs as fast as the CPU lets it — a slower one is said, with what it may come from, never as a fault.
 */

const HIPPO_SERVER_ODD = ['battery', 'hot'];
const HIPPO_BATTERY    = 2700;                       // mV: below it the board's battery is weak — nine tenths of its 3 V, the lower limit lm_sensors' own sensors3.conf sets for Vbat
const HIPPO_BATTERY_AT = [2000, 3900];               // mV: anything else is no reading of a battery (none in it, a wire that hangs loose, a chip that isn't wired to it)
const HIPPO_BRAKED     = 60000;                      // ms the CPU braked itself for the heat: less than that, or than a minute a day, is a short peak every fast CPU has
const HIPPO_RAM_SLOW   = [0.55, 0.9];                // of what the modules can: up to the first the BIOS says the clock instead of the transfers (DDR3: 800 of 1600), up to the second it is slower
const HIPPO_LANE       = [2 => ['1.0', 0.25], 5 => ['2.0', 0.5], 8 => ['3.0', 0.985], 16 => ['4.0', 1.969], 32 => ['5.0', 3.938], 64 => ['6.0', 7.563]];      // GT/s (whole): PCIe's version, GB/s a lane
const HIPPO_CARDS      = ['0108' => 'nvme', '0100' => 'disk', '0104' => 'disk', '0106' => 'disk', '0107' => 'disk', '0200' => 'net', '0207' => 'net', '0300' => 'gpu', '0302' => 'gpu'];
const HIPPO_CARDS_MAX  = 48;
const HIPPO_HDD_READS  = 0.25;                       // GB/s a big hard disk reads at its fast end; all at once in a parity check
const HIPPO_USABLE     = 0.85;                       // of a link's speed arrives as data
const HIPPO_NO_NAME    = '/^(to be filled|default string|not specified|not available|system (manufacturer|product)|unknown|none|n\/?a|o\.?e\.?m\.?|x\.x|0+)\b/i';

/** Where it is read. The tests' own, or none: then there is nothing about the server */
function hippoServerPaths(): array
{
    return ['dmi' => '/sys/class/dmi/id', 'pci' => '/sys/bus/pci/devices', 'pci_ids' => '/usr/share/hwdata/pci.ids', 'cpuinfo' => '/proc/cpuinfo', 'cpus' => '/sys/devices/system/cpu', 'hwmon' => '/sys/class/hwmon',
        'meminfo' => '/proc/meminfo', 'uptime' => '/proc/uptime', 'block' => '/sys/class/block', 'memtest' => '/boot/memtest', 'dmidecode' => bin('dmidecode') ?? 'dmidecode'];
}

/**
 * The server. virtual: a virtual machine — board, modules and cards are the host's, so only what it was given ·
 * board: {name, bios, date (Y-m-d), battery (V), low} · cpu: {name, cores, threads, temp, hot, max, braked: {n, s}|null, long} ·
 * ram: {bytes, type, modules, slots (what is soldered on is none), speed, can (MT/s), ecc: true|false|null, slow, test: the boot menu has one} ·
 * cards: hippoCards() · odd: what is noticeable (HIPPO_SERVER_ODD) · each part null when the server doesn't say
 *
 * @param array<string, array<string, mixed>> $disks disks.ini and the disks without a place, by name
 */
function hippoServer(array $paths, array $disks): ?array
{
    $p = $paths['server'] ?? null;
    if (!is_array($p)) {
        return null;
    }
    $info = (string) @file_get_contents($p['cpuinfo'], false, null, 0, 4 << 20);
    $virtual = preg_match('/^flags\s*:.*\bhypervisor\b/m', $info) === 1;
    $board = $virtual ? null : hippoMainboard($p);
    $cpu = hippoCpu($p, $info, $virtual);
    $ram = hippoRam($p, $virtual);
    $cards = $virtual ? [] : hippoCards($p, $disks);
    $odd = array_keys(array_filter(['battery' => $board['low'] ?? false, 'hot' => $cpu['long'] ?? false]));
    return ['virtual' => $virtual, 'board' => $board, 'cpu' => $cpu, 'ram' => $ram, 'cards' => $cards, 'odd' => $odd];
}

/** One line of a file, plain and short; '' for what a maker left standing («Default string») */
function hippoWord(string $file, int $max = 60): string
{
    $s = trim((string) preg_replace('/[^\x20-\x7E]+|\s+/', ' ', (string) @file_get_contents($file, false, null, 0, 512)));
    return preg_match(HIPPO_NO_NAME, $s) === 1 ? '' : substr($s, 0, $max);
}

function hippoNumber(string $file): ?int
{
    $s = @file_get_contents($file, false, null, 0, 32);
    return is_string($s) && preg_match('/^\s*(-?\d{1,15})\s*$/D', $s, $m) ? (int) $m[1] : null;
}

/** «Gigabyte Technology Co., Ltd.» is Gigabyte to everybody */
function hippoMaker(string $s): string
{
    $s = (string) preg_replace('/[\s,]+(technology|technologies|electronics|computer|semiconductor|international|systems|co|ltd|inc|corp|corporation|gmbh|limited|llc)\b\.?.*$/i', '', $s);
    return trim($s, ' ,.');
}

/** A maker and its product, the maker said once */
function hippoNamed(string $maker, string $what): string
{
    $maker = hippoMaker($maker);
    return trim($maker === '' || stripos($what, $maker) === 0 ? $what : "$maker $what");
}

function hippoMainboard(array $p): ?array
{
    $name = hippoNamed(hippoWord("{$p['dmi']}/board_vendor"), hippoWord("{$p['dmi']}/board_name"));
    $bios = hippoWord("{$p['dmi']}/bios_version", 40);
    $date = preg_match('#^(\d\d)/(\d\d)/(\d{4})$#D', hippoWord("{$p['dmi']}/bios_date"), $m) && checkdate((int) $m[1], (int) $m[2], (int) $m[3]) ? "$m[3]-$m[1]-$m[2]" : null;
    $mv = null;
    foreach (glob("{$p['hwmon']}/hwmon*/in*_label") ?: [] as $label) {
        if (strcasecmp(hippoWord($label), 'Vbat') === 0) {
            $v = hippoNumber(substr($label, 0, -6) . '_input');
            // a board may have two such chips, and only one of them is wired to the battery
            $mv = $v !== null && $v >= HIPPO_BATTERY_AT[0] && $v <= HIPPO_BATTERY_AT[1] ? max($v, $mv ?? 0) : $mv;
        }
    }
    return $name === '' && $bios === '' && $mv === null ? null : ['name' => $name, 'bios' => $bios, 'date' => $date, 'battery' => $mv === null ? null : round($mv / 1000, 2), 'low' => $mv !== null && $mv < HIPPO_BATTERY];
}

function hippoCpu(array $p, string $info, bool $virtual): ?array
{
    if (!preg_match('/^model name\s*:\s*(.+)$/m', $info, $m)) {
        return null;
    }
    $name = trim((string) preg_replace(['/\((R|TM|C)\)/i', '/\s+@.*$|\s+CPU\b/', '/\s+\S+-Cores?\b/i', '/\s+Processor\b|\s+with Radeon.*$/i', '/[^\x20-\x7E]+|\s+/'], ['', '', '', '', ' '], $m[1]));
    $cores = $seats = [];
    $threads = 0;
    foreach (preg_split('/\n\s*\n/', trim($info)) ?: [] as $one) {
        if (preg_match('/^processor\s*:/m', $one)) {
            $threads++;
            $seat = preg_match('/^physical id\s*:\s*(\d+)/m', $one, $s) ? $s[1] : '0';
            $seats[$seat] = 1;
            $cores[$seat . ':' . (preg_match('/^core id\s*:\s*(\d+)/m', $one, $c) ? $c[1] : "t$threads")] = 1;
        }
    }
    $out = ['name' => substr($name, 0, 60), 'seats' => count($seats), 'cores' => count($cores), 'threads' => $threads, 'temp' => null, 'hot' => null, 'max' => null, 'braked' => null, 'long' => false];
    if ($virtual) {
        return $out;
    }
    $milli = fn (string $file): ?int => ($v = hippoNumber($file)) !== null && $v > 0 && $v < 150000 ? intdiv($v, 1000) : null;
    foreach (glob("{$p['hwmon']}/hwmon*") ?: [] as $h) {
        $driver = hippoWord("$h/name");
        if (!in_array($driver, ['coretemp', 'k10temp'], true)) {
            continue;
        }
        // AMD's Tctl (temp1) is what the fans go by, on some up to 27 °C above the truth: Tdie where it is, as the Night Watchman has it
        $die = $driver === 'k10temp' ? array_values(array_filter(glob("$h/temp*_label") ?: [], fn (string $l): bool => hippoWord($l) === 'Tdie'))[0] ?? null : null;
        if (($t = $milli($die === null ? "$h/temp1_input" : substr($die, 0, -6) . '_input')) === null || $t <= ($out['temp'] ?? 0)) {
            continue;
        }
        // Intel's own two limits: where every fan should run, and where the CPU brakes itself. AMD's driver has a fixed 70 °C that is none of the CPU's
        [$out['temp'], $out['hot'], $out['max']] = [$t, $driver === 'coretemp' ? $milli("$h/temp1_max") : null, $milli("$h/temp1_crit")];
    }
    $n = $ms = null;
    foreach (glob("{$p['cpus']}/cpu[0-9]*/thermal_throttle") ?: [] as $d) {
        foreach (['core', 'package'] as $who) {
            $n = max($n ?? 0, hippoNumber("$d/{$who}_throttle_count") ?? 0);
            $ms = max($ms ?? 0, hippoNumber("$d/{$who}_throttle_total_time_ms") ?? 0);
        }
    }
    if ($n !== null) {
        $up = (float) @file_get_contents($p['uptime'], false, null, 0, 32);
        $out['braked'] = ['n' => $n, 's' => (int) round($ms / 1000)];
        $out['long'] = $ms >= HIPPO_BRAKED && $ms >= $up * 1000 / 1440;
    }
    return $out;
}

function hippoRam(array $p, bool $virtual): ?array
{
    $kb = preg_match('/^MemTotal:\s*(\d{1,15}) kB/m', (string) @file_get_contents($p['meminfo'], false, null, 0, 4096), $m) ? (int) $m[1] : 0;
    $out = ['bytes' => $kb * 1024, 'type' => '', 'modules' => 0, 'slots' => 0, 'speed' => null, 'can' => null, 'ecc' => null, 'slow' => false, 'test' => !$virtual && is_file($p['memtest'])];
    if ($virtual) {
        return $kb > 0 ? $out : null;
    }
    [$exit, $text] = run([$p['dmidecode'], '-q', '-t', '16,17'], 10, 1 << 18);
    $sum = 0;
    $ecc = [];
    $wide = true;
    foreach ($exit === 0 ? preg_split('/\n\s*\n/', trim($text)) ?: [] : [] as $one) {
        $say = fn (string $k): string => preg_match('/^\s+' . preg_quote($k, '/') . ':\s*(.+?)\s*$/m', $one, $x) ? $x[1] : '';
        if (preg_match('/^Physical Memory Array/m', $one) && $say('Use') === 'System Memory') {
            $ecc[] = $say('Error Correction Type');
        } elseif (preg_match('/^Memory Device$/m', $one) && $say('Type') !== 'Flash') {        // that is the chip the BIOS lies in
            $fixed = $say('Form Factor') === 'Row Of Chips' || str_starts_with($say('Type'), 'LPDDR');       // soldered on
            $out['slots'] += $fixed ? 0 : 1;
            if (preg_match('/^(\d{1,7}) ([KMGT])i?B$/D', $say('Size'), $x)) {
                $out['modules'] += $fixed ? 0 : 1;
                $wide = $wide && !((int) $say('Total Width') > 0 && (int) $say('Total Width') <= (int) $say('Data Width'));
                $sum += (int) $x[1] * 1024 ** (1 + (int) strpos('KMGT', $x[2]));
                $out['type'] = preg_match('/^(LP)?DDR\d?X?$/D', $say('Type')) ? $say('Type') : $out['type'];
                foreach (['can' => 'Speed', 'speed' => 'Configured Memory Speed'] as $k => $word) {
                    if (preg_match('#^(\d{2,6}) (MT/s|MHz)$#D', $say($word), $x)) {
                        $out[$k] = min($out[$k] ?? PHP_INT_MAX, (int) $x[1]);
                    }
                }
            }
        }
    }
    $out['bytes'] = $sum >= $kb * 1024 ? $sum : $out['bytes'];
    $out['ecc'] = !$ecc || preg_grep('/^(None|.*ECC)$/D', $ecc) !== $ecc ? null : $ecc[0] !== 'None';
    $out['ecc'] = $out['ecc'] === true && !$wide ? null : $out['ecc'];            // the BIOS says so, but the modules have no bits for it
    if ($out['speed'] !== null && $out['can'] !== null && $out['speed'] <= $out['can'] * HIPPO_RAM_SLOW[0]) {
        $out['speed'] = null;
    }
    $out['slow'] = $out['speed'] !== null && $out['can'] !== null && $out['speed'] < $out['can'] * HIPPO_RAM_SLOW[1];
    return $out['bytes'] > 0 ? $out : null;
}

/** A link as the kernel says it: [GT/s, lanes], null when there is none or it isn't known */
function hippoLink(string $dir, string $which): ?array
{
    $s = (int) (float) hippoWord("$dir/{$which}_link_speed", 20);
    $w = hippoNumber("$dir/{$which}_link_width") ?? 0;
    return isset(HIPPO_LANE[$s]) && $w >= 1 && $w <= 32 ? [$s, $w] : null;
}

/** … in GB/s */
function hippoLinkSpeed(array $link): float
{
    return HIPPO_LANE[$link[0]][1] * $link[1];
}

/** … for the page: {gen: '4.0', width, speed: GB/s} */
function hippoLinkSaid(?array $link): ?array
{
    return $link === null ? null : ['gen' => HIPPO_LANE[$link[0]][0], 'width' => $link[1], 'speed' => round(hippoLinkSpeed($link), 1)];
}

/**
 * The cards and controllers that carry disks, a network or a picture, each: id (its address), kind: nvme|disk|net|gpu, name, disks: Unraid's names for what hangs on it ·
 * now, can (the card), slot (the way to it, with this card in it): hippoLinkSaid()|null · tight: hard disks that together may read more than its link carries — {n, need, have} GB/s, or null ·
 * built: part of the CPU or the board · why: ok | slot — the slot carries less than the card can — | below — less than both say they can, which often is how they are wired — |
 * asleep — it saves power, not read — | null: not known, as of one in a case outside (Thunderbolt). A graphics card and a network card take their link down by themselves: of them a lower speed says nothing
 */
function hippoCards(array $p, array $disks): array
{
    $on = $taken = [];
    // the flash of a server that starts from a pool lies on that pool's disk: named once, as the pool
    uasort($disks, fn (array $a, array $b): int => (($a['type'] ?? '') === 'Flash') <=> (($b['type'] ?? '') === 'Flash'));
    foreach ($disks as $name => $d) {
        $dev = basename((string) ($d['device'] ?? ''));
        if ($dev !== '' && !isset($taken[$dev]) && preg_match_all('#/([0-9a-f]{4,8}:[0-9a-f]{2}:[0-9a-f]{2}\.[0-7])(?=/)#', (string) @realpath("{$p['block']}/$dev"), $m)) {
            $on[end($m[1])][(string) $name] = ($d['rotational'] ?? '') === '1';
            $taken[$dev] = true;
        }
    }
    $out = $seen = [];
    foreach (glob("{$p['pci']}/*") ?: [] as $link) {
        $dir = (string) realpath($link);
        $kind = HIPPO_CARDS[substr(hippoWord("$dir/class", 12), 2, 4)] ?? null;
        $id = basename($link);
        if ($kind === null || count($out) >= HIPPO_CARDS_MAX || file_exists("$dir/physfn")) {        // physfn: a share of a card, made for a virtual machine
            continue;
        }
        $names = array_map('strval', array_keys($on[$id] ?? []));
        $built = !hippoPort(dirname($dir));
        $own = match (true) {
            $built                                                                             => 'none',
            hippoWord("$dir/power/runtime_status", 20) === 'suspended'                         => 'asleep',
            hippoWord("$dir/removable", 20) === 'removable' || hippoLink($dir, 'max') === null => 'none',
            default                                                                            => 'link',
        };
        if ($own === 'none' && !$names) {
            continue;                                // built into the CPU or the board, and nothing hangs on it
        }
        $what = [$kind, hippoWord("$dir/vendor"), hippoWord("$dir/device")];
        // one card with several ports is one card
        $same = implode(' ', [preg_replace('/\.\d$/', '', $id), ...$what]);
        if (isset($seen[$same])) {
            $one = &$out[$seen[$same]];
            $one['disks'] = [...$one['disks'], ...$names];
            if ($one['why'] === 'asleep' && $own !== 'asleep') {
                $one = ($own === 'link' ? hippoCardLink($dir, $kind, count(array_filter($on[$id] ?? []))) : ['why' => null]) + $one;          // one port sleeps, the card doesn't
            }
            unset($one);
            continue;
        }
        $seen[$same] = count($out);
        $c = ['id' => $id, 'kind' => $kind, 'name' => hippoCardName($p, $dir, ...$what), 'disks' => $names, 'now' => null, 'can' => null, 'slot' => null, 'tight' => null, 'built' => $built, 'why' => $own === 'asleep' ? 'asleep' : null];
        if ($own === 'link') {
            $c = hippoCardLink($dir, $kind, count(array_filter($on[$id] ?? []))) + $c;
        }
        $out[] = $c;
    }
    $order = ['below' => 0, 'slot' => 1];
    usort($out, fn (array $a, array $b): int => [$order[$a['why']] ?? 2, array_search($a['kind'], ['nvme', 'disk', 'net', 'gpu'], true), $a['id']] <=> [$order[$b['why']] ?? 2, array_search($b['kind'], ['nvme', 'disk', 'net', 'gpu'], true), $b['id']]);
    return $out;
}

/** Is it a device of its own on the way — a slot, a switch — and not the CPU's or the board's own bus? */
function hippoPort(string $dir): bool
{
    return preg_match('/^[0-9a-f]{4,8}:[0-9a-f]{2}:[0-9a-f]{2}\.[0-7]$/D', basename($dir)) === 1;
}

/** How a card is connected (hippoCards()): its own link, and the narrowest place on the way up to the CPU */
function hippoCardLink(string $dir, string $kind, int $hdds): array
{
    // a graphics card behind a switch: often its own (Radeon, Arc), and what stands inside it — ×16, or 2.5 GT/s ×1 — says nothing about the slot
    if ($kind === 'gpu' && hippoPort(dirname($dir, 2))) {
        return ['now' => null, 'can' => null, 'slot' => null, 'tight' => null, 'why' => null];
    }
    $can = hippoLink($dir, 'max');
    $now = hippoLink($dir, 'current');
    $own = $way = null;
    for ($child = $dir; ; $child = $port) {
        $port = dirname($child);
        $below = hippoLink($child, 'max');
        $above = hippoPort($port) ? hippoLink($port, 'max') : null;
        if ($below === null || $above === null) {
            break;
        }
        $hop = [min($below[0], $above[0]), min($below[1], $above[1])];
        $own ??= $hop;
        $way = $way === null || hippoLinkSpeed($hop) < hippoLinkSpeed($way) ? $hop : $way;
    }
    $less = fn (?array $a, ?array $b): bool => $a !== null && $b !== null && hippoLinkSpeed($a) < hippoLinkSpeed($b) * 0.95;
    $why = match (true) {
        $now === null                                                                                       => null,
        in_array($kind, ['nvme', 'disk'], true) && $less($now, $own), $own !== null && $now[1] < $own[1]    => 'below',
        $less($way, $can)                                                                                   => 'slot',
        default                                                                                             => 'ok',
    };
    if ($why === 'below' && in_array($kind, ['net', 'gpu'], true)) {
        $now[0] = $own[0];                           // its lanes count; the speed it takes back up when it has work
    }
    $have = $now === null ? 0 : hippoLinkSpeed($less($way, $now) ? $way : $now) * HIPPO_USABLE;
    $need = $hdds * HIPPO_HDD_READS;
    return ['now' => hippoLinkSaid($now), 'can' => hippoLinkSaid($can), 'slot' => hippoLinkSaid($way), 'why' => $why, 'tight' => $kind === 'disk' && $now !== null && $need > $have ? ['n' => $hdds, 'need' => round($need, 1), 'have' => round($have, 1)] : null];
}

/** A card's name: an NVMe's own word, else the list of PCI names Unraid brings along (never lspci: it reads each card, and wakes those that sleep) */
function hippoCardName(array $p, string $dir, string $kind, string $vendor, string $device): string
{
    foreach ($kind === 'nvme' ? glob("$dir/nvme/nvme*/model") ?: [] : [] as $f) {
        if (($s = hippoWord($f)) !== '') {
            return $s;
        }
    }
    static $lists = [];
    $list = $lists[$p['pci_ids']] ??= "\n" . (string) @file_get_contents($p['pci_ids'], false, null, 0, 8 << 20);
    [$v, $d] = [strtolower(substr($vendor, 2)), strtolower(substr($device, 2))];
    if (!preg_match('/^[0-9a-f]{4}$/D', $v) || !preg_match('/^[0-9a-f]{4}$/D', $d) || ($at = strpos($list, "\n$v  ")) === false) {
        return '';
    }
    $end = preg_match('/\n[0-9a-fC]/', $list, $m, PREG_OFFSET_CAPTURE, $at + 1) ? $m[0][1] : strlen($list);
    $part = substr($list, $at + 1, $end - $at);
    $maker = substr($part, 6, (int) strpos($part, "\n") - 6);
    $what = preg_match("/\n\t$d  ([^\n]+)/", $part, $m) ? $m[1] : '';
    // «GB203 [GeForce RTX 5070 Ti]»: the name in the shop is the one in brackets
    $what = $kind === 'gpu' && preg_match('/\[([^\]]+)\]/', $what, $m) ? $m[1] : (string) preg_replace('/\s*\[[^\]]*\]/', '', $what);
    return substr((string) preg_replace('/[^\x20-\x7E]+/', ' ', hippoNamed($maker, $what)), 0, 80);
}
