<?php
declare(strict_types=1);

/*
 * Moving to a new server with only a USB disk as the copy outside (2026-12-17): what went onto it is what the engine copies to
 * every target - whole shares, and the apps, stacks and VMs with a source of their own -, never «lost», and never called saved
 * when it isn't there. And a MariaDB dump goes into a server that doesn't have the database yet.
 */

/** The old server's settings: «main» off, a share that goes as a whole, units of their own in a share that stays local */
function usbMoveSettings(string $more = ''): string
{
    return "[general]\ndumps_share = UnraidSecretaryOffice\nmount_root = /mnt/addons/UnraidSecretaryOffice/snapshots\n[kopia]\nenabled = no\n[flash]\nmode = snapshot\n"
        . "[share \"UnraidSecretaryOffice\"]\nmode = kopia\n[share \"appdata\"]\nmode = snapshot\n[share \"domains\"]\nmode = snapshot\n[share \"Fotos\"]\nmode = kopia\n[share \"Filme\"]\nmode = snapshot\n"
        . "[share \"vms2\"]\nmode = kopia\nkopia_ignore = /left/\n[share \"raw\"]\nmode = off\n"
        . "[app \"web\"]\nkopia = yes\nfolder = appdata/web\n[app \"stack\"]\nkopia = yes\nfolder = appdata/stack\nfolder = Filme/stack\n[app \"local\"]\nkopia = no\nfolder = appdata/local\n"
        . "[app \"off\"]\nkopia = yes\nmode = off\nfolder = appdata/off\n"
        . "[vm \"own\"]\nkopia = yes\nfolder = domains/own\n[vm \"plain\"]\nmode = snapshot\n[vm \"off\"]\nkopia = yes\nmode = off\nfolder = domains/off\n[vm \"two\"]\nkopia = yes\nfolder = domains/two\n"
        . "[vm \"ruled\"]\nkopia = yes\nfolder = domains/ruled\nkopia_ignore = *.raw\n" . $more;
}

/** His packages' units as his state has them (before the marks), and the packages' ids */
function usbMoveUnits(): array
{
    $f = fn (string $path, bool $whole = false): array => ['path' => "/mnt/user/$path", 'share' => explode('/', $path)[0], 'whole' => $whole, 'containers' => [], 'exists' => false, 'asleep' => false, 'protection' => null,
        'protection_note' => null, 'places' => [], 'snaps' => 0];
    $app = fn (string $n, array $folders, array $shares = []): array => ['id' => $n, 'name' => $n, 'type' => 'template', 'path' => "/x/$n", 'time' => 5, 'result' => 'ok', 'containers' => [], 'dumps' => [], 'templates' => [], 'compose' => null, 'nextcloud' => [],
        'sqlite' => [], 'own_backups' => [], 'stale' => false, 'immich' => false, 'db_only' => false, 'present' => false, 'needs' => [], 'kopia' => [], 'at_partner' => [],
        'folders' => array_map($f, $folders), 'shares' => array_map(fn ($s) => $f($s, true), $shares)];
    $vm = fn (string $n, array $folders, array $disks): array => ['id' => $n, 'name' => $n, 'path' => "/x/$n", 'time' => 5, 'xml' => "$n.xml", 'uuid' => 'u', 'nvram' => [], 'tpm' => false, 'snapshotdb' => false, 'autostart' => false, 'hostdev' => 0, 'stale' => false,
        'needs' => [], 'kopia' => [], 'at_partner' => [], 'state' => 'missing', 'folders' => array_map($f, $folders), 'disks' => array_map(fn ($d) => ['source' => $d, 'snapshot' => ''], $disks)];
    return ['apps' => [$app('web', ['appdata/web'], ['Fotos']), $app('stack', ['appdata/stack', 'Filme/stack']), $app('local', ['appdata/local']), $app('off', ['appdata/off'])],
        'vms' => [$vm('own', ['domains/own'], ['/mnt/user/domains/own/a.img']), $vm('plain', ['domains/plain'], ['/mnt/user/domains/plain/a.img']), $vm('off', ['domains/off'], ['/mnt/user/domains/off/a.img']),
            $vm('two', ['domains/two', 'Filme/two'], ['/mnt/user/domains/two/a.img', '/mnt/disk1/Filme/two/b.img']), $vm('ruled', ['domains/ruled'], ['/mnt/cache/domains/ruled/a.raw']),
            $vm('whole', ['vms2/whole'], ['/mnt/user/vms2/whole/a.img']), $vm('left', ['vms2/left'], ['/mnt/user/vms2/left/a.img']), $vm('zvol', ['domains/own'], ['/mnt/user/domains/own/b.img', '/dev/zvol/tank/x'])],
        'shares_back' => []];
}

/** Each unit's folders: did they go offsite at all - to a USB disk alike -, held against what the engine itself takes */
function testUsbMoveTaken(): void
{
    $tmp = hardeningTmp('usbmovetaken');
    $marks = function (string $ini) use ($tmp): array {
        file_put_contents("$tmp/settings.ini", $ini);
        $u = usbMoveUnits();
        $m = rsOffsiteMark($u, backupReadSettings("$tmp/settings.ini"), $u, ['appdata' => ['docker']]);
        $out = [];
        foreach (['apps' => 'app', 'vms' => 'vm'] as $list => $kind) {
            foreach ($m[$list] as $x) {
                $out["$kind:{$x['name']}"] = [...array_map(fn ($f) => array_key_exists('taken', $f) ? $f['taken'] : 'not said', [...$x['folders'], ...$x['shares'] ?? []]), ...(($x['disks_else'] ?? false) ? ['else'] : [])];
            }
        }
        return $out;
    };
    $want = ['app:web' => [true, true], 'app:stack' => [true, true], 'app:local' => [false], 'app:off' => [false],
        'vm:own' => [true], 'vm:plain' => [false], 'vm:off' => [false], 'vm:two' => [true, false], 'vm:ruled' => [null], 'vm:whole' => [true], 'vm:left' => [null], 'vm:zvol' => [true, 'else']];
    $off = $marks(usbMoveSettings());
    same('usb move: what went offsite with «main» switched off - units of their own, a stack in two shares, a share as a whole; never only local ones, nor a VM whose disk a rule could leave out', $want, $off);
    $on = $marks(str_replace('enabled = no', 'enabled = yes', usbMoveSettings()));
    same('usb move: … the same with «main» on: every target gets the same', $want, $on);

    // the engine's own list with a target and «main» off: an app or a VM marked as taken is in it, or its share goes as a whole
    $lib = escapeshellarg(OFFICE_DIR . '/backup/lib/common.sh');
    file_put_contents("$tmp/settings.ini", usbMoveSettings());
    $items = explode("\n", trim((string) shell_exec('bash -c ' . escapeshellarg("UB_DATA=$tmp/data; source $lib >/dev/null 2>&1; cfg_load $tmp/settings.ini; cfg_validate >/dev/null; apply_settings; copies_any() { return 0; }; kopia_items") . ' 2>/dev/null')));
    same('usb move: … as the engine lists them for a target', ['app|off|off', 'app|stack|stack', 'app|web|web', 'vm|off|off', 'vm|own|own', 'vm|ruled|ruled', 'vm|two|two'], $items);

    // … and his settings of the gone server say which targets there were, each with its id
    @mkdir("$tmp/server", 0700, true);
    file_put_contents("$tmp/server/settings.ini", usbMoveSettings());
    file_put_contents("$tmp/server/targets.ini", '[target "' . UF_ID . "\"]\nkind = usb\nmode = files\nname = USO-7e57\nfs_uuid = " . UF_UUID . "\nfolder = OldBox\n");
    same('usb move: the gone server\'s targets with their ids', [['id' => UF_ID, 'name' => 'USO-7e57', 'level' => 'usb', 'mode' => 'files']], rsPackageSettings("$tmp/server")['targets'] ?? null);
}

/** «Onto a new server», step 7: what is lost, what is only on the USB disk - by the settings, and by a connected disk's own list */
function testUsbMovePage(): void
{
    $tmp = hardeningTmp('usbmovepage');
    file_put_contents("$tmp/settings.ini", usbMoveSettings());
    $u = usbMoveUnits();
    array_pop($u['vms']);
    $m = rsOffsiteMark($u, backupReadSettings("$tmp/settings.ini"), $u, ['appdata' => ['docker']]);
    $shares = [['appdata', 'snapshot'], ['domains', 'snapshot'], ['Fotos', 'kopia'], ['Filme', 'snapshot'], ['vms2', 'kopia'], ['raw', 'off'], ['UnraidSecretaryOffice', 'kopia']];
    $usb = ['id' => UF_ID, 'name' => 'USO-7e57', 'level' => 'usb', 'mode' => 'files'];
    $state = function (array $targets, array $set = [], array $more = []) use ($m, $shares): array {
        $off = array_replace(newServerState()['offsite'], ['from' => 'packages', 'flash' => 'snapshot']);
        return newServerState($more + ['apps' => $m['apps'], 'vms' => $m['vms'], 'offsite' => $off, 'run_time' => 5, 'server' => ['set' => $set + ['host' => 'OldBox', 'kopia' => false, 'place' => 'UnraidSecretaryOffice', 'vm_kopia' => [], 'vm_partner' => [],
            'shares' => array_map(fn ($s) => ['name' => $s[0], 'mode' => $s[1], 'partner' => false], $shares), 'targets' => $targets]]]);
    };
    $rows = fn (array $row = []): array => ['targets' => ['rows' => [usbWayRow($row)], 'found' => [], 'unknown' => 0, 'plugged' => [], 'looked' => 1, 'kopia' => null]];
    // a disk connected here: what its own list holds (rsfMark()'s `usb`) - everything the settings say but the VM «own», and a share set to local meanwhile
    $held = function (array $s): array {
        $on = ['n' => 1, 'newest' => 5, 'disks' => ['USO-7e57'], 'present' => true];
        foreach (['apps', 'vms'] as $k) {
            foreach ($s[$k] as $i => $x) {
                foreach (['folders', 'shares'] as $p) {
                    foreach ($x[$p] ?? [] as $j => $f) {
                        $s[$k][$i][$p][$j]['usb'] = $x['name'] !== 'own' && $f['taken'] ? $on : null;
                    }
                }
            }
        }
        foreach ($s['server']['set']['shares'] as $i => $x) {
            $s['server']['set']['shares'][$i]['usb'] = in_array($x['name'], ['Fotos', 'raw'], true) ? $on : null;
        }
        return $s;
    };
    $cases = [
        'files'  => $state([$usb]),
        'kopia'  => $state([['mode' => 'kopia'] + $usb]),
        'two'    => $state([$usb, ['id' => 'b1b2c3d4', 'name' => 'second', 'level' => 'usb', 'mode' => 'kopia']]),
        'local'  => $state([['id' => 'b1b2c3d4', 'name' => 'folder', 'level' => 'local', 'mode' => 'kopia']]),     // a folder on the server itself: gone with it
        'none'   => $state([]),                                                                                       // no target, or only one that isn't whole (never in the list)
        's3'     => $state([$usb, ['id' => 'c1b2c3d4', 'name' => 'S3', 'level' => 'offsite', 'mode' => 'kopia']]),
        'main'   => $state([$usb], ['kopia' => true]),
        'list'   => $held($state([$usb], [], $rows())),
        'cut'    => $held($state([$usb], [], $rows(['list' => ['cut' => true] + usbWayRow()['list']]))),           // a list that isn't whole proves nothing: by the settings
        'beside' => $held($state([$usb, ['id' => 'b1b2c3d4', 'name' => 'second', 'level' => 'usb', 'mode' => 'kopia']], [], $rows())),
        'older'  => (function () use ($state): array {                                                              // an older agent's state: no `taken`; its own list says the VM «own» has a disk left out
            $s = $state([], ['kopia' => true, 'vm_kopia' => ['two']]);
            foreach (['apps', 'vms'] as $k) {
                foreach ($s[$k] as $i => $x) {
                    foreach ($x['folders'] as $j => $f) {
                        unset($s[$k][$i]['folders'][$j]['taken']);
                        $s[$k][$i]['folders'][$j]['offsite'] = in_array($x['name'], ['web', 'own', 'two'], true) ? [['source' => '.x', 'path' => 'x', 'to' => 'x']] : [];
                    }
                }
            }
            return $s;
        })(),
        'other'  => $held($state([], [], $rows(['server' => 'SomeoneElse']))),                                       // another server's disk says nothing about this one
    ];
    foreach (['en', 'de', 'it', 'fr', 'es'] as $lang) {
        $r = newServerNode($tmp, ['states' => $cases], $lang);
        if ($r === null) {
            return;
        }
        same("usb move ($lang): every word is there", [], $r['missing']);
        $w = langFile(OFFICE_WEB . "/desks/restore/lang/$lang.json");
        same("usb move ($lang): the flash - on the USB disk, offsite, or nowhere", [true, true, true],
            [in_array($w['move.s1_flash_usb'] ?? '?', $r['states']['files']['move'], true), in_array($w['move.s1_flash_snapshot'], $r['states']['s3']['move'], true), in_array($w['move.s1_flash_off'], $r['states']['none']['move'], true)]);
        if ($lang !== 'en') {
            continue;
        }
        $f = fn (string $c): array => [$r['states'][$c]['facts']['lostShares'], array_column($r['states'][$c]['facts']['partShares'], 'units', 'name'), $r['states'][$c]['facts']['lostVms'],
            $r['states'][$c]['facts']['usbShares'], $r['states'][$c]['facts']['usbApps'] ?? null, $r['states'][$c]['facts']['usbVms']];
        $part = ['appdata' => ['web', 'stack'], 'domains' => ['own'], 'Filme' => ['stack']];
        $lostVms = ['plain', 'off', 'two', 'ruled', 'left'];
        $onUsb = [['raw'], $part, $lostVms, ['Fotos', 'vms2'], ['web', 'stack'], ['own', 'whole']];
        $kept = [['raw'], $part, $lostVms, [], [], []];
        $gone = [['appdata', 'domains', 'Fotos', 'Filme', 'vms2', 'raw'], [], ['own', 'plain', 'off', 'two', 'ruled', 'whole', 'left'], [], [], []];
        same('usb move: only a USB disk - what has a source of its own is on it like a whole share, a files disk and an encrypted one alike, two of them too', [$onUsb, $onUsb, $onUsb], [$f('files'), $f('kopia'), $f('two')]);
        same('usb move: … a target in a folder of that server, or none: nothing outside, all of it named', [$gone, $gone], [$f('local'), $f('none')]);
        same('usb move: … with an offsite target or «main» beside it: kept, nothing «only on USB»', [$kept, $kept], [$f('s3'), $f('main')]);
        same('usb move: the disk connected here - its own list says it: what isn\'t there is lost, what is there isn\'t',
            [['domains'], ['appdata' => ['web', 'stack'], 'Filme' => ['stack'], 'vms2' => ['whole']], ['own', 'plain', 'off', 'two', 'ruled', 'left'], ['Fotos', 'raw'], ['web', 'stack'], ['whole']], $f('list'));
        same('usb move: … a list that isn\'t whole proves nothing: by the settings', $onUsb, $f('cut'));
        same('usb move: … with another disk that isn\'t connected: the list and the settings together', [[], $part, $lostVms, ['Fotos', 'vms2', 'raw'], ['web', 'stack'], ['own', 'whole']], $f('beside'));
        same('usb move: … another server\'s disk saves nothing of this one', $gone, $f('other'));
        same('usb move: an older agent\'s state - the VMs by its own list alone, never by where their folder would lie in Kopia', [['plain', 'off', 'own', 'ruled'], []],
            [array_values(array_intersect(['plain', 'off', 'own', 'ruled', 'two'], $f('older')[2])), $f('older')[5]]);
        $move = implode("\n", $r['states']['files']['move']);
        $usbLine = strpos($move, 'on a USB disk. They come back only if that disk is still there:');
        check('usb move: … in step 7 the app and the VM stand under «only on a USB disk»', $usbLine !== false && str_contains(substr($move, $usbLine), 'web') && str_contains(substr($move, $usbLine), 'own'), $move);
    }
}

/** What a connected disk has of each share of the gone server, also one that isn't here yet */
function testUsbMoveList(): void
{
    $tmp = (string) realpath(sys_get_temp_dir()) . '/office-tests-usbmove-' . getmypid();
    exec('rm -rf ' . escapeshellarg($tmp));
    $w = ufWorld($tmp, false);
    try {
        ufState("$tmp/disk/Tower", 'Shares/Fotos', '2026-12-09_0300', 2, $w['server'], ['a.jpg' => 'b']);
        ufState("$tmp/disk/Tower", 'Apps/web', '2026-12-09_0300', 4, $w['server'], ['appdata/web/c' => 'c'], ['parts' => ['appdata/web']]);
        rsfConnect(['disk' => UF_UUID]);
        $m = rsfMark(['apps' => [], 'vms' => [], 'shares_back' => [], 'server' => ['set' => ['shares' => [['name' => 'Fotos'], ['name' => 'appdata']]]]]);
        same('usb move: the gone server\'s shares on a connected disk - the whole share, not one of which only an app is there', [1, null],
            array_map(fn ($s) => $s['usb']['n'] ?? null, $m['server']['set']['shares']));
        same('usb move: … a state without the gone server\'s settings stays as it is', null, rsfMark(['apps' => [], 'vms' => [], 'shares_back' => [], 'server' => null])['server']);
    } finally {
        $w['stop']();
    }
}

/**
 * The safety dump before a play where the database isn't there: skipped only when the server itself says so, whole and both ways -
 * every other answer is tried as before and stops the restore. A stand-in plays the container's client.
 */
function testUsbMoveDbMissing(): void
{
    $tmp = hardeningTmp('usbmovedb');
    $saved = $GLOBALS['rs'];
    $GLOBALS['rs']['data'] = "$tmp/data";
    @mkdir("$tmp/data/20261217-010203-abcd", 0700, true);
    // docker exec <c> sh -c <script> sh [<argument>]: which question it is, by the script; the answers lie in files, each asked is written down
    file_put_contents("$tmp/docker", "#!/bin/bash\ncd '$tmp'\ncase \"\$5\" in *dump*) k=dump ;; *'\$1\"') [[ \"\$7\" == SELECT* ]] && k=ask || k=open ;; *) k=other ;; esac\necho \$k >>asked\n"
        . "n=\$(grep -c \"^\$k\\$\" asked); [[ -f \$k.\$n ]] && f=\$k.\$n || f=\$k\n[[ -f \$f.err ]] && cat \$f.err >&2\n[[ -f \$f ]] && cat \$f\nexit \$(cat \$f.exit 2>/dev/null || echo 0)\n");
    chmod("$tmp/docker", 0755);
    $GLOBALS['rs']['docker'] = "$tmp/docker";
    $names = fn (string ...$n): string => "sees 1\n" . implode('', array_map(fn ($x) => "db $x\n", ['information_schema', 'mysql', 'performance_schema', ...$n])) . "end\n";
    $no = ["ERROR 1049 (42000): Unknown database 'more'\n", 1];
    $step = ['do' => 'dump', 'type' => 'mariadb', 'container' => 'c', 'db' => 'more', 'login' => 'root', 'user_var' => '', 'password_var' => 'MARIADB_ROOT_PASSWORD'];
    $ask = function (string $ask, int $askExit, array $open, array $s = []) use ($tmp, $step): array {
        exec('rm -rf ' . escapeshellarg("$tmp/safe") . " $tmp/asked $tmp/ask* $tmp/open* $tmp/dump*");
        file_put_contents("$tmp/ask", $ask);
        file_put_contents("$tmp/ask.exit", (string) $askExit);
        file_put_contents("$tmp/open.err", $open[0]);
        file_put_contents("$tmp/open.exit", (string) $open[1]);
        file_put_contents("$tmp/dump.err", "mariadb-dump: Got error\n");
        file_put_contents("$tmp/dump.exit", '2');
        $j = ['id' => '20261217-010203-abcd', 'steps' => [], 'aside' => [], 'safety' => []];
        $r = function_exists('rsDoDump') ? rsDoDump($j, $s + ['file' => "$tmp/safe/x.sql.gz"] + $step) : [];
        return [$r['state'] ?? null, $r['note'] ?? null, isset($j['absent']['c'])];
    };
    $skip = ['skipped', 'db_missing', true];
    $stop = ['failed', 'dump_failed', false];
    try {
        same('usb move db: the server names every database but this one and refuses to open it as unknown: nothing to save, said so', $skip, $ask($names('app', 'sys'), 0, $no));
        same('usb move db: everything else is tried as before and stops', array_fill_keys(['it is there', 'in another spelling', 'the answer breaks off', 'the client failed', 'an account that sees only its own', 'no answer', 'without the system\'s own', 'a line that is no name', 'opening it is denied', 'opening it works', 'no connection', 'two errors', 'an old name'], $stop),
            ['it is there' => $ask($names('more'), 0, $no), 'in another spelling' => $ask($names('More'), 0, $no), 'the answer breaks off' => $ask(str_replace("end\n", '', $names('app')), 0, $no), 'the client failed' => $ask($names('app'), 1, $no),
             'an account that sees only its own' => $ask(str_replace('sees 1', 'sees 0', $names('app')), 0, $no), 'no answer' => $ask('', 0, $no), 'without the system\'s own' => $ask("sees 1\ndb app\nend\n", 0, $no), 'a line that is no name' => $ask(str_replace('db app', 'odd', $names('app')), 0, $no),
             'opening it is denied' => $ask($names('app'), 0, ["ERROR 1044 (42000): Access denied for user 'app'@'%' to database 'more'\n", 1]), 'opening it works' => $ask($names('app'), 0, ['', 0]), 'no connection' => $ask($names('app'), 0, ["ERROR 2002 (HY000): Can't connect to local server\n", 1]),
             'two errors' => $ask($names('app'), 0, ["ERROR 2013 (HY000): Lost connection\nERROR 1049 (42000): Unknown database 'more'\n", 1]), 'an old name' => $ask($names('#mysql50#more'), 0, $no)]);
        same('usb move db: … a Postgres or MongoDB server is never asked: its safety dump is made', [$stop, $stop], [$ask($names('app'), 0, $no, ['type' => 'postgres']), $ask($names('app'), 0, $no, ['type' => 'mongodb'])]);

        // right before the play it is asked once more: somebody made it meanwhile (the app itself at its start) - saved, or nothing is played
        $play = function (callable $between) use ($ask, $names, $no, $tmp, $step): array {
            $ask($names('app'), 0, $no);
            $j = ['id' => '20261217-010203-abcd', 'steps' => [['do' => 'play', 'file' => "$tmp/d.sql.gz", 'method' => 'inplace', 'putback_file' => "$tmp/safe/back.sql.gz"] + $step], 'aside' => [], 'safety' => []];
            file_put_contents("$tmp/d.sql.gz", gzencode("CREATE TABLE t (a int);\n-- Dump completed\n"));
            rsDoDump($j, ['file' => "$tmp/safe/x.sql.gz"] + $step);
            file_put_contents("$tmp/asked", '');
            $between();
            $r = rsDoPlay($j, 0);
            return [$r['state'], $r['note'] ?? null, array_values(array_filter(explode("\n", (string) file_get_contents("$tmp/asked")))), count($r['undo'] ?? []), isset($j['safety']['c'])];
        };
        same('usb move db: still missing right before the play - played, nothing to put back', ['ok', null, ['ask', 'open', 'other'], 0, false], $play(fn () => null));
        same('usb move db: … it is there by then and can\'t be saved: nothing is played', ['failed', 'dump_failed', ['ask', 'dump'], 0, false], $play(fn () => file_put_contents("$tmp/ask", $names('more'))));
        same('usb move db: … it is there by then and is saved: played, the way back is there', ['ok', null, ['ask', 'dump', 'other'], 3, true], $play(function () use ($tmp, $names): void {
            file_put_contents("$tmp/ask", $names('more'));
            file_put_contents("$tmp/dump", "-- x\n-- Dump completed\n");
            unlink("$tmp/dump.err");
            file_put_contents("$tmp/dump.exit", '0');
        }));
        same('usb move db: … the server doesn\'t answer by then: nothing is played', ['failed', 'dump_failed', ['ask', 'dump'], 0, false], $play(fn () => file_put_contents("$tmp/ask.exit", '1')));
    } finally {
        $GLOBALS['rs'] = $saved;
    }
    foreach (['de', 'en', 'it', 'fr', 'es'] as $l) {
        preg_match_all('/\{(\w+)\}/', (string) (langFile(OFFICE_WEB . "/desks/restore/lang/$l.json")['sn.db_missing'] ?? ''), $m);
        sort($m[1]);
        same("usb move db ($l): the step says which database in which container", ['container', 'db'], $m[1]);
    }
}
