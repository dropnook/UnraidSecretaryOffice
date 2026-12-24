<?php
declare(strict_types=1);

/*
 * Dr. Hippocrash's demo states (tests/ui/demo/hippocrash*.json, and tests/ui/states/hippocrash.json for the click test): an invented family server,
 * judged by the desk's own code — so a picture never shows what the code wouldn't say. On a test server, in a copy of the repository:
 *
 *   php tools/hippocrash/demo-states.php        writes them into the copy; the names on its screen
 *
 * Nothing of the server is read: disks.ini, var.ini, ZFS' and SMART's words are made up in a folder of its own.
 */

$repo = dirname(__DIR__, 2);
$tmp = sys_get_temp_dir() . '/hippo-demo-' . getmypid();
foreach (['data', 'run'] as $d) {
    @mkdir("$tmp/$d", 0700, true);
}
putenv("OFFICE_DATA_DIR=$tmp/data");
putenv("OFFICE_RUN_DIR=$tmp/run");
date_default_timezone_set('Europe/Zurich');
define('AGENT_LIBRARY_ONLY', 1);
define('OFFICE_WEB', "$repo/public");
require "$repo/agent/agent.php";
require "$repo/tests/diskstate-tests.php";
require "$repo/tests/hippocrash-tests.php";

const TB = 976562500;                      // a TB as disks are sold, in Unraid's KB
$now = strtotime('2026-12-24 15:00:00');
$at = fn (string $t): int => (int) strtotime("2026-12-24 $t");

$disk = fn (string $name, string $dev, string $id, int $tb, array $more = []): array => $more + ['name' => $name, 'device' => $dev, 'id' => $id, 'idSb' => $id, 'size' => (string) ($tb * TB), 'rotational' => '1',
    'spundown' => '0', 'status' => 'DISK_OK', 'numErrors' => '0', 'type' => 'Data', 'deviceSb' => "{$dev}1", 'fsType' => 'xfs', 'fsStatus' => 'Mounted', 'luksState' => '0', 'uuid' => ''];
$parity = fn (string $name, string $dev, string $id, int $tb, array $more = []): array => $more + ['name' => $name, 'device' => $dev, 'id' => $id, 'idSb' => $id, 'size' => (string) ($tb * TB), 'rotational' => '1',
    'spundown' => '0', 'status' => 'DISK_OK', 'numErrors' => '0', 'type' => 'Parity'];
$ssd = ['rotational' => '0', 'type' => 'Cache', 'fsType' => 'zfs'];
$second = function (array $d): array { return array_diff_key($d, ['fsStatus' => 1, 'fsType' => 1, 'uuid' => 1]); };

$home = [
    'parity' => $parity('parity', 'sdb', 'DEMO-HDD-14TB-P001', 14),
    'disk1' => $disk('disk1', 'sdc', 'DEMO-HDD-8TB-D001', 8),
    'disk2' => $disk('disk2', 'sdd', 'DEMO-HDD-8TB-D002', 8),
    'disk3' => $disk('disk3', 'sde', 'DEMO-HDD-12TB-D003', 12),
    'cache' => $disk('cache', 'nvme0n1', 'DEMO-NVME-2TB-C001', 2, $ssd + ['uuid' => '11', 'fsSize' => (string) (2 * TB)]),
    'cache2' => $second($disk('cache2', 'nvme1n1', 'DEMO-NVME-2TB-C002', 2, $ssd)),
    'downloads' => $disk('downloads', 'sdf', 'DEMO-SSD-4TB-L001', 4, $ssd + ['uuid' => '12', 'fsSize' => (string) (4 * TB)]),
];
$dev = fn (string $path, string $state = 'ONLINE', array $more = []): array => ['name' => $path, 'vdev_type' => 'disk', 'guid' => (string) crc32($path), 'path' => "/dev/$path", 'state' => $state, 'read_errors' => '0', 'write_errors' => '0', 'checksum_errors' => '0'] + $more;
$pool = function (string $name, string $guid, array $devs, string $kind = 'mirror', string $txg = '900') use ($dev): array {
    $leaf = [];
    foreach ($devs as $d) {
        $leaf[$d['name']] = $d;
    }
    $v = count($leaf) === 1 ? $leaf : ["$kind-0" => ['name' => "$kind-0", 'vdev_type' => $kind, 'guid' => '5' . $guid, 'state' => 'ONLINE', 'vdevs' => $leaf]];
    return [$name => ['name' => $name, 'state' => 'ONLINE', 'pool_guid' => $guid, 'txg' => $txg, 'error_count' => '0', 'vdevs' => [$name => ['name' => $name, 'vdev_type' => 'root', 'guid' => $guid, 'state' => 'ONLINE', 'vdevs' => $v]]]];
};
$zfs = $pool('cache', '11', [$dev('nvme0n1p1'), $dev('nvme1n1p1')]) + $pool('downloads', '12', [$dev('sdf1')]);

$folders = ['disk1' => ['Familienfotos', 'Dokumente'], 'disk2' => ['Familienfilme', 'Musik'], 'disk3' => ['Familienserien'], 'cache' => ['appdata', 'domains'], 'downloads' => ['Downloads']];
$map = fn (array $ini, array $folders, int $t): array => ['v' => 1, 'roots' => array_combine(array_keys($folders), array_map(fn ($n, $s) => ['id' => isset($ini[$n]) ? hippoMapId($ini[$n]) : '', 't' => $n === 'disk3' ? $t - 86400 : $t, 'shares' => $s,
    'tops' => $n === 'cache' ? ['appdata' => ['emby', 'paperless', 'neue-app']] : []], array_keys($folders), $folders))];

// what the backups made: photos, documents, music and apps offsite; the films at a partner, without a dataset in them; the VMs only as snapshots; series and downloads nowhere
$GLOBALS['hippoSettings'] = ['general' => ['dumps_share' => ['UnraidSecretaryOffice']], 'kopia' => ['enabled' => ['yes']], 'share|Familienfotos' => ['mode' => ['kopia']], 'share|Dokumente' => ['mode' => ['kopia']], 'share|Musik' => ['mode' => ['kopia']],
    'partner|0dec0de5' => ['name' => ['Ferienhaus']], 'share|Familienfilme' => ['mode' => ['snapshot'], 'partner' => ['0dec0de5']],
    'share|appdata' => ['mode' => ['kopia'], 'kopia_known' => ['/emby/', '/paperless/']], 'share|domains' => ['mode' => ['snapshot']]];
$GLOBALS['hippoTruth'] = ['runs' => 40, 'cleared' => null, 'no_snaps' => [], 'new' => [], 'parts' => [], 'unheld' => [], 'archive_out' => [], 'targets' => [], 'partner' => ['0dec0de5' => ['share:Familienfilme' => ['ok' => true, 'why' => '', 'code' => '', 'time' => $at('02:20:00'), 'left' => ['Familienfilme/Rohmaterial']]]], 'children' => [], 'last_start' => $at('01:30:00'),
    'kopia' => ['good' => ['Familienfotos' => $at('01:58:00'), 'Dokumente' => $at('01:58:00'), 'Musik' => $at('01:59:00'), 'appdata' => $at('01:47:00')], 'last' => [], 'held' => false, 'gone' => false, 'docker_off' => false, 'stuck' => null,
        'away' => null, 'storage' => 's3', 'level' => 'offsite']];
$GLOBALS['hippoAppShares'] = ['appdata' => ['docker']];

/** $o: what the looks before the one that counts saw (before, zfs_before, smart by disk, steps: when), mid: more looks {seconds ago, ZFS}, block: the devices the server has now */
$scene = function (string $name, array $ini, array $zfs, array $folders, array $o = []) use ($tmp, $now, $map): array {
    $lab = new HippoLab("$tmp/$name");
    $pools = array_keys($zfs + ($o['zfs_before'] ?? []));
    file_put_contents("$tmp/$name/zpool", "#!/bin/sh\nif [ \"\$1\" = list ]; then printf '" . implode('\\n', $pools) . "\\n'; exit 0; fi\n[ -s $tmp/$name/status.json ] && cat $tmp/$name/status.json\n");
    chmod("$tmp/$name/zpool", 0755);
    $calm = [5 => 0, 187 => 0, 197 => 0, 198 => 0, 199 => 3];
    foreach ($ini as $n => $d) {
        if (($d['rotational'] ?? '') === '1') {
            $lab->smart((string) $n, $calm);
        }
    }
    $lab->look($o['before'] ?? $ini, $now - ($o['first'] ?? 9) * 86400, $o['zfs_before'] ?? $zfs, $o['var_before'] ?? []);
    foreach ($o['smart'] ?? [] as $n => $raw) {
        $lab->smart($n, $raw + $calm);
    }
    foreach ($o['steps'] ?? [2 * 86400] as $ago) {
        $lab->look($o['before'] ?? $ini, $now - $ago, $o['zfs_before'] ?? $zfs, $o['var_before'] ?? []);
    }
    foreach ($o['mid'] ?? [] as [$ago, $seen]) {
        $lab->look($ini, $now - $ago, $seen, $o['var'] ?? []);
    }
    if (isset($o['block'])) {
        $lab->block($o['block']);
    }
    $was = json_decode((string) json_encode(hippoState($lab->facts, [], $map($ini, $folders, $now - 3600))), true);
    $lab->look($ini, $now, $zfs, $o['var'] ?? []);
    $state = hippoState($lab->facts, $was, isset($o['folders']) ? $o['folders'] : $map($o['before'] ?? $ini, $folders, $now - 3600));
    $state['duration_ms'] = 140;
    return $state;
};
$asleep = ['disk3' => ['spundown' => '1'] + $home['disk3']] + $home;
$asleep = array_replace($home, $asleep);
$out = [];

$out['hippocrash'] = $scene('ok', $asleep, $zfs, $folders, ['before' => $home]);
$out['hippocrash-suspect'] = $scene('suspect', $asleep, $zfs, $folders, ['before' => $home, 'smart' => ['disk2' => [199 => 15]]]);
$out['hippocrash-emergency'] = $scene('emergency', array_replace($asleep, ['disk2' => ['fsStatus' => 'Unmountable: wrong or no file system'] + $home['disk2']]), $zfs, $folders, ['before' => $home]);
$dead = $pool('cache', '11', [$dev('nvme0n1p1'), $dev('nvme1n1p1', 'FAULTED', ['aux' => 'ERR_EXCEEDED'])]) + $pool('downloads', '12', [$dev('sdf1')]);
$out['hippocrash-pool'] = $scene('pool', $asleep, $dead, $folders, ['before' => $home, 'zfs_before' => $zfs]);
$out['hippocrash-split'] = $scene('split', $asleep, $pool('cache', '11', [$dev('nvme0n1p1'), $dev('nvme1n1p1')], 'mirror', '400') + $pool('downloads', '12', [$dev('sdf1')]), $folders, ['before' => $home, 'zfs_before' => $zfs]);
$out['hippocrash-disabled'] = $scene('disabled', array_replace($asleep, ['disk1' => ['status' => 'DISK_DSBL', 'numErrors' => '2048'] + $home['disk1']]), $zfs, $folders, ['before' => $home]);
$out['hippocrash-exposed'] = $scene('exposed', array_replace($asleep, ['parity' => ['status' => 'DISK_DSBL', 'numErrors' => '2048'] + $home['parity'], 'disk1' => ['numErrors' => '20'] + $home['disk1']]), $zfs, $folders, ['before' => $home]);
$devs = array_values(array_filter(array_column($home, 'device')));
$out['hippocrash-gone'] = $scene('gone', $asleep, $zfs, $folders, ['before' => $home, 'block' => array_values(array_diff($devs, ['sdd']))]);
$out['hippocrash-sick'] = $scene('sick', array_replace($asleep, ['disk2' => ['numErrors' => '40'] + $home['disk2']]), $zfs, $folders, ['before' => $home, 'smart' => ['disk2' => [197 => 24]]]);
$low = $pool('cache', '11', [$dev('nvme0n1p1'), $dev('nvme1n1p1')], 'mirror', '400') + $pool('downloads', '12', [$dev('sdf1')]);
$out['hippocrash-oldstate'] = $scene('oldstate', $asleep, $low, $folders, ['before' => $home, 'zfs_before' => $zfs, 'first' => 60, 'steps' => [55 * 86400], 'mid' => [[50 * 86400, $low], [86400, $low]]]);
// his new look failed: what the page has is five days old (the state's own times move with the pictures: tools/ui-shots)
$out['hippocrash-failed'] = ['looking' => false, 'mapping' => false, 'trouble' => 'failed'] + $out['hippocrash'];
$out['hippocrash-unknown'] = $scene('unknown', array_replace($asleep, ['disk1' => ['status' => 'DISK_WRONG'] + $home['disk1']]), $zfs, $folders, ['before' => $home]);
$sync = ['mdResyncPos' => (string) (3 * TB), 'mdResyncSize' => (string) (8 * TB), 'mdResync' => (string) (8 * TB), 'mdResyncDt' => '10', 'mdResyncDb' => '1800000', 'mdResyncAction' => 'recon D1'];
$out['hippocrash-rebuild'] = $scene('rebuild', array_replace($home, ['disk1' => ['status' => 'DISK_INVALID', 'id' => 'DEMO-HDD-10TB-D009', 'idSb' => 'DEMO-HDD-10TB-D009'] + $home['disk1']]), $zfs, $folders, ['before' => $home, 'var' => $sync]);
$out['hippocrash-pools'] = $scene('pools', array_intersect_key($home, ['cache' => 1, 'cache2' => 1, 'downloads' => 1]), $zfs, array_intersect_key($folders, ['cache' => 1, 'downloads' => 1]), ['var' => ['mdState' => 'STOPPED']]);
$out['hippocrash-noparity'] = $scene('noparity', array_diff_key($home, ['parity' => 1]), $zfs, $folders);
$out['hippocrash-stopped'] = $scene('stopped', $home, $zfs, $folders, ['var' => ['fsState' => 'Stopped', 'mdState' => 'STOPPED']]);
$out['hippocrash-maintenance'] = $scene('maintenance', $home, $zfs, $folders, ['var' => ['startMode' => 'Maintenance']]);
// a big one: 24 array disks, two parity disks, six pools
$big = ['parity' => $parity('parity', 'sdb', 'DEMO-HDD-18TB-P001', 18), 'parity2' => $parity('parity2', 'sdba', 'DEMO-HDD-18TB-P002', 18)];
$where = [];
$shares = ['Familienfotos', 'Dokumente', 'Familienfilme', 'Musik', 'Familienserien', 'Schule', 'Archiv', 'Hoerbuecher'];
for ($i = 1; $i <= 24; $i++) {
    $big["disk$i"] = $disk("disk$i", 'sdc' . chr(96 + $i), sprintf('DEMO-HDD-18TB-D%03d', $i), 18, $i % 3 === 0 ? ['spundown' => '1'] : []);
    $where["disk$i"] = array_slice([...$shares, ...$shares], $i % 8, 2 + $i % 4);
}
$bigZfs = [];
foreach (['cache' => 2, 'apps' => 2, 'vms' => 2, 'media' => 3, 'downloads' => 1, 'backup' => 4] as $n => $c) {
    $devs = [];
    for ($i = 1; $i <= $c; $i++) {
        $d = $disk($i === 1 ? $n : "$n$i", 'nvme' . crc32($n) % 100 . $i . 'n1', sprintf('DEMO-NVME-4TB-%s%02d', strtoupper($n[0]), $i), 4, $ssd + ['uuid' => (string) crc32($n), 'fsSize' => (string) (4 * TB)]);
        $big[$d['name']] = $i === 1 ? $d : $second($d);
        $devs[] = $dev("{$d['device']}p1");
    }
    $bigZfs += $pool($n, (string) crc32($n), $devs, $c > 2 ? 'raidz' : 'mirror');
    $bigZfs[$n]['vdevs'][$n]['vdevs'] = $c > 2 ? ['raidz1-0' => ['name' => 'raidz1-0'] + reset($bigZfs[$n]['vdevs'][$n]['vdevs'])] : $bigZfs[$n]['vdevs'][$n]['vdevs'];
    $where[$n] = ['cache' => ['appdata'], 'apps' => ['system'], 'vms' => ['domains'], 'media' => ['Familienserien'], 'downloads' => ['Downloads'], 'backup' => ['UnraidSecretaryOffice']][$n];
}
$awake = array_map(fn ($d) => ['spundown' => '0'] + $d, $big);
$out['hippocrash-big'] = $scene('big', $big, $bigZfs, $where, ['before' => $awake, 'smart' => ['disk7' => [199 => 21], 'disk14' => [5 => 12, 197 => 8]]]);

foreach ($out as $name => $state) {
    file_put_contents("$repo/tests/ui/demo/$name.json", json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
    echo str_pad($name, 26), ' ', implode(' ', array_map(fn ($p) => "{$p['name']}:{$p['verdict']}" . ($p['cases'] ? '(' . implode(',', array_column($p['cases'], 'sit')) . ')' : '') . "/{$p['loss']['one']}:{$p['loss']['why']}", array_slice($state['patients'], 0, 9))), "\n";
}
// the click test: a server where every kind of card, board and row is there to be clicked
$mix = $scene('mix', array_replace($asleep, ['disk2' => ['fsStatus' => 'Unmountable: wrong or no file system'] + $home['disk2'], 'disk1' => ['status' => 'DISK_OK'] + $home['disk1']]), $dead, $folders, ['before' => $home, 'zfs_before' => $zfs, 'smart' => ['disk1' => [199 => 9]]]);
file_put_contents("$repo/tests/ui/states/hippocrash.json", json_encode($mix, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
exec('rm -rf ' . escapeshellarg($tmp));
