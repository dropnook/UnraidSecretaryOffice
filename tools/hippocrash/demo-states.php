<?php
declare(strict_types=1);

/*
 * Dr. Hippocrash's demo states (tests/ui/demo/hippocrash*.json, and tests/ui/states/hippocrash.json for the click test): an invented family server,
 * judged by the desk's own code — so a picture never shows what the code wouldn't say. On a test server, in a copy of the repository:
 *
 *   php tools/hippocrash/demo-states.php        writes them into the copy; the names on its screen
 *
 * Nothing of the server is read: disks.ini, var.ini, ZFS' and SMART's words and the disks themselves — empty files as long as a disk, with a table — are made up in a folder of its own.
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
require "$repo/tests/hippofile-tests.php";
require "$repo/tests/hipposerver-tests.php";
require_once "$repo/tests/hippowhy-tests.php";

/** The pool `downloads` by the number of the recorded ZFS (tests/fixtures/hippowhy), and disk2 by the recorded XFS's */
const POOL = '5198487600417842525';
const FILES = 'e254d34f-7e88-4236-9184-4cf7aab5ca31';
const TB = 976562500;                      // a TB as disks are sold, in Unraid's KB
/** … and in the bytes such disks really have */
const SOLD = [2 => 2000398934016, 4 => 4000787030016, 5 => 5000981078016, 8 => 8001563222016, 10 => 10000831348736, 12 => 12000138625024, 14 => 14000519643136, 18 => 18000207937536];
$now = strtotime('2026-12-24 15:00:00');
$at = fn (string $t): int => (int) strtotime("2026-12-24 $t");

$disk = fn (string $name, string $dev, string $id, int $tb, array $more = []): array => $more + ['name' => $name, 'device' => $dev, 'id' => $id, 'idSb' => $id, 'size' => (string) ($tb * TB), 'rotational' => '1',
    'spundown' => '0', 'spindownDelay' => '30', 'status' => 'DISK_OK', 'numErrors' => '0', 'type' => 'Data', 'deviceSb' => "{$dev}1", 'fsType' => 'xfs', 'fsStatus' => 'Mounted', 'luksState' => '0', 'uuid' => ''];
$parity = fn (string $name, string $dev, string $id, int $tb, array $more = []): array => $more + ['name' => $name, 'device' => $dev, 'id' => $id, 'idSb' => $id, 'size' => (string) ($tb * TB), 'rotational' => '1',
    'spundown' => '0', 'spindownDelay' => '30', 'status' => 'DISK_OK', 'numErrors' => '0', 'type' => 'Parity'];
$ssd = ['rotational' => '0', 'type' => 'Cache', 'fsType' => 'zfs'];
$second = function (array $d): array { return array_diff_key($d, ['fsStatus' => 1, 'fsType' => 1, 'uuid' => 1]); };

$home = [
    'parity' => $parity('parity', 'sdb', 'DEMO-HDD-14TB_P001', 14),
    'disk1' => $disk('disk1', 'sdc', 'DEMO-HDD-8TB_D001', 8),
    'disk2' => $disk('disk2', 'sdd', 'DEMO-HDD-8TB_D002', 8),
    'disk3' => $disk('disk3', 'sde', 'DEMO-HDD-12TB_D003', 12),
    'cache' => $disk('cache', 'nvme0n1', 'DEMO-NVME-2TB_C001', 2, $ssd + ['uuid' => '11', 'fsSize' => (string) (2 * TB)]),
    'cache2' => $second($disk('cache2', 'nvme1n1', 'DEMO-NVME-2TB_C002', 2, $ssd)),
    'downloads' => $disk('downloads', 'sdf', 'DEMO-SSD-4TB_L001', 4, $ssd + ['uuid' => POOL, 'fsSize' => (string) (4 * TB)]),
    'reise' => $disk('reise', 'sdg', 'DEMO-USB-5TB_U001', 5, ['type' => 'Cache', 'transport' => 'usb', 'fsSize' => (string) (5 * TB)]),
];
$temps = ['parity' => 34, 'disk1' => 33, 'disk2' => 36, 'disk3' => 32, 'cache' => 46, 'cache2' => 44, 'downloads' => 31];
$hours = ['parity' => 29812, 'disk1' => 41277, 'disk2' => 52340, 'disk3' => 18455, 'cache' => 16920, 'cache2' => 16918, 'downloads' => 24110];
$crc = ['disk2' => 3, 'disk7' => 3];       // an old cable's, long past
foreach ($temps as $n => $t) {
    $home[$n]['temp'] = (string) $t;
}
$dev = fn (string $path, string $state = 'ONLINE', array $more = []): array => ['name' => $path, 'vdev_type' => 'disk', 'guid' => (string) crc32($path), 'path' => "/dev/$path", 'state' => $state, 'read_errors' => '0', 'write_errors' => '0', 'checksum_errors' => '0'] + $more;
$pool = function (string $name, string $guid, array $devs, string $kind = 'mirror', string $txg = '900') use ($dev): array {
    $leaf = [];
    foreach ($devs as $d) {
        $leaf[$d['name']] = $d;
    }
    $v = count($leaf) === 1 ? $leaf : ["$kind-0" => ['name' => "$kind-0", 'vdev_type' => $kind, 'guid' => '5' . $guid, 'state' => 'ONLINE', 'vdevs' => $leaf]];
    return [$name => ['name' => $name, 'state' => 'ONLINE', 'pool_guid' => $guid, 'txg' => $txg, 'error_count' => '0', 'vdevs' => [$name => ['name' => $name, 'vdev_type' => 'root', 'guid' => $guid, 'state' => 'ONLINE', 'vdevs' => $v]]]];
};
$zfs = $pool('cache', '11', [$dev('nvme0n1p1'), $dev('nvme1n1p1')]) + $pool('downloads', POOL, [$dev('sdf1')]);

$folders = ['disk1' => ['Familienfotos', 'Dokumente'], 'disk2' => ['Familienfilme', 'Musik'], 'disk3' => ['Familienserien'], 'cache' => ['appdata', 'domains'], 'downloads' => ['Downloads'], 'reise' => ['Reisefotos']];
$map = fn (array $ini, array $folders, int $t): array => ['v' => 1, 'roots' => array_combine(array_keys($folders), array_map(fn ($n, $s) => ['id' => isset($ini[$n]) ? hippoMapId($ini[$n]) : '', 't' => $n === 'disk3' ? $t - 86400 : $t, 'shares' => $s,
    'tops' => $n === 'cache' ? ['appdata' => ['emby', 'paperless', 'neue-app']] : []], array_keys($folders), $folders))];

// what the backups made: photos, documents, music and apps offsite; the films at a partner, without a dataset in them; the VMs only as snapshots; series and downloads nowhere
$GLOBALS['hippoSettings'] = ['general' => ['dumps_share' => ['UnraidSecretaryOffice']], 'kopia' => ['enabled' => ['yes']], 'share|Familienfotos' => ['mode' => ['kopia']], 'share|Dokumente' => ['mode' => ['kopia']], 'share|Musik' => ['mode' => ['kopia']], 'share|Reisefotos' => ['mode' => ['kopia']],
    'partner|0dec0de5' => ['name' => ['Ferienhaus']], 'share|Familienfilme' => ['mode' => ['snapshot'], 'partner' => ['0dec0de5']],
    'share|appdata' => ['mode' => ['kopia'], 'kopia_known' => ['/emby/', '/paperless/']], 'share|domains' => ['mode' => ['snapshot']],
    'flash' => ['mode' => ['snapshot']]];
$GLOBALS['hippoTruth'] = ['runs' => 40, 'cleared' => null, 'no_snaps' => [], 'new' => [], 'parts' => [], 'unheld' => [], 'archive_out' => [], 'targets' => [], 'partner' => ['0dec0de5' => ['share:Familienfilme' => ['ok' => true, 'why' => '', 'code' => '', 'time' => $at('02:20:00'), 'left' => ['Familienfilme/Rohmaterial']]]], 'children' => [], 'last_start' => $at('01:30:00'),
    'kopia' => ['good' => ['flash' => $at('01:41:00'), 'Reisefotos' => $at('01:57:00'), 'Familienfotos' => $at('01:58:00'), 'Dokumente' => $at('01:58:00'), 'Musik' => $at('01:59:00'), 'appdata' => $at('01:47:00')], 'last' => [], 'held' => false, 'gone' => false, 'docker_off' => false, 'stuck' => null,
        'away' => null, 'storage' => 's3', 'level' => 'offsite']];
$GLOBALS['hippoAppShares'] = ['appdata' => ['docker']];

/** What Unraid's own reading of a disk says, whole: the raw values in $raw over a calm disk's */
$values = function (array $d, array $raw = []) use ($hours): string {
    $n = (string) $d['name'];
    $seed = crc32($n) % 1000;
    $h = $hours[$n] ?? 9000 + $seed * 31;
    $t = (int) ($d['temp'] ?? 35) ?: 35;
    if (str_starts_with($d['device'], 'nvme')) {
        $used = $n === 'cache' ? 9 : ($n === 'cache2' ? 8 : 3 + $seed % 20);
        $units = 100000000 + $seed * 1000003;
        return "=== START OF SMART DATA SECTION ===\nSMART/Health Information (NVMe Log 0x02)\n" . implode('', array_map(fn ($k, $v) => str_pad("$k:", 36) . "$v\n", array_keys($l = ['Critical Warning' => '0x00', 'Temperature' => "$t Celsius",
            'Available Spare' => '100%', 'Available Spare Threshold' => '10%', 'Percentage Used' => "$used%", 'Data Units Written' => number_format($units) . ' [' . round($units * 512000 / 1e12) . ' TB]', 'Power On Hours' => number_format($h), 'Unsafe Shutdowns' => 14, 'Media and Data Integrity Errors' => 0]), $l));
    }
    $rows = $d['rotational'] === '0'
        ? [[5, 'Reallocated_Sector_Ct', 0, 100, 10], [9, 'Power_On_Hours', $h, 95, 0], [12, 'Power_Cycle_Count', 44, 99, 0], [187, 'Uncorrectable_Error_Cnt', 0, 100, 0], [194, 'Temperature_Celsius', $t, 69, 0], [197, 'Current_Pending_Sector', 0, 100, 0],
           [198, 'Offline_Uncorrectable', 0, 100, 0], [199, 'UDMA_CRC_Error_Count', 0, 100, 0], [231, 'SSD_Life_Left', 78, 78, 0], [241, 'Total_LBAs_Written', 804687500000, 99, 0]]
        : [[1, 'Raw_Read_Error_Rate', 0, 200, 51], [3, 'Spin_Up_Time', 6125, 178, 21], [4, 'Start_Stop_Count', 1204, 99, 0], [5, 'Reallocated_Sector_Ct', 0, 200, 140], [7, 'Seek_Error_Rate', 0, 200, 0], [9, 'Power_On_Hours', $h, 60, 0], [10, 'Spin_Retry_Count', 0, 100, 0],
           [12, 'Power_Cycle_Count', 61, 100, 0], [187, 'Reported_Uncorrect', 0, 100, 0], [192, 'Power-Off_Retract_Count', 38, 200, 0], [193, 'Load_Cycle_Count', 2466, 200, 0], [194, 'Temperature_Celsius', $t, 116, 0], [197, 'Current_Pending_Sector', 0, 200, 0],
           [198, 'Offline_Uncorrectable', 0, 100, 0], [199, 'UDMA_CRC_Error_Count', 0, 200, 0]];
    return "=== START OF READ SMART DATA SECTION ===\nID# ATTRIBUTE_NAME          FLAG     VALUE WORST THRESH TYPE      UPDATED  WHEN_FAILED RAW_VALUE\n"
        . implode('', array_map(fn (array $a): string => sprintf("%3d %-23s 0x0032   %03d   %03d   %03d    Old_age   Always       -       %d\n", $a[0], $a[1], $a[3], $a[3], $a[4], $raw[$a[0]] ?? $a[2]), $rows));
};
/** What a disk says of self-tests: $log: [[1 short | 2 long, how it ended (0 well, 0x79 errors, 0x19 cancelled), its hours, lba?], …], $left: tenths of a running one */
$selftest = function (array $d, array $log, ?int $left = null): array {
    if (($d['transport'] ?? '') === 'usb') {
        return [2, '{"smartctl":{"exit_status":2}}'];
    }
    if (str_starts_with($d['device'], 'nvme')) {
        return [0, (string) json_encode(['nvme_composite_temperature_threshold' => ['warning' => 82, 'critical' => 86], 'nvme_self_test_log' => ['current_self_test_operation' => ['value' => 0], 'table' => array_map(fn (array $x): array => ['self_test_code' => ['value' => $x[0]], 'self_test_result' => ['value' => $x[1] >> 4], 'power_on_hours' => $x[2]], $log)]])];
    }
    return [0, (string) json_encode(['ata_smart_data' => ['self_test' => ['status' => ['value' => $left === null ? 0 : 0xF0 + $left], 'polling_minutes' => ['short' => 2, 'extended' => $d['rotational'] === '0' ? 160 : intdiv((int) $d['size'], TB) * 95]], 'capabilities' => ['self_tests_supported' => true]],
        'ata_smart_self_test_log' => ['standard' => ['table' => array_map(fn (array $x): array => ['type' => ['value' => $x[0]], 'status' => ['value' => $x[1]], 'lifetime_hours' => $x[2]] + (isset($x[3]) ? ['lba' => $x[3]] : []), $log)]]])];
};
/** What an examination just wrote as of now, as of $t */
$settle = function (HippoBench $b, int $t): void {
    $real = time();
    $move = function ($v) use (&$move, $real, $t) { return is_array($v) ? array_map($move, $v) : (is_int($v) && abs($v - $real) < 600 ? $v - $real + $t : $v); };
    foreach (["{$b->tmp}/file.json", "{$b->tmp}/tests.json"] as $f) {
        ($j = readJson($f)) === null || file_put_contents($f, jsonEncode($move($j)));
    }
};
$uuid = fn (string $id): string => preg_replace('/^(.{8})(.{4})(.{4})(.{4})(.{12}).*$/', '$1-$2-$3-$4-$5', md5($id));

/**
 * $o: no_backup: Mr. Backupsy has none set up · what the looks before the one that counts saw (before, zfs_before, smart by disk, steps: when), mid: more looks {seconds ago, ZFS}, away: devices the server has no more ·
 * exams: examinations {seconds ago: what happens to the disks before it (fn (HippoBench)) or null}, none: never examined · luks: encrypted places · heads: the switch · tests: place => its self-tests' log ·
 * real: disk2 and downloads carry a recorded XFS and ZFS, so that he can prove what is on them ·
 * then: what happens after the last examination (fn (HippoBench, disks)) · plan: the schedule
 */
$scene = function (string $name, array $ini, array $zfs, array $folders, array $o = []) use ($tmp, $now, $map, $values, $selftest, $settle, $uuid, $hours, $crc): array {
    static $made = null;
    $made ??= [$GLOBALS['hippoSettings'], $GLOBALS['hippoTruth'], $GLOBALS['hippoAppShares']];
    $b = new HippoBench("$tmp/$name");
    [$GLOBALS['hippoSettings'], $GLOBALS['hippoTruth'], $GLOBALS['hippoAppShares']] = !empty($o['no_backup']) ? [[], null, []] : $made;         // the bench starts without any backup
    $lab = $b->lab;
    $pools = array_keys($zfs + ($o['zfs_before'] ?? []));
    file_put_contents("{$lab->tmp}/zpool", "#!/bin/sh\nif [ \"\$1\" = list ]; then printf '" . implode('\\n', $pools) . "\\n'; exit 0; fi\n[ -s {$lab->tmp}/status.json ] && cat {$lab->tmp}/status.json\n");
    chmod("{$lab->tmp}/zpool", 0755);
    $was = $o['before'] ?? $ini;
    foreach ($o['luks'] ?? [] as $n) {
        $was[$n]['fsType'] = $ini[$n]['fsType'] = 'luks:xfs';
    }
    // the disks: as long as they are sold, empty but for their table, mark and header. Unraid lays an MBR up to 2 TB, a GPT beyond
    foreach ($was as $n => $d) {
        $bytes = SOLD[intdiv((int) $d['size'], TB)];
        $all = intdiv($bytes, 512);
        $usb = ($d['transport'] ?? '') === 'usb';
        $from = $d['rotational'] === '1' ? 64 : 2048;
        $last = $bytes > 2199023255552 ? $all - 34 : $all - 1;
        $kind = $usb ? 'usb' : (str_starts_with($d['device'], 'nvme') ? 'nvme' : 'ata');
        $b->disk($d['device'], $bytes > 2199023255552 ? hippoMakeGpt([[$from, $last]], $bytes, id: $d['id']) : hippoMakeMbr($from, $all - $from, substr(md5($d['id']), 0, 4)), [[1, $from * 512, ($last - $from + 1) * 512]], "$kind-{$d['id']}", $bytes);
        [$out, $code] = [[], 1];
        exec('sfdisk -d ' . escapeshellarg("{$b->tmp}/dev/{$d['device']}") . ' 2>/dev/null', $out, $code);
        $b->say[$d['device']]['table'] = [$code, strtr(implode("\n", $out), ["{$b->tmp}/dev/" => '/dev/'])];
        $part = $d['device'] . (ctype_digit(substr($d['device'], -1)) ? 'p1' : '1');
        if (($d['type'] ?? '') === 'Data') {
            $part = 'md' . substr($n, 4) . 'p1';
            $b->md((int) substr($n, 4), $d['device'], $from * 512, ($last - $from + 1) * 512);
        }
        if (in_array($n, $o['luks'] ?? [], true)) {
            $b->write($part, 0, hippoMakeLuks2($uuid($d['id'])));
            @mkdir("{$lab->tmp}/block/$part/holders/dm-0/dm", 0700, true);           // and it is open
            file_put_contents("{$lab->tmp}/block/$part/holders/dm-0/dm/uuid", 'CRYPT-LUKS2-' . str_replace('-', '', $uuid($d['id'])) . "-$part\n");
        } elseif (($d['fsType'] ?? '') === 'xfs') {
            $b->write($part, 0, 'XFSB');
            $b->marks[$part] = [[0, 4, $uuid($d['id'])]];
        } elseif ($d['type'] === 'Cache') {
            foreach ([258048, 520192] as $at) {
                $b->write($part, $at, "\x0c\xb1\xba\0\0\0\0\0");
                $b->marks[$part][] = [$at, 8, (string) (crc32((string) $n) + 1e9)];
            }
        }
        if (!empty($o['real']) && isset(['disk2' => 1, 'downloads' => 1][$n])) {
            $x = hippoWhyImage($n === 'disk2' ? 'xfs' : 'zfs');
            $b->write($part, 0, $x['start']);
            array_map(fn (array $m) => $b->write($part, ...$m), $x['more']);
            if ($n === 'downloads') {                 // its last two labels, which belong to where a disk of this size has them
                $third = fn (int $bytes): int => intdiv($bytes, 262144) * 262144 - 524288;
                [$at, $is] = [$third(($last - $from + 1) * 512), $third($x['size']) - $x['size'] + strlen($x['end'])];
                array_map(fn (int $n) => $b->write($part, $at + $n, hippoWhyLabelAt(substr($x['end'], $is + $n, 262144), $at + $n)), [0, 262144]);
            }
            $b->marks[$part] = $n === 'disk2' ? [[0, 4, FILES]] : [[16384, 16, POOL], [278528, 16, POOL]];
        }
        $b->say[(string) preg_replace('/^(nvme\d+)n1$/D', '$1', $d['device'])]['about'] = $selftest($d, $o['tests'][$n] ?? [[$kind === 'nvme' ? 1 : 2, 0, ($hours[$n] ?? 9000) - 576]]);
        $usb ? file_put_contents("{$lab->tmp}/smart/$n", "/dev/{$d['device']}: Unknown USB bridge [0x1234:0x5678 (0x001)]\nPlease specify device type with the -d option.\n") : file_put_contents("{$lab->tmp}/smart/$n", $values($d, [199 => $crc[$n] ?? 0]));
    }
    if (isset($o['free'])) {
        file_put_contents("{$lab->tmp}/devs.ini", diskstateIniText($o['free']));
        // his own readings: of these disks no other counts
        $own = ['dev1' => $values(['device' => 'sdh', 'temp' => '35'] + $o['free']['dev1'], [9 => 61, 4 => 9]), 'dev2' => $values(['device' => 'sdi', 'temp' => '31'] + $o['free']['dev2'], [9 => 9120]),
                'dev3' => "/dev/sdj: Unknown USB bridge [0x1234:0x5678 (0x001)]\nPlease specify device type with the -d option.\n"];
        foreach ($o['free'] as $n => $d) {
            $b->kernel($d['device'], [], (int) $d['sectors'] * 512);
            symlink("../../{$d['device']}", "{$b->tmp}/byid/{$d['transport']}-{$d['id']}");
            $b->say[$d['device']]['about'] = $n === 'dev3' ? [1, '{}'] : $selftest($d + ['size' => '0'], []);
            @mkdir(dirname(hippoSmartOwn($d['id'])), 0700, true);
            file_put_contents(hippoSmartOwn($d['id']), $own[$n]);
            touch(hippoSmartOwn($d['id']), $now - ($n === 'dev2' ? 2 * 86400 : 900));
        }
    }
    $lab->look($was, $now - ($o['first'] ?? 9) * 86400, $o['zfs_before'] ?? $zfs, $o['var_before'] ?? []);
    foreach ($o['smart'] ?? [] as $n => $raw) {
        file_put_contents("{$lab->tmp}/smart/$n", $values($was[$n], $raw + [199 => $crc[$n] ?? 0]));
    }
    foreach ($o['steps'] ?? [2 * 86400] as $ago) {
        $lab->look($was, $now - $ago, $o['zfs_before'] ?? $zfs, $o['var_before'] ?? []);
    }
    foreach ($o['mid'] ?? [] as [$ago, $seen]) {
        $lab->look($ini, $now - $ago, $seen, $o['var'] ?? []);
    }
    if (isset($o['heads'])) {
        hippoSetHeads($o['heads']);
    }
    // the last self-tests he followed himself, 24 days ago
    foreach ($o['none'] ?? false ? [] : $was as $n => $d) {
        if ($d['device'] !== '' && ($d['transport'] ?? '') !== 'usb') {
            $b->ini($was);
            file_put_contents("{$b->tmp}/tests.json", jsonEncode(['v' => 1, 'disks' => [$d['id'] => ['asked' => time(), 'can' => true, 'run' => ['kind' => 'long', 'start' => $now - 25 * 86400, 'percent' => 10, 'expect' => 500]]] + hippoTests()]));
            touch(hippoTesting());
            $ctl = (string) preg_replace('/^(nvme\d+)n1$/D', '$1', $d['device']);
            $b->say[$ctl]['progress'] = $b->say[$ctl]['about'];
            hippoTestJob(['look'], $b->paths(), $now - 24 * 86400 + crc32((string) $n) % 5000);
        }
    }
    foreach ($o['none'] ?? false ? [] : ($o['exams'] ?? [27 * 86400 => null, 3 * 3600 => null]) as $ago => $first) {
        $first === null || $first($b);
        $b->ini($ago === array_key_last($o['exams'] ?? [3 * 3600 => 1]) ? $ini : $was, $o['var_exam'] ?? []);
        $b->exam();
        $settle($b, $now - $ago);
    }
    isset($o['then']) && $o['then']($b, $ini);
    hippoSetSchedule($o['plan'] ?? null, false, "{$b->tmp}/office.cron", false);
    foreach ($o['away'] ?? [] as $dev) {
        exec('rm -rf ' . escapeshellarg("{$lab->tmp}/block/$dev"));
    }
    $of = json_decode((string) json_encode(hippoState($lab->facts, [], $map($ini, $folders, $now - 3600))), true);
    foreach ($ini as $n => $d) {              // Unraid read them a quarter of an hour ago, those of a disk that sleeps the day before yesterday
        is_file("{$lab->tmp}/smart/$n") && touch("{$lab->tmp}/smart/$n", $now - ($d['spundown'] === '1' ? 2 * 86400 : 900));
    }
    $lab->look($ini, $now, $zfs, $o['var'] ?? []);
    // the server they are in: the NVMes in slots of their own, the first one's slower than it is; of the others the first two thirds on a controller, the rest on the board
    $srv = new HippoServerLab("$tmp/$name/server");
    $all = array_values(array_unique(array_filter(array_column([...array_values($ini), ...array_values($o['free'] ?? [])], 'device'), fn (string $x): bool => $x !== '')));
    $sata = array_values(array_filter($all, fn (string $x): bool => !str_starts_with($x, 'nvme') && !in_array($x, ['sdg', 'sdi', 'sdj'], true)));
    $cut = (int) ceil(count($sata) * 2 / 3);
    $srv->home(array_values(preg_grep('/^nvme/', $all) ?: []), [array_slice($sata, 0, $cut), array_slice($sata, $cut)]);
    isset($o['server']) && $o['server']($srv);
    $lab->facts['paths']['server'] = $srv->paths();
    $state = hippoState($lab->facts, $of, !empty($o['none']) ? null : ($o['folders'] ?? $map($o['before'] ?? $ini, $folders, $now - 3600)));
    [$settings, $truth, $apps] = hippoBackup();
    $state['home'] = hippoHome($settings, $truth, $apps, $ini, '/mnt/cache/appdata/UnraidSecretaryOffice');         // where most have it; here it is a folder in /tmp
    $state = ['looking' => false, 'mapping' => false, 'trouble' => null] + hippoPageNow($state) + $state;
    $state['duration_ms'] = 140;
    $state = json_decode(str_replace("{$b->tmp}/heads", '/mnt/cache/appdata/UnraidSecretaryOffice/' . HIPPO_HEADS, (string) json_encode($state, JSON_UNESCAPED_SLASHES)), true);
    @unlink(hippoTesting());
    @unlink(hippoWhyFile());
    exec('rm -rf ' . escapeshellarg($b->tmp));
    return $state;
};
/** What sfdisk says of a made-up disk's table as it is now — without the folder the disk lies in */
$tells = function (HippoBench $b, string $dev): void {
    [$out, $code] = [[], 1];
    exec('sfdisk -d ' . escapeshellarg("{$b->tmp}/dev/$dev") . ' 2>/dev/null', $out, $code);
    $b->say[$dev]['table'] = [$code, strtr(implode("\n", $out), ["{$b->tmp}/dev/" => '/dev/'])];
};
$wipe = fn (string $dev): Closure => fn (HippoBench $b) => $b->write($dev, 0, str_repeat("\0", 32768));
$asleep = ['disk3' => ['spundown' => '1', 'temp' => '*'] + $home['disk3']] + $home;        // Unraid's own sign for a disk that sleeps
$asleep = array_replace($home, $asleep);
/** Disks without a place: a new one on trial, a USB disk asleep, a stick that reports nothing */
$free = [
    'dev1' => ['name' => 'dev1', 'id' => 'DEMO-HDD-16TB_N001', 'device' => 'sdh', 'transport' => 'ata', 'sectors' => '31251759104', 'sector_size' => '512', 'rotational' => '1', 'removable' => '0', 'spundown' => '0', 'temp' => '35'],
    'dev2' => ['name' => 'dev2', 'id' => 'DEMO-USB-4TB_E001', 'device' => 'sdi', 'transport' => 'usb', 'sectors' => '7814037168', 'sector_size' => '512', 'rotational' => '1', 'removable' => '0', 'spundown' => '1', 'temp' => '*'],
    'dev3' => ['name' => 'dev3', 'id' => 'DEMO-STICK-64GB_K001', 'device' => 'sdj', 'transport' => 'usb', 'sectors' => '120831999', 'sector_size' => '512', 'rotational' => '1', 'removable' => '1', 'spundown' => '0', 'temp' => '*'],
];
$out = [];

$out['hippocrash'] = $scene('ok', $asleep, $zfs, $folders, ['before' => $home, 'plan' => '0 14 1 * *', 'free' => $free]);
$out['hippocrash-nobackup'] = $scene('nobackup', $asleep, $zfs, $folders, ['before' => $home, 'no_backup' => true]);
$out['hippocrash-suspect'] = $scene('suspect', $asleep, $zfs, $folders, ['before' => $home, 'smart' => ['disk2' => [199 => 15]], 'free' => $free,
    // … and its parts: a weak battery, memory below what it can, a network card not all the way in
    'server' => function (HippoServerLab $s): void { $s->board(battery: 2540); $s->ram([16, 16, 16, 16], 'DDR4', 3200, 2133, 'Multi-bit ECC'); $s->card('0000:08:00.0', '0x020000', '0x1def', '0x0002', ['0000:00:08.0' => [8, 8]], [5, 8], [5, 1]); }]);
$out['hippocrash-emergency'] = $scene('emergency', array_replace($asleep, ['disk2' => ['fsStatus' => 'Unmountable: wrong or no file system'] + $home['disk2']]), $zfs, $folders, ['before' => $home, 'mid' => [[4 * 3600, $zfs]]]);           // examined since, and nothing is other than in the record
// «Investigate»: an old mark beside XFS, two disks at once with a damaged one, and a disk he doesn't understand. What stands on them: the tests' recorded images
$found = fn (array $on, array $said = []): Closure => function (HippoBench $b, array $ini) use ($on, $said, $now): void {
    $known = hippoFile();
    foreach ($on as $n => $case) {
        $x = hippoWhyImage($case);
        $b->write($ini[$n]['device'] . '1', 0, $x['start']);
        array_map(fn (array $m) => $b->write($ini[$n]['device'] . '1', ...$m), $x['more']);
        // the record knows this very file system: one of another number would speak against it
        $known['disks'][diskstateId($ini[$n])]['uuid'] = (string) preg_replace('/^(.{8})(.{4})(.{4})(.{4})(.{12})$/', '$1-$2-$3-$4-$5', bin2hex(substr($x['start'], (str_starts_with($case, 'btrfs') ? 65536 : 0) + 32, 16)));
    }
    hippoWhySyslog($b, $said);
    foreach ($on as $n => $case) {
        $b->ini($ini);
        $file = hippoFile();
        hippoFileKeep($known);
        hippoWhyJob([$n], $b->paths(), fn (): array => ['patients' => [['name' => $n, 'cases' => [['sit' => 'lost', 'level' => 'bad', 'p' => ['name' => $n, 'was' => str_starts_with($case, 'btrfs') ? 'btrfs' : 'xfs']]]]]], fn (): bool => true);
        hippoFileKeep($file);               // the made-up disks carry no marks wipefs could find
    }
    writeAtomic(hippoWhyFile(), jsonEncode(array_map(fn (array $x): array => ['t' => $now - 300] + $x, hippoWhyKept())), 0600, 0, 0);
};
$shut = ['fsStatus' => 'Unmountable: Unsupported or no file system', 'fsType' => 'auto'];
$out['hippocrash-why-mark'] = $scene('why-mark', array_replace($asleep, ['disk2' => $shut + $home['disk2']]), $zfs, $folders, ['before' => $home, 'mid' => [[4 * 3600, $zfs]], 'then' => $found(['disk2' => 'xfs-over-zfs'])]);
$out['hippocrash-why-damaged'] = $scene('why-damaged', array_replace($asleep, ['disk1' => $shut + $home['disk1'], 'disk2' => $shut + $home['disk2']]), $zfs, $folders, ['before' => $home, 'mid' => [[4 * 3600, $zfs]],
    'then' => $found(['disk2' => 'xfs-bad-root', 'disk1' => 'xfs-bad-sb'], ['md2p1' => HIPPO_Y_SAID['xfs']])]);
$out['hippocrash-why-unknown'] = $scene('why-unknown', array_replace($asleep, ['disk2' => $shut + $home['disk2']]), $zfs, $folders, ['before' => $home, 'mid' => [[4 * 3600, $zfs]], 'then' => $found(['disk2' => 'xfs'])]);
$btrfs = ['disk2' => ['fsType' => 'btrfs'] + $home['disk2']] + $home;
$out['hippocrash-why-log'] = $scene('why-log', array_replace($asleep, ['disk2' => ['fsType' => 'btrfs'] + $shut + $home['disk2']]), $zfs, $folders, ['before' => array_replace($home, $btrfs), 'mid' => [[4 * 3600, $zfs]],
    'then' => $found(['disk2' => 'btrfs-log-bad'], ['md2p1' => HIPPO_Y_SAID['log']])]);
// an encrypted disk, still open, its header overwritten, and never examined: no copy of it anywhere
$out['hippocrash-why-open'] = $scene('why-open', array_replace($asleep, ['disk2' => $shut + $home['disk2']]), $zfs, $folders, ['before' => $home, 'none' => true, 'luks' => ['disk2'], 'then' => function (HippoBench $b, array $ini) use ($now): void {
    $b->write($ini['disk2']['device'] . '1', 0, str_repeat("\0", 32768));
    $b->ini($ini);
    hippoWhyJob(['disk2'], $b->paths(), fn (): array => ['patients' => [['name' => 'disk2', 'cases' => [['sit' => 'lost', 'level' => 'bad', 'p' => ['name' => 'disk2', 'was' => 'luks:xfs']]]]]], fn (): bool => true);
    writeAtomic(hippoWhyFile(), jsonEncode(array_map(fn (array $x): array => ['t' => $now - 300] + $x, hippoWhyKept())), 0600, 0, 0);
}]);
// a disk that could never be mounted here, examined all the same
$out['hippocrash-blind'] = $scene('blind', array_replace($asleep, ['reise' => ['fsStatus' => $shut['fsStatus']] + $home['reise']]), $zfs, $folders, ['before' => array_replace($home, ['reise' => ['fsStatus' => $shut['fsStatus']] + $home['reise']]), 'plan' => '0 14 1 * *']);
// the same, right after a restart and not examined since: the mark is gone, and nobody can know it yet
$out['hippocrash-restart'] = $scene('restart', array_replace($asleep, ['disk2' => ['fsStatus' => 'Unmountable: wrong or no file system'] + $home['disk2']]), $zfs, $folders, ['before' => $home, 'then' => function (HippoBench $b): void {
    $b->write('md2p1', 0, str_repeat("\0", 4));
    $GLOBALS['hippoBoot'] = 'boot-2';
}]);
$dead = $pool('cache', '11', [$dev('nvme0n1p1'), $dev('nvme1n1p1', 'FAULTED', ['aux' => 'ERR_EXCEEDED'])]) + $pool('downloads', POOL, [$dev('sdf1')]);
$out['hippocrash-pool'] = $scene('pool', $asleep, $dead, $folders, ['before' => $home, 'zfs_before' => $zfs]);
$out['hippocrash-split'] = $scene('split', $asleep, $pool('cache', '11', [$dev('nvme0n1p1'), $dev('nvme1n1p1')], 'mirror', '400') + $pool('downloads', POOL, [$dev('sdf1')]), $folders, ['before' => $home, 'zfs_before' => $zfs]);
$out['hippocrash-disabled'] = $scene('disabled', array_replace($asleep, ['disk1' => ['status' => 'DISK_DSBL', 'numErrors' => '2048'] + $home['disk1']]), $zfs, $folders, ['before' => $home]);
$out['hippocrash-exposed'] = $scene('exposed', array_replace($asleep, ['parity' => ['status' => 'DISK_DSBL', 'numErrors' => '2048'] + $home['parity'], 'disk1' => ['numErrors' => '20'] + $home['disk1']]), $zfs, $folders, ['before' => $home]);
$out['hippocrash-gone'] = $scene('gone', $asleep, $zfs, $folders, ['before' => $home, 'away' => ['sdd']]);
$out['hippocrash-sick'] = $scene('sick', array_replace($asleep, ['disk2' => ['numErrors' => '40', 'temp' => '47'] + $home['disk2']]), $zfs, $folders, ['before' => $home, 'smart' => ['disk2' => [5 => 12, 197 => 24]], 'tests' => ['disk2' => [[1, 0x79, 52292, 1953525168]]]]);
// the disk file and the self-tests
$out['hippocrash-never'] = $scene('never', $home, $zfs, $folders, ['none' => true]);
$out['hippocrash-table'] = $scene('table', $asleep, $zfs, $folders, ['before' => $home, 'real' => true, 'exams' => [27 * 86400 => null, 3 * 3600 => $wipe('sdf')]]);
$out['hippocrash-table-array'] = $scene('table-array', $asleep, $zfs, $folders, ['before' => $home, 'real' => true, 'exams' => [27 * 86400 => null, 3 * 3600 => $wipe('sdd')], 'then' => fn (HippoBench $b) => $b->kernel('sdd', [], SOLD[8])]);
$out['hippocrash-table-after'] = $scene('table-after', array_replace($asleep, ['downloads' => ['fsStatus' => 'Unmountable: unsupported or no file system'] + $home['downloads']]), array_diff_key($zfs, ['downloads' => 1]), $folders,
    ['before' => $home, 'real' => true, 'zfs_before' => $zfs, 'exams' => [27 * 86400 => null, 3 * 3600 => $wipe('sdf')], 'then' => function (HippoBench $b): void { $b->kernel('sdf', [], SOLD[4]); $GLOBALS['hippoBoot'] = 'boot-2'; }]);
$out['hippocrash-changed'] = $scene('changed', $asleep, $zfs, $folders, ['before' => $home, 'real' => true, 'exams' => [27 * 86400 => null, 3 * 3600 => function (HippoBench $b) use ($tells): void {
    [$start, $end] = hippoMakeGpt([[2048, 4196351], [4196352, intdiv(SOLD[4], 512) - 34]], SOLD[4], id: 'another');
    $b->write('sdf', 0, substr($start, 0, 32768));
    $b->write('sdf', SOLD[4] - 33 * 512, substr($end, -33 * 512));
    $b->write('sdf1', 0, str_repeat("\0", HIPPO_MIB));
    $b->write('sdf1', 1080, "\x53\xef");            // … and formatted: an ext4 begins there
    $tells($b, 'sdf');
}]]);
// its file system is gone with the table: neither he nor the sheet helps
$out['hippocrash-table-lost'] = $scene('table-lost', $asleep, $zfs, $folders, ['before' => $home, 'real' => true, 'exams' => [27 * 86400 => null, 3 * 3600 => fn (HippoBench $b) => [$b->write('md2p1', 0, str_repeat("\0", 2 * HIPPO_MIB)), $b->write('sdd', 0, str_repeat("\0", 32768))]]]);
// the good table is back by hand, and the server still works with the foreign one
$out['hippocrash-table-lag'] = $scene('table-lag', $asleep, $zfs, $folders, ['before' => $home, 'real' => true, 'exams' => [27 * 86400 => null, 3 * 3600 => fn (HippoBench $b) => $b->kernel('sdd', [[1, HIPPO_MIB, 4 << 40]], SOLD[8])]]);
foreach (['heads' => true, 'heads-off' => false] as $n => $on) {
    $out["hippocrash-$n"] = $scene($n, $asleep, $zfs, $folders, ['before' => $home, 'luks' => ['disk1', 'disk2'], 'heads' => $on]);
}
// an old ZFS's signature beside an XFS: seen for the first time the other day; and in an entry from before 2.1.2, which doesn't say whose it is
$out['hippocrash-beside'] = $scene('beside', $asleep, $zfs, $folders, ['before' => $home, 'exams' => [27 * 86400 => null, 3 * 3600 => function (HippoBench $b): void {
    $b->write('md1p1', 258048, "\x0c\xb1\xba\0\0\0\0\0");
    $b->marks['md1p1'][] = [258048, 8, '1620400317', 'zfs_member'];
}], 'then' => function () use ($home): void {
    hippoFileChange(function (array $f) use ($home): array { $f['disks'][diskstateId($home['disk2'])]['besides'] = [[null, 'zfs_member', 0]]; return $f; });
}]);
// an encrypted disk, no header kept: `wipefs` took its marks alone (the way back is on the sheet), or the whole beginning is gone (there is none)
$out['hippocrash-mark'] = $scene('mark', $asleep, $zfs, $folders, ['before' => $home, 'luks' => ['disk1', 'disk2'], 'heads' => false, 'exams' => [27 * 86400 => null, 3 * 3600 => function (HippoBench $b): void {
    array_map(fn (int $at) => $b->write('md1p1', $at, str_repeat("\0", 6)), [0, 16384]);
}]]);
// another mark at its beginning, the header itself not read this time, and still open with the one the record knows
$out['hippocrash-mark-held'] = $scene('mark-held', $asleep, $zfs, $folders, ['before' => $home, 'luks' => ['disk1', 'disk2'], 'heads' => false, 'exams' => [27 * 86400 => null, 3 * 3600 => function (HippoBench $b): void {
    $b->write('md1p1', 0, 'XFSB' . str_repeat("\0", 40956));
    $b->marks['md1p1'] = [[0, 4, 'aaaaaaaa-0001-4000-8000-000000000001']];
    $b->say['md1p1']['start'] = [1, ''];
}]]);
$out['hippocrash-head-lost'] = $scene('head-lost', $asleep, $zfs, $folders, ['before' => $home, 'luks' => ['disk1', 'disk2'], 'heads' => false, 'exams' => [27 * 86400 => null, 3 * 3600 => fn (HippoBench $b) => $b->write('md1p1', 0, str_repeat("\0", 40960))]]);
$out['hippocrash-tests'] = $scene('tests', $asleep, $zfs, $folders, ['before' => $home, 'tests' => ['disk2' => [[2, 0x19, 52268]], 'parity' => [[2, 0x79, 29764, 1953525168]]], 'then' => function (HippoBench $b, array $ini) use ($now, $selftest): void {
    $b->ini($ini);
    $b->say['sdc']['about'] = $selftest($ini['disk1'], []);
    hippoTestJob(['start', 'disk1', 'long'], $b->paths(), $now - 5 * 3600);
    $b->say['sdc']['progress'] = $selftest($ini['disk1'], [], 6);
    hippoTestJob(['look'], $b->paths(), $now - 60);
}]);
$low = $pool('cache', '11', [$dev('nvme0n1p1'), $dev('nvme1n1p1')], 'mirror', '400') + $pool('downloads', POOL, [$dev('sdf1')]);
$out['hippocrash-oldstate'] = $scene('oldstate', $asleep, $low, $folders, ['before' => $home, 'zfs_before' => $zfs, 'first' => 60, 'steps' => [55 * 86400], 'mid' => [[50 * 86400, $low], [86400, $low]]]);
// his new look failed: what the page has is five days old (the state's own times move with the pictures: tools/ui-shots)
$out['hippocrash-failed'] = ['looking' => false, 'mapping' => false, 'trouble' => 'failed'] + $out['hippocrash'];
$out['hippocrash-unknown'] = $scene('unknown', array_replace($asleep, ['disk1' => ['status' => 'DISK_WRONG'] + $home['disk1']]), $zfs, $folders, ['before' => $home]);
$sync = ['mdResyncPos' => (string) (3 * TB), 'mdResyncSize' => (string) (8 * TB), 'mdResync' => (string) (8 * TB), 'mdResyncDt' => '10', 'mdResyncDb' => '1800000', 'mdResyncAction' => 'recon D1'];
$out['hippocrash-rebuild'] = $scene('rebuild', array_replace($home, ['disk1' => ['status' => 'DISK_INVALID', 'id' => 'DEMO-HDD-10TB_D009', 'idSb' => 'DEMO-HDD-10TB_D009'] + $home['disk1']]), $zfs, $folders, ['before' => $home, 'var' => $sync]);
$out['hippocrash-pools'] = $scene('pools', array_intersect_key($home, ['cache' => 1, 'cache2' => 1, 'downloads' => 1]), $zfs, array_intersect_key($folders, ['cache' => 1, 'downloads' => 1]), ['var' => ['mdState' => 'STOPPED']]);
$out['hippocrash-noparity'] = $scene('noparity', array_diff_key($home, ['parity' => 1]), $zfs, $folders);
$out['hippocrash-stopped'] = $scene('stopped', $home, $zfs, $folders, ['var' => ['fsState' => 'Stopped', 'mdState' => 'STOPPED']]);
$out['hippocrash-maintenance'] = $scene('maintenance', $home, $zfs, $folders, ['var' => ['startMode' => 'Maintenance']]);
// a big one: 24 array disks, two parity disks, six pools
$big = ['parity' => $parity('parity', 'sdb', 'DEMO-HDD-18TB_P001', 18), 'parity2' => $parity('parity2', 'sdba', 'DEMO-HDD-18TB_P002', 18)];
$where = [];
$shares = ['Familienfotos', 'Dokumente', 'Familienfilme', 'Musik', 'Familienserien', 'Schule', 'Archiv', 'Hoerbuecher'];
for ($i = 1; $i <= 24; $i++) {
    $big["disk$i"] = $disk("disk$i", 'sdc' . chr(96 + $i), sprintf('DEMO-HDD-18TB_D%03d', $i), 18, $i % 3 === 0 ? ['spundown' => '1'] : []);
    $where["disk$i"] = array_slice([...$shares, ...$shares], $i % 8, 2 + $i % 4);
}
$bigZfs = [];
foreach (['cache' => 2, 'apps' => 2, 'vms' => 2, 'media' => 3, 'downloads' => 1, 'backup' => 4] as $n => $c) {
    $devs = [];
    for ($i = 1; $i <= $c; $i++) {
        $d = $disk($i === 1 ? $n : "$n$i", 'nvme' . crc32($n) % 100 . $i . 'n1', sprintf('DEMO-NVME-4TB_%s%02d', strtoupper($n[0]), $i), 4, $ssd + ['uuid' => (string) crc32($n), 'fsSize' => (string) (4 * TB)]);
        $big[$d['name']] = $i === 1 ? $d : $second($d);
        $devs[] = $dev("{$d['device']}p1");
    }
    $bigZfs += $pool($n, (string) crc32($n), $devs, $c > 2 ? 'raidz' : 'mirror');
    $bigZfs[$n]['vdevs'][$n]['vdevs'] = $c > 2 ? ['raidz1-0' => ['name' => 'raidz1-0'] + reset($bigZfs[$n]['vdevs'][$n]['vdevs'])] : $bigZfs[$n]['vdevs'][$n]['vdevs'];
    $where[$n] = ['cache' => ['appdata'], 'apps' => ['system'], 'vms' => ['domains'], 'media' => ['Familienserien'], 'downloads' => ['Downloads'], 'backup' => ['UnraidSecretaryOffice']][$n];
}
foreach ($big as $n => $d) {
    $big[$n]['temp'] = $d['spundown'] === '1' ? '*' : (string) ((str_starts_with($d['device'], 'nvme') ? 38 : 29) + crc32((string) $n) % 11);
}
$awake = array_map(fn ($d) => ['spundown' => '0', 'temp' => $d['temp'] === '*' ? '33' : $d['temp']] + $d, $big);
$out['hippocrash-big'] = $scene('big', $big, $bigZfs, $where, ['before' => $awake, 'smart' => ['disk7' => [199 => 21], 'disk14' => [5 => 12, 197 => 8]]]);

foreach ($out as $name => $state) {
    file_put_contents("$repo/tests/ui/demo/$name.json", json_encode($state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
    echo str_pad($name, 26), ' ', implode(' ', array_map(fn ($p) => "{$p['name']}:{$p['verdict']}" . ($p['cases'] ? '(' . implode(',', array_column($p['cases'], 'sit')) . ')' : '') . "/{$p['loss']['one']}:{$p['loss']['why']}", array_slice($state['patients'], 0, 9))), "\n";
}
// the click test: a server where every kind of card, board and row is there to be clicked
$mix = $scene('mix', array_replace($asleep, ['disk2' => ['fsStatus' => 'Unmountable: wrong or no file system'] + $home['disk2'], 'disk1' => ['status' => 'DISK_OK'] + $home['disk1']]), $dead, $folders, ['before' => $home, 'zfs_before' => $zfs, 'smart' => ['disk1' => [199 => 9]], 'luks' => ['disk1'], 'heads' => true, 'plan' => '30 14 * * 0',
    'exams' => [27 * 86400 => null, 3 * 3600 => $wipe('sdf')]]);
file_put_contents("$repo/tests/ui/states/hippocrash.json", json_encode($mix, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
exec('rm -rf ' . escapeshellarg($tmp));
