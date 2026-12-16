<?php
declare(strict_types=1);

/*
 * The way back from a USB disk of plain files on another server (a whole trial of 2026-12-16): what his page says once the
 * disk is plugged in and once it is connected, the disk's states on the row of a share that has no snapshot, what to do
 * where a share or the VM service is missing. The page runs under node (tests/newserver.js), the disk is ufWorld()'s.
 */

/** His page's row of a disk of plain files connected for restore */
function usbWayRow(array $more = []): array
{
    return array_replace(['key' => 'ro-' . UF_ID, 'id' => UF_ID, 'name' => 'USO-7e57', 'kind' => 'usb', 'mode' => 'files', 'own' => false, 'ok' => true, 'present' => true, 'asleep' => false,
        'server' => 'OldBox', 'connected' => 5, 'last' => null, 'newest' => null, 'label' => 'USO-7e57', 'fs_uuid' => UF_UUID, 'reading' => false,
        'list' => ['time' => 9, 'source' => 'look', 'units' => 8, 'kinds' => ['share' => 5, 'app' => 2, 'vm' => 1], 'states' => 16, 'newest' => 8, 'oldest' => null, 'suspect' => 0, 'unfinished' => 0, 'odd' => 0, 'cut' => false]], $more);
}

/** Point 1 and 2: what his state knows of a disk with nothing mounted - its label before any look, then whose, how much, and for which share and folder */
function testUsbWayState(): void
{
    $tmp = (string) realpath(sys_get_temp_dir()) . '/office-tests-usbway-' . getmypid();
    exec('rm -rf ' . escapeshellarg($tmp));
    $w = ufWorld($tmp, false);
    try {
        $root = "$tmp/disk/Tower";
        $old = $w['server'];
        ufState($root, 'Shares/Fotos', '2026-12-01_0300', 1, $old, ['a.jpg' => 'a']);
        ufState($root, 'Shares/Fotos', '2026-12-09_0300', 2, $old, ['a.jpg' => 'b']);
        ufState($root, 'Shares/UnraidSecretaryOffice', '2026-12-09_0300', 3, $old, ['backup/x' => 'x'], ['unit' => ['kind' => 'share', 'name' => 'UnraidSecretaryOffice', 'place' => true]]);
        ufState($root, 'Apps/web', '2026-12-09_0300', 4, $old, ['appdata/web/c' => 'c'], ['parts' => ['appdata/web']]);
        $st = rstState(['enabled' => false], rsEngine([]), []);
        same('usb way: a disk of the office\'s plugged in and never looked at - its label is known from the device links, nothing mounted', [1, ['USO-7e57'], []],
            [$st['unknown'], $st['plugged'] ?? null, $w['log']()]);
        rstLook();
        rsfConnect(['disk' => UF_UUID]);
        $w['log']();
        $st = rstState(['enabled' => false], rsEngine([]), []);
        same('usb way: … connected - how many shares, apps and VMs have a state on it (the backup place apart), nothing left to look at', [['share' => 1, 'app' => 1, 'vm' => 0], 'OldBox', []],
            [$st['rows'][0]['list']['kinds'] ?? null, $st['rows'][0]['server'], $st['plugged'] ?? null]);
        $folder = fn (string $p): array => ['path' => $p, 'snaps' => 0];
        $m = rsfMark(['apps' => [['name' => 'web', 'folders' => [$folder('/mnt/user/appdata/web')], 'shares' => [$folder('/mnt/user/Fotos')]], ['name' => 'other', 'folders' => [$folder('/mnt/user/appdata/other')], 'shares' => []]],
            'vms' => [['name' => 'win', 'folders' => [$folder('/mnt/user/domains/win')]]], 'shares_back' => [$folder('/mnt/user/Fotos'), $folder('/mnt/user/Filme')]]);
        $t = (int) strtotime('2026-12-09 03:00');
        $has = fn (int $n): array => ['n' => $n, 'disks' => ['USO-7e57'], 'present' => true, 'newest' => $t];
        $k = function (?array $x): ?array {
            $x !== null && ksort($x);
            return $x;
        };
        same('usb way: the share and each folder of an app or VM know the states on the disk - by the share\'s own unit or the app\'s; what it doesn\'t have: none; nothing mounted for it',
            [$k($has(2)), null, $k($has(1)), $k($has(2)), null, null, []],
            [$k($m['shares_back'][0]['usb']), $m['shares_back'][1]['usb'], $k($m['apps'][0]['folders'][0]['usb']), $k($m['apps'][0]['shares'][0]['usb']), $m['apps'][1]['folders'][0]['usb'],
             $m['vms'][0]['folders'][0]['usb'], $w['log']()]);
    } finally {
        $w['stop']();
    }
}

/** Points 1 to 3 on his page: plugged in, connected, a share whose only states are on the disk, a share that isn't here */
function testUsbWayPage(): void
{
    $tmp = hardeningTmp('usbway');
    $tg = fn (array $more): array => ['targets' => $more + ['rows' => [], 'found' => [], 'unknown' => 0, 'plugged' => [], 'looked' => null, 'kopia' => null]];
    $found = ['fs_uuid' => UF_UUID, 'label' => 'USO-7e57', 'model' => 'Elements', 'size' => 4, 'id' => UF_ID, 'mode' => 'files', 'server_name' => 'OldBox', 'created' => '', 'whose' => 'other_server'];
    $share = fn (string $n, array $more): array => $more + ['name' => $n, 'path' => "/mnt/user/$n", 'exists' => true, 'asleep' => false, 'places' => [], 'snaps' => 0, 'newest' => null, 'kopia' => null, 'at_partner' => [],
        'pulled' => 0, 'fill' => null, 'whole_of' => [], 'folders_of' => [], 'vms' => [], 'old' => null, 'mode' => 'off', 'protection' => null, 'protection_note' => null, 'usb' => null];
    $usb = ['n' => 2, 'newest' => 8, 'disks' => ['USO-7e57'], 'present' => true];
    $unit = fn (string $n): array => ['dir' => "Shares/$n", 'kind' => 'share', 'name' => $n, 'place' => false, 'current' => null, 'unfinished' => false, 'unclear' => [], 'parts' => [],
        'states' => [['state' => '2026-12-09_0300', 'seq' => 2, 'time' => 8, 'finished' => 8, 'files' => 1, 'bytes' => 2, 'missed' => 0, 'live' => false, 'suspect' => false, 'doubt' => false]]];
    $cases = [
        'empty' => newServerState($tg([])),
        'plugged' => newServerState($tg(['unknown' => 1, 'plugged' => ['USO-7e57']])),
        'looked' => newServerState($tg(['found' => [$found]])),
        'nobodys' => newServerState($tg(['found' => [['id' => null, 'whose' => 'none'] + $found]])),
        'connected' => newServerState($tg(['rows' => [usbWayRow()]])),
        'shares' => newServerState($tg(['rows' => [usbWayRow()]]) + ['bases' => ['disk1', 'cache', 'tank'], 'shares_back' => [$share('Fotos', ['usb' => $usb]), $share('Filme', []),
            $share('p1-Büro Ablage', ['exists' => false, 'usb' => $usb, 'old' => ['primary' => 'tank', 'secondary' => null, 'mover' => null, 'allocator' => 'highwater', 'split' => 'any', 'floor' => null, 'include' => [], 'exclude' => [], 'smb' => 'yes', 'security' => 'public', 'nfs' => 'no', 'missing_pools' => []]])],
            'apps' => [['id' => 'web', 'name' => 'web', 'containers' => [], 'templates' => [], 'compose' => null, 'dumps' => [], 'sqlite' => [], 'files' => [], 'nextcloud' => [], 'needs' => [], 'kopia' => [], 'shares' => [], 'at_partner' => [], 'versions' => [], 'present' => true,
                'folders' => [['path' => '/mnt/user/appdata/web', 'share' => 'appdata', 'whole' => false, 'exists' => false, 'asleep' => false, 'places' => [], 'snaps' => 0, 'containers' => ['web'], 'protection' => null, 'protection_note' => null, 'usb' => $usb]]]],
            'ask' => ['target' => 'ro-' . UF_ID, 'answer' => ['ok' => true, 'target' => 'ro-' . UF_ID, 'name' => 'USO-7e57', 'own' => false, 'present' => true, 'asleep' => false,
                'list' => ['time' => 9, 'source' => 'look', 'odd' => 0, 'cut' => false, 'more' => 0, 'units' => array_map($unit, ['Fotos', 'Videos', 'p1-Büro Ablage', 'R&D'])]]]]),
    ];
    foreach (['de', 'en', 'it', 'fr', 'es'] as $lang) {
        $r = newServerNode($tmp, ['states' => $cases], $lang);
        if ($r === null) {
            return;
        }
        $s = $r['states'];
        $text = fn (array $l): string => implode(' ', $l);
        $bar = fn (string $c): array => array_values(array_filter($s[$c]['notices'], fn ($x) => trim($x) !== ''));
        same("usb way page ($lang): every word is there, no placeholder left", [[], []], [$r['missing'], array_values(preg_grep('/\{\w+\}|\bundefined\b|\bNaN\b/', array_merge(...array_map(fn ($x) => [...$x['notices'], $x['bubble'], ...$x['usb']['tile'], ...$x['usb']['section'], ...($x['dialog'] ?? [])], array_values($s)))))]);
        if ($lang !== 'de') {
            continue;
        }
        $new = 'Die Backup-Disk USO-7e57 ist angesteckt.';
        same('usb way page: a backup disk plugged in - first on the page, with the way to it; bubble and bar never say «no packages» and «Onto a new server» beside it',
            [[$new, '[Zu den USB-Disks]'], [$new, '[Zu den USB-Disks]'], true, false], [$bar('plugged'), $bar('looked'), str_starts_with($s['plugged']['bubble'], $new), (bool) preg_match('/keine Pakete|neuen Server/', $s['plugged']['bubble'] . $s['looked']['bubble'])]);
        check('usb way page: … the tile names it, the section says neither «none known» nor leaves out its name', $s['plugged']['usb']['tile'] === ['1 USB-Disk', 'USO-7e57 angesteckt'] && str_contains($text($s['plugged']['usb']['section']), $new)
            && !str_contains($text($s['plugged']['usb']['section']), 'keine Backup-Disk bekannt'), json_encode($s['plugged']['usb'], JSON_UNESCAPED_UNICODE));
        $is = 'Die Backup-Disk von OldBox ist verbunden: 5 Shares, 2 Apps, 1 VM.';
        same('usb way page: connected - whose disk, what is on it, «States…»; the tile the same', [[$is, '[Stände…]', '[Auf einen neuen Server]'], $is, 'Disk von OldBox verbunden'],
            [$bar('connected'), $s['connected']['bubble'], $s['connected']['usb']['tile'][1]]);
        check('usb way page: no disk, or one that only has the label - as before', str_contains($text($s['empty']['notices']), 'Hier liegen keine Pakete') && $s['empty']['notices'] === $s['nobodys']['notices'] && $s['empty']['usb']['tile'][0] === 'keine bekannt', $text($s['nobodys']['notices']));

        $f = $text($s['shares']['shares']['Fotos']);
        check('usb way page: a share without a snapshot whose states are on the disk - named on its row, with «Bring back» (what step 5 of the move promises)',
            str_contains($f, 'Auf der USB-Disk USO-7e57: 2 Stände, der neuste vom D8.') && str_contains($f, '[Ganzen Share zurück…]') && str_contains($f, '[Ordner davon…]') && !str_contains($f, 'Noch kein lokaler Snapshot'), $f);
        check('usb way page: … a share the disk doesn\'t have - no button, no word of it', !str_contains($x = $text($s['shares']['shares']['Filme']), '[') && !str_contains($x, 'USB-Disk'), $x);
        check('usb way page: … an app\'s folder the same', str_contains($x = $text($s['shares']['apps']['web']), 'Auf der USB-Disk USO-7e57: 2 Stände') && str_contains($x, '[Zurückholen…]'), $x);

        $d = $s['shares']['dialog'] ?? [];
        $at = fn (string $n): string => preg_match('/' . preg_quote($n, '/') . ' (.*?)(?=> (?:Videos|p1-Büro Ablage|R&D) |$)/s', $text($d), $m) ? $m[1] : $text($d);
        $create = 'Leg ihn zuerst in Unraid an: Shares → Add Share, Name';
        check('usb way page: «States…» of a share that is here - «Bring back…», no word of making one', str_contains($at('Fotos'), '[Zurückholen…]') && !str_contains($at('Fotos'), $create), $at('Fotos'));
        check('usb way page: … of one that isn\'t here - no button, but why and what to do', !str_contains($at('Videos'), '[Zurückholen…]') && str_contains($at('Videos'), "$create Videos") && !str_contains($at('Videos'), 'mkdir'), $at('Videos'));
        $cmd = 'mkdir -m 777 "/mnt/tank/p1-Büro Ablage" && chown nobody:users "/mnt/tank/p1-Büro Ablage"';
        check('usb way page: … with a name Unraid refuses - the command to copy, on the pool it lay on; on its own row as well', str_contains($at('p1-Büro Ablage'), $cmd) && str_contains($text($s['shares']['shares']['p1-Büro Ablage']), $cmd), $at('p1-Büro Ablage'));
        check('usb way page: … a name he never takes for a share - said, with «Browse…» instead of a command that would lead nowhere', !str_contains($at('R&D'), 'mkdir') && str_contains($at('R&D'), 'Sein Name hat Zeichen'), $at('R&D'));
    }
}

/**
 * Point 4: a VM from the disk while the VM service is off - the plan stops at that one sentence, before the disk is even opened.
 * (It copied the disks and left the VM undefined; with the service on afterwards those very disks blocked the second try.)
 */
function testUsbWayVmOff(): void
{
    $tmp = (string) realpath(sys_get_temp_dir()) . '/office-tests-usbvmoff-' . getmypid();
    exec('rm -rf ' . escapeshellarg($tmp));
    $w = ufWorld($tmp, false);
    try {
        ufState("$tmp/disk/Tower", 'VMs/win', '2026-12-09_0300', 1, $w['server'], ['domains/win/vdisk1.img' => 'x'], ['parts' => ['domains/win']]);
        rstLook();
        rsfConnect(['disk' => UF_UUID]);
        $w['log']();
        $GLOBALS['rs']['vm_states'] = null;
        $GLOBALS['rs']['settings'] = [];
        $GLOBALS['rs']['ctx'] = ['user' => "$tmp/user", 'mnt' => "$tmp/mnt", 'fs' => [], 'settings' => [], 'shares_ini' => [], 'now' => []];
        $p = $w['try'](fn () => rsfPlanStart(['usb' => 'ro-' . UF_ID, 'unit' => 'VMs/win', 'state' => '2026-12-09_0300'], '20261216-180000'));
        same('usb way: a VM with the VM service off - blocked with exactly that (never the missing share first), nothing to run, the disk not opened for it',
            [['restore_vm_service_off'], [], [], []], is_array($p) ? [array_column($p['blockers'], 'key'), $p['steps'], $p['notes'], $w['log']()] : [$p]);
        $tmp2 = hardeningTmp('usbvmoff');
        $r = newServerNode($tmp2, ['states' => ['off' => newServerState(['plan' => is_array($p) ? $p : []])]], 'de');
        if ($r !== null) {
            same('usb way: … and the dialog says only how to switch it on', [['error restore_vm_service_off'], 'Schalte zuerst den VM-Dienst ein: ⟦Settings⟧ → ⟦VM Manager⟧ → ⟦Enable VMs⟧: ⟦Yes⟧ → ⟦Apply⟧. Komm dann hierher zurück.'],
                [$r['states']['off']['plan']['view'] ?? null, readJson(OFFICE_WEB . '/desks/restore/lang/de.json')['errors.restore_vm_service_off'] ?? null]);
        }
    } finally {
        $w['stop']();
    }
}

/** Point 5: for a backup disk he comes alone - never with Mr. Backupsy, whose missing setup is then a «must» of the Team Lead's */
function testUsbWayHire(): void
{
    $tmp = (string) realpath(sys_get_temp_dir()) . '/office-tests-usbhire-' . getmypid();
    exec('rm -rf ' . escapeshellarg($tmp));
    $w = ufWorld($tmp, false);
    try {
        $fit = function (): array {
            $f = rsFit(['time' => 1, 'apps' => [], 'vms' => []], [], [], ['zfs' => ['cache'], 'btrfs' => []], ['share' => '', 'from' => 'settings']);
            return [$f['ok'], $f['why'], $f['params']['alone'] ?? null];
        };
        $is = [true, 'backup_disk', true];
        $plugged = $fit();
        ufState("$tmp/disk/Tower", 'Shares/Fotos', '2026-12-01_0300', 1, $w['server'], ['a.jpg' => 'a']);
        rsfConnect(['disk' => UF_UUID]);
        $connected = $fit();
        unlink("$tmp/devdisk/by-label/USO-7e57");
        same('usb way: a backup disk plugged in, connected, or connected and unplugged since - he comes, alone', [$is, $is, $is], [$plugged, $connected, $fit()]);
        rsfDisconnect('ro-' . UF_ID);
        same('usb way: … no disk of another server: with Mr. Backupsy, as before', [true, 'with_backup', null], $fit());
    } finally {
        $w['stop']();
    }
}

/**
 * Point 6: «Onto a new server» with a disk of plain files connected - its way only, Kopia behind one question, no sentence of
 * Kopia from step 4 on; a name Unraid refuses gets the command (he looks for the share by its own name). Without such a disk: as before.
 */
function testUsbWayMove(): void
{
    $tmp = hardeningTmp('usbwaymove');
    $tg = ['rows' => [usbWayRow()], 'found' => [], 'unknown' => 0, 'plugged' => [], 'looked' => 1, 'kopia' => null];
    $set = ['server' => ['set' => ['host' => 'OldBox', 'kopia' => true, 'place' => 'UnraidSecretaryOffice', 'vm_kopia' => [], 'vm_partner' => [],
        'shares' => array_map(fn ($n) => ['name' => $n, 'mode' => 'kopia', 'partner' => false], ['Büro Ablage', 'R&D', 'big'])]], 'run_time' => 5, 'bases' => ['disk1', 'tank']];
    $off = newServerState()['offsite'];
    $off = array_replace($off, ['from' => 'packages', 'enabled' => true, 'client' => 'root@tower', 'root' => '/uso', 'container' => 'kopia', 'flash' => 'tar', 'place' => array_replace($off['place'], ['how' => 'ok'])]);
    $place = fn (array $more): array => ['place' => $more + ['share' => 'UnraidSecretaryOffice', 'base' => '/mnt/user/UnraidSecretaryOffice/restore/' . UF_ID . '-place-20261216-100000/backup', 'asleep' => false, 'found' => true, 'from' => 'settings', 'snaps' => 0]];
    $from = fn (string $f, string $id): array => $place(['target' => ['id' => $id, 'name' => 'USO-7e57', 'from' => $f, 'server' => 'OldBox', 'time' => 5, 'top' => '/x']]);
    $cases = [
        'none'  => newServerState(),                                                                                      // no disk: Kopia's five parts open
        'conn'  => newServerState(['targets' => $tg]),
        'got'   => newServerState(['targets' => $tg, 'offsite' => $off] + $from('files@' . str_repeat('f', 16), 'ro-' . UF_ID) + $set),
        'gone'  => newServerState(['targets' => ['rows' => []] + $tg, 'offsite' => $off] + $from('files@' . str_repeat('f', 16), 'ro-' . UF_ID) + $set),      // fetched, the disk disconnected since
        'kopia' => newServerState(['targets' => $tg, 'offsite' => $off] + $from('root@tower', 'b1b2c3d4') + $set),           // fetched from an encrypted disk: as before
    ];
    foreach (['de', 'en', 'it', 'fr', 'es'] as $lang) {
        $r = newServerNode($tmp, ['states' => $cases], $lang);
        if ($r === null) {
            return;
        }
        $w = array_map(fn ($x) => is_string($x) ? str_replace(['⟦', '⟧'], '', $x) : $x, langFile(OFFICE_WEB . "/desks/restore/lang/$lang.json"));
        $m = array_map(fn ($x) => $x['move'], $r['states']);
        same("usb way move ($lang): every word is there, no placeholder left", [[], []], [$r['missing'], array_values(preg_grep('/\{\w+\}|\bundefined\b|\bNaN\b/', array_merge(...array_values($m))))]);
        // what is seen (not folded) of steps 3 to 7: Kopia is named there only without the disk
        $open = fn (string $c): array => array_values(array_filter(array_slice($m[$c], (int) array_search($w['move.s3'], $m[$c], true)), fn ($l) => !str_starts_with($l, '> ')));
        $kopia = fn (string $c): array => array_values(preg_grep('/kopia|3 b\)/i', $open($c)));
        same("usb way move ($lang): from step 3 on nothing seen speaks of Kopia or of 3 b) - connected, fetched, and fetched with the disk gone again", [[], [], []], [$kopia('conn'), $kopia('got'), $kopia('gone')]);
        check("usb way move ($lang): … it is all there behind one question", in_array('> ' . ($w['move.s3_elsewhere'] ?? '?'), $m['conn'], true) && in_array('> ' . $w['move.s3_kopia'], $m['conn'], true) && in_array('> ' . $w['move.s3_kopia'], $m['got'], true));
        check("usb way move ($lang): no disk, or the place out of an encrypted one - Kopia's parts open as before, step 5 and 6 with its paths",
            in_array($w['move.s3_kopia'], $m['none'], true) && in_array($w['move.s5_path'], $m['none'], true) && in_array($w['move.s6_root'], $m['none'], true)
            && in_array($w['move.s3_kopia'], $m['kopia'], true) && in_array($w['move.s5_path'], $m['kopia'], true) && (bool) preg_grep('/^' . preg_quote(explode('{', $w['move.odd_name'])[0], '/') . '/', $m['kopia']));
        if ($lang !== 'de') {
            continue;
        }
        $cmd = 'mkdir -m 777 "/mnt/tank/Büro Ablage" && chown nobody:users "/mnt/tank/Büro Ablage"';
        check('usb way move: a share\'s name Unraid refuses - the command instead of «a similar name»; none for a name he doesn\'t take', in_array($cmd, $m['got'], true) && !preg_grep('/ähnlichen Namen/', $m['got']) && !preg_grep('/mkdir.*R&D/', $m['got']), implode("\n", $m['got']));
        same('usb way move: the place fetched is said once', [1, 1], [count(preg_grep('/Backup-Ablage ist (zurück|von der USB-Disk)/', $m['got'])), count(preg_grep('/Backup-Ablage ist (zurück|von der USB-Disk)/', $m['gone']))]);
        check('usb way move: … the way goes on with step 5, without Kopia\'s steps', in_array('Die Backup-Ablage von OldBox ist zurück. Weiter geht es bei Schritt 5.', $m['got'], true), $m['got'][2] ?? '');
    }
}

/** Point 7: an app's dumps - «play them back» only where the database's folder didn't come, whole; else they are the spare */
function testUsbWayDumps(): void
{
    $spare = fn (array $m, array $dumps, array $parts, array $missed = [], bool $holds = true): ?bool => function_exists('rsDumpsSpare') ? rsDumpsSpare($m, $dumps, $parts, $missed, fn (): bool => $holds) : null;
    $box = fn (string $name, string $image, array $mounts, array $env = []): array => ['name' => $name, 'image' => $image, 'inspect' => ['Config' => ['Env' => $env],
        'Mounts' => array_map(fn ($b) => ['Type' => $b[2] ?? 'bind', 'Source' => $b[0], 'Destination' => $b[1], 'RW' => true], $mounts)]];
    $man = function (array $boxes, array $types): array {
        $m = ['kind' => 'app', 'name' => 'x', 'run' => 'r', 'containers' => $boxes, 'dumps' => [], 'files' => []];
        foreach ($types as $c => $t) {
            $m['dumps'][] = ['container' => $c, 'type' => $t];
            $m['files'][] = ['path' => "db/$c.sql.gz", 'what' => 'dump', 'container' => $c, 'bytes' => 1, 'run' => 'r'];
        }
        return $m;
    };
    $pg = $man([$box('db', 'postgres:16', [['/mnt/cache/appdata/im/pg', '/var/lib/postgresql/data']])], ['db' => 'postgres']);
    $pgIn = $man([$box('db', 'postgres:16', [['/mnt/user/appdata/im', '/var/lib/postgresql'], ['/mnt/user/media/wal', '/var/lib/postgresql/data/pg_wal']], ['PGDATA=/var/lib/postgresql/data/x'])], ['db' => 'postgres']);
    $my = $man([$box('db', 'mariadb:11', [['/mnt/user/dbs/my', '/var/lib/mysql']]), $box('web', 'x/web', [['/mnt/user/appdata/im', '/data']])], ['db' => 'mariadb']);
    $ls = $man([$box('db', 'lscr.io/linuxserver/mariadb:latest', [['/mnt/user/appdata/mariadb', '/config']])], ['db' => 'mariadb']);
    $vol = $man([$box('db', 'mongo:7', [['/var/lib/docker/volumes/m/_data', '/data/db', 'volume']])], ['db' => 'mongodb']);
    $two = $man([$box('a', 'postgres:16', [['/mnt/user/appdata/im/a', '/var/lib/postgresql/data']]), $box('b', 'mongo:7', [['/mnt/user/other/b', '/data/db']])], ['a' => 'postgres', 'b' => 'mongodb']);
    same('usb way dumps: the database\'s folder came with the app - its dumps are the spare (a folder in it, a share of its own, PGDATA below its bind, linuxserver\'s /config)',
        [true, true, true, true], [$spare($pg, ['db.sql.gz'], ['appdata/im']), $spare($my, ['db.sql.gz'], ['appdata/im', 'dbs/my']), $spare($pgIn, ['db.sql.gz'], ['appdata/im']), $spare($ls, ['db.sql.gz'], ['appdata/mariadb'])]);
    same('usb way dumps: it didn\'t come, something of it couldn\'t be read, a volume, one of two, a dump of nobody, no folder at all, one that came empty - «play them back» stays',
        [false, false, false, false, false, false, false, false, false], [$spare($my, ['db.sql.gz'], ['appdata/im']), $spare($pg, ['db.sql.gz'], ['appdata/im'], ['appdata/im/pg/base/1']), $spare($pg, ['db.sql.gz'], ['appdata/im'], ['appdata/im']),
            $spare($vol, ['db.sql.gz'], ['appdata/im']), $spare($two, ['a.sql.gz', 'b.sql.gz'], ['appdata/im']), $spare($pg, ['db.sql.gz', 'stray.sql.gz'], ['appdata/im']), $spare($pg, ['db.sql.gz'], []), $spare($pg, [], ['appdata/im']), $spare($pg, ['db.sql.gz'], ['appdata/im'], [], false)]);
    $de = langFile(OFFICE_WEB . '/desks/restore/lang/de.json');
    same('usb way dumps: … in words', ['Ihre Dumps ({n}: {names}) liegen im Ordner db des Pakets. Du brauchst sie nur, falls die Datenbank mit ihrem Ordner nicht startet.', true],
        [$de['after.usb_start_dumps_spare'] ?? null, str_contains((string) ($de['sn.start_share_dumps_spare'] ?? ''), 'nur, falls die Datenbank mit ihrem Ordner nicht startet')]);
}

/** Point 8 and 9: the small ones - the fetched place's server by name, its flash archive, where a share without a settings file lies, what a put back leaves */
function testUsbWaySmall(): void
{
    require_once OFFICE_DIR . '/src/api.php';
    $tmp = hardeningTmp('usbwaysmall');
    $base = '/mnt/user/UnraidSecretaryOffice/restore/' . UF_ID . '-place-20261216-100000/backup';
    $place = fn (string $server): array => ['place' => ['share' => 'UnraidSecretaryOffice', 'base' => $base, 'asleep' => false, 'found' => true, 'from' => 'settings', 'snaps' => 0,
        'target' => ['id' => 'ro-' . UF_ID, 'name' => 'USO-7e57', 'from' => 'files@62d5d7d0a1b2c3d4', 'server' => $server, 'time' => 5, 'top' => dirname($base)]]];
    $plan = ['kind' => 'files', 'blockers' => [], 'steps' => [], 'aside' => [], 'stops' => [], 'after' => [], 'notes' => [['key' => 'note.files_place', 'params' => ['path' => '/mnt/user/Fotos', 'primary' => 'array']]]];
    $cases = ['named' => newServerState($place('Tower') + ['flash' => ['path' => "$base/flash/flash.tar.gz", 'time' => 5, 'bytes' => 9], 'plan' => $plan]),
              'older' => newServerState($place('') + ['server' => ['set' => ['host' => 'OldBox', 'kopia' => false, 'place' => '', 'shares' => [], 'vm_kopia' => [], 'vm_partner' => []]]]),
              'pool'  => newServerState(['plan' => ['notes' => [['key' => 'note.files_place', 'params' => ['path' => '/mnt/user/Fotos', 'primary' => 'tank']]]] + $plan])];
    $r = newServerNode($tmp, ['states' => $cases], 'de');
    if ($r !== null) {
        $bar = fn (string $c): string => implode(' ', $r['states'][$c]['notices']);
        same('usb way small: the fetched place - whose it was by the server\'s name, never «files@62d5…» (one fetched before: the name in its own settings)', [true, true, false],
            [str_contains($bar('named'), 'Tower'), str_contains($bar('older'), 'OldBox'), str_contains($bar('named') . $bar('older'), 'files@')], $bar('named') . $bar('older'));
        same('usb way small: … the tile knows the flash archive in it', [false, true], [str_contains((string) $r['states']['named']['tiles']['flash'], 'kein'), $r['states']['named']['tiles']['flash'] !== $r['states']['older']['tiles']['flash']], json_encode($r['states']['named']['tiles'], JSON_UNESCAPED_UNICODE));
        same('usb way small: where Unraid places it - «aufs Array», a pool by its name', [true, false, true],
            [str_contains($v = implode(' ', $r['states']['named']['plan']['view'] ?? []), 'aufs Array.'), str_contains($v, 'auf array'), str_contains(implode(' ', $r['states']['pool']['plan']['view'] ?? []), 'auf tank.')], $v);
    }

    // … and hands it out, from exactly there
    $root = "$tmp/user";
    $at = "$root/UnraidSecretaryOffice/restore/" . UF_ID . '-place-20261216-100000/backup';
    mkdir("$at/flash", 0700, true);
    file_put_contents("$at/flash/flash.tar.gz", 'x');
    mkdir("$root/UnraidSecretaryOffice/restore/files/backup/flash", 0700, true);
    file_put_contents("$root/UnraidSecretaryOffice/restore/files/backup/flash/flash.tar.gz", 'x');
    $get = function (string $base, array $target = ['id' => 'x']) use ($root, $tmp): ?string {
        $st = ['flash' => ['path' => "$base/flash/flash.tar.gz"], 'place' => ['base' => $base, 'from' => 'settings'] + ($target ? ['target' => $target] : [])];
        return apiFlashFile($st, apiFlashShare($st, "$tmp/none.ini"), $root);
    };
    same('usb way small: the flash archive of a place fetched from a disk can be downloaded', realpath("$at/flash/flash.tar.gz"), $get($at));
    $other = "$root/UnraidSecretaryOffice/restore/b1b2c3d4-place-20261216-100000";
    symlink(dirname($at), $other);
    same('usb way small: … no other folder, none without the place\'s word, none behind a link, none by «..»', [null, null, null, null],
        [$get("$root/UnraidSecretaryOffice/restore/files/backup"), $get($at, []), $get("$other/backup"), $get(dirname($at) . '/../' . basename(dirname($at)) . '/backup')]);

    // a share without a settings file on the flash: where shares.ini says it lies
    $ctx = ['cfg' => ['Büro' => [], 'Set' => ['shareUseCache' => 'no']], 'shares_ini' => ['Büro' => ['useCache' => 'only', 'cachePool' => 'tank', 'floor' => '1000', 'exclusive' => 'yes'], 'Set' => ['useCache' => 'only', 'cachePool' => 'tank']],
            'disks' => ['tank' => ['name' => 'tank', 'fsFree' => '5000'], 'disk1' => ['name' => 'disk1', 'fsFree' => '70000']], 'asleep' => [], 'mnt' => "$tmp/mnt", 'user' => "$tmp/user", 'fs' => [], 'now' => [], 'settings' => []];
    $sp = fn (string $s): array => array_slice(array_values(rsShareSpace($s, $ctx)), 0, 3);
    same('usb way small: the room for a share made by hand - on its pool, less its floor, not the array\'s; a settings file that is there counts first',
        [['tank', null, 4000 * 1024], ['array', null, 70000 * 1024]], [$sp('Büro'), $sp('Set')]);

    $words = [];
    foreach (['de', 'en', 'it', 'fr', 'es'] as $l) {
        $w = langFile(OFFICE_WEB . "/desks/restore/lang/$l.json");
        $never = ['de' => '/nie geschrieben|wird nichts darauf geschrieben|Auf der Disk ändert sich nichts/', 'en' => '/nothing is (ever )?written|Nothing on the disk changes/', 'it' => '/non si scrive mai|si scrive nulla|Sul disco non cambia/',
                  'fr' => "/jamais écrit|rien n'y est écrit|Rien ne change sur le disque/", 'es' => '/nunca se escribe|no se escribe nada|En el disco no cambia/'][$l];
        $words[$l] = array_values(array_filter(['uf.connect_text', 'uf.readonly_hint', 'tg.readonly_hint', 'move.s7_files_adopt'], fn ($k) => (bool) preg_match($never, (string) ($w[$k] ?? ''))));
    }
    same('usb way small: connecting may finish the disk\'s own journal - no text claims that nothing is written to it', array_fill_keys(['de', 'en', 'it', 'fr', 'es'], []), $words);
}
