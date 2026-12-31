<?php
declare(strict_types=1);

/*
 * Mr. Restori, 2.0.4 — loaded by tests/run.php: what the gone server had and never came back stays on the page beyond this
 * server's own set-up until it is ticked off (N5), and the small things found with it. The page runs under node (tests/newserver.js).
 */

/** The new server's state while nothing is set up here: the gone one's settings, a ticket of its partner */
function restoreOldWorld(): array
{
    $f = fn (string $p, array $more = []): array => $more + ['share' => explode('/', $p)[0], 'path' => "/mnt/user/$p", 'whole' => !str_contains($p, '/'), 'places' => [], 'containers' => [], 'offsite' => [], 'taken' => false, 'protection' => null, 'protection_note' => null, 'snaps' => 0, 'exists' => false, 'asleep' => false];
    $app = fn (string $n, array $folders, array $shares, ?array $holds): array => ['id' => $n, 'name' => $n, 'path' => "/b/apps/$n", 'folders' => $folders, 'shares' => $shares, 'unit_holds' => $holds, 'at_partner' => [], 'templates' => [], 'compose' => null,
        'dumps' => [], 'sqlite' => [], 'nextcloud' => [], 'own_backups' => [], 'containers' => [], 'present' => false, 'needs' => [], 'stale' => false, 'immich' => false, 'db_only' => false, 'kopia' => [], 'time' => 5, 'result' => 'ok', 'type' => 'template'];
    $vm = fn (string $n, array $folders, ?array $holds): array => ['id' => $n, 'name' => $n, 'path' => "/b/vms/$n", 'folders' => $folders, 'unit_holds' => $holds, 'at_partner' => [], 'disks' => [], 'disks_else' => false, 'kopia' => [], 'needs' => [], 'state' => 'missing', 'time' => 5,
        'xml' => "$n.xml", 'uuid' => 'u', 'nvram' => [], 'tpm' => false, 'snapshotdb' => false, 'autostart' => false, 'hostdev' => 0, 'stale' => false];
    $shares = [];
    foreach (['appdata' => true, 'archiv' => false, 'docs' => true, 'domains' => false, 'media' => false] as $n => $p) {
        $shares[] = ['name' => $n, 'mode' => $n === 'media' ? 'off' : 'snapshot', 'partner' => $p, 'partners' => $p ? ['Vault'] : []] + ($n === 'docs' ? ['ds_in' => ['docs/Fotos']] : []);
    }
    $unit = fn (string $n): array => ['unit' => $n, 'known' => true, 'why' => null, 'newest' => 5, 'snaps' => [['name' => 'uso-backup-20261223-0440', 'creation' => 5, 'referenced' => 9]]];
    $ticket = ['id' => 'a1b2c3d4', 'name' => 'Vault', 'kind' => 'ticket', 'of' => 'OldBox', 'expires' => 99, 'looked' => 5, 'tried' => 5, 'reachable' => true, 'why' => null, 'looking' => false, 'pools' => [],
        'units' => array_map($unit, ['place', 'share:appdata', 'share:docs', 'app:Jellyfin', 'vm:Half'])];
    return newServerState(['run_time' => 1766460000, 'partners' => [$ticket], 'offsite' => array_replace(newServerState()['offsite'], ['from' => 'packages']), 'targets' => ['rows' => [], 'found' => [], 'unknown' => 0, 'kopia' => null],
        'apps' => [$app('Jellyfin', [$f('appdata/jellyfin', ['own_ds' => true])], [$f('media')], ['/mnt/user/appdata/jellyfin'])],
        'vms' => [$vm('Half', [$f('domains/Half', ['own_ds' => true]), $f('archiv/Half')], ['/mnt/user/domains/Half'])],
        'server' => ['set' => ['host' => 'OldBox', 'kopia' => false, 'place' => 'UnraidSecretaryOffice', 'vm_kopia' => [], 'vm_partner' => [], 'vm_partners' => (object) [], 'partners' => ['Vault'], 'targets' => [], 'shares' => $shares]]]);
}

/** … and after this server's own set-up and first run, with his lists ($old: rsoState()) */
function restoreOldAfter(?array $old, string $host = 'NewBox'): array
{
    $s = newServerState(['engine' => ['found' => true, 'settings' => true, 'kopia' => false, 'mount_root' => '/m'], 'host' => $host, 'run_time' => 1766480000, 'shares' => [['name' => 'docs', 'mode' => 'snapshot', 'last' => null]], 'old_server' => $old,
        'place' => ['share' => 'UnraidSecretaryOffice', 'base' => '/p', 'asleep' => false, 'found' => true, 'from' => 'settings', 'snaps' => 0], 'targets' => ['rows' => [], 'found' => [], 'unknown' => 0, 'kopia' => null],
        'server' => ['set' => ['host' => $host, 'kopia' => false, 'place' => 'UnraidSecretaryOffice', 'vm_kopia' => [], 'vm_partner' => [], 'targets' => [], 'shares' => [['name' => 'docs', 'mode' => 'snapshot', 'partner' => true], ['name' => 'fresh', 'mode' => 'snapshot', 'partner' => false]]]]]);
    $s['offsite']['from'] = 'here';
    return $s;
}

/** N5: the list outlives this server's own set-up and first run, a ticket that ended before it, and goes line by line */
function testRestoreOldList(): void
{
    $saved = $GLOBALS['rs'] ?? [];
    $tmp = hardeningTmp('restore-old');
    @mkdir("$tmp/data", 0700, true);
    $file = "$tmp/data/old-server.json";
    $GLOBALS['rs'] = ['data' => "$tmp/data", 'state' => null];
    $ctx = ['fs' => [], 'asleep' => [], 'settings' => [], 'cfg' => [], 'shares_ini' => [], 'mnt' => "$tmp/mnt"];
    $here = ['vms' => [], 'containers' => [], 'templates' => "$tmp/none"];
    $say = fn (bool $settings = true, ?array $h = null, ?array $c = null): ?array => rsoState($settings, $c ?? $ctx, fn () => null, $h ?? $here);
    try {
        $world = restoreOldWorld();
        same('old server: nothing kept, nothing said', [null, null], [$say(), $say(false)]);
        rsoKeep(['offsite' => ['from' => 'here'], 'engine' => ['settings' => true]] + $world);
        check('old server: a server that is set up keeps nothing of its own as «the old one\'s»', !is_file($file));
        rsoKeep($world);
        $kept = rsoRead()[0] ?? [];
        same('old server: kept from his look while nothing is set up here - root only; before the set-up the page has it all itself', ['OldBox', 1766460000, null, [], '600', null],
            [$kept['host'] ?? null, $kept['run_time'] ?? null, $kept['used'] ?? null, $kept['done'] ?? null, decoct((int) @fileperms($file) & 0777), $say(false)]);
        same('old server: … never more than the list asks for (no path of a package; of a copy its newest moment, with the size: Z1)', [false, [['name' => 'uso-backup-20261223-0440', 'creation' => 5, 'referenced' => 9]]],
            [str_contains(jsonEncode($kept), '/b/apps'), $kept['view']['partners'][0]['units'][2]['snaps'] ?? null]);
        // paired anew just before the set-up: the ticket is over, what it had answered still holds
        $ended = $world;
        $ended['partners'][0] = ['ended' => true, 'units' => [], 'living' => 'ffff0000'] + $ended['partners'][0];
        rsoKeep($ended);
        same('old server: a ticket that ended before the set-up - its answer stays', 5, count(rsoRead()[0]['view']['partners'][0]['units'] ?? []));
        clearstatcache();
        $was = [(string) file_get_contents($file), fileinode($file)];
        rsoKeep($ended);
        clearstatcache();
        same('old server: nothing changed, nothing written', $was, [(string) file_get_contents($file), fileinode($file)]);
        // another state of the same server fetched before any set-up: only an earlier look at the same move
        rsoKeep(['run_time' => 1766450000] + $ended);
        rsoKeep($ended);
        same('old server: another state of its backup place before the set-up - one list, the latest look\'s; the ended ticket\'s answer still there', [1, 1766460000, 5],
            [count(rsoRead()), rsoRead()[0]['run_time'], count(rsoRead()[0]['view']['partners'][0]['units'] ?? [])]);

        // set up here: from now on it stands on the page; what is here is asked at every look
        $st = $say()[0];
        same('old server: set up - on the page with every line it can have, and since when', ['OldBox', 1766460000, true, ['share:appdata', 'share:archiv', 'share:docs', 'share:domains', 'share:media', 'app:Jellyfin', 'vm:Half', 'inside:docs/Fotos']],
            [$st['host'], $st['when'], is_int(rsoRead()[0]['used']), array_keys($st['here'])]);
        $id = $st['id'];
        // F1: the settings lost on this very server - the place holds its own ones then, and they are no old server's
        foreach (['last_run', 'office_share'] as $from) {
            rsoKeep(['place' => ['from' => $from] + $world['place'], 'run_time' => 1766490000, 'server' => ['set' => ['host' => 'NewBox'] + $world['server']['set']]] + $world);
        }
        same('old server F1: this server\'s own settings lost - never taken for an old server\'s, the list stays as it is', [[$id, 'OldBox']], array_map(fn ($l) => [$l['id'], $l['host']], rsoRead()));
        $GLOBALS['rs']['state'] = ['old_server' => [$st], 'engine' => ['settings' => true]];         // (without one he would look at this very server)
        rsoDone(['list' => $id, 'ids' => ['share:media'], 'on' => true]);
        rsoKeep(['run_time' => 1766490000] + $world);
        same('old server F1: another backup later, of the same name too (a server replaced twice) - a list of its own with no tick, beside the one in use', [[1766490000, [], false], [1766460000, ['share:media'], true]],
            array_map(fn ($l) => [$l['run_time'], $l['done'], is_int($l['used'])], rsoRead()));
        same('old server F1: … on the page the one in use stays, set up or not; set up again both', [1, 2], [count($say(false) ?? []), count($say() ?? [])]);
        rsoWrite(array_values(array_filter(rsoRead(), fn ($l) => $l['id'] === $id)));

        // the ticks
        $GLOBALS['rs']['state'] = ['old_server' => $say(), 'engine' => ['settings' => true]];
        $r = rsoDone(['list' => $id, 'ids' => ['inside:docs/Fotos'], 'on' => true]);
        same('old server: a line ticked off, kept and in his state at once', [true, ['share:media', 'inside:docs/Fotos'], ['share:media', 'inside:docs/Fotos']], [$r['ok'], $r['state']['old_server'][0]['done'], rsoRead()[0]['done']]);
        rsoDone(['list' => $id, 'ids' => ['share:media'], 'on' => false]);
        same('old server: … and one of them open again', ['inside:docs/Fotos'], rsoRead()[0]['done']);
        $r = rsoDone(['list' => $id, 'ids' => ['share:archiv', 'share:nowhere', 'share:' . str_repeat('x', 950)], 'on' => true]);
        same('old server N3: «Tick everything» with a name it doesn\'t know - the others are ticked all the same', ['inside:docs/Fotos', 'share:archiv'], $r['state']['old_server'][0]['done']);
        foreach ([['ids' => ['share:nowhere'], 'on' => true], ['ids' => ['vm:Jellyfin'], 'on' => true], ['ids' => ["share:media\n"], 'on' => true], ['ids' => ['media'], 'on' => true], ['ids' => ['share:media'], 'on' => 'yes'], ['ids' => [], 'on' => true], ['list' => 'ffffffffffff', 'ids' => ['share:media'], 'on' => true]] as $bad) {
            $why = null;
            try {
                rsoDone($bad + ['list' => $id]);
            } catch (Problem $e) {
                $why = $e->key;
            }
            check('old server: refused - only names it never had, another list, or no proper request: ' . jsonEncode($bad), in_array($why, ['unknown_target', 'bad_request', 'no_selection'], true), (string) $why);
        }

        // «second time»: seen here once, it never counts as «not here yet» again - the user emptied it himself
        @mkdir("$tmp/mnt/hazel/docs/a", 0755, true);
        $there = ['fs' => ['hazel' => 'zfs'], 'shares_ini' => ['docs' => []], 'cfg' => ['docs' => ['shareUseCache' => 'only', 'shareCachePool' => 'hazel']]] + $ctx;
        $on = $say(true, null, $there)[0];
        rmdir("$tmp/mnt/hazel/docs/a");
        $off = $say(true, null, $there)[0];
        same('old server: back once is remembered', ['here', ['share:docs'], 'empty', ['share:docs']], [$on['here']['share:docs'], $on['back'], $off['here']['share:docs'], $off['back']]);

        // N4: a file that can't be read
        $good = (string) file_get_contents($file);
        $j = json_decode($good, true);
        $j['lists'][] = ['id' => 'nonsense'];
        $j['lists'][0]['used'] = null;                      // (his look has something to note)
        file_put_contents($file, jsonEncode($j));
        same('old server N4: one list of it not in its shape - said, the other one still there, the file not written over by a look', [$file, 1, true], [rsoUnreadable(), count($say() ?? []), str_contains((string) file_get_contents($file), 'nonsense')]);
        file_put_contents($file, '{"v":1,"li');
        same('old server N4: a file cut off - said, no list', [$file, null], [rsoUnreadable(), $say()]);
        rsoKeep($world);
        same('old server N4: … and put aside, never written over', [null, true, 1], [rsoUnreadable(), is_file("$file.unreadable"), count(rsoRead())]);
    } finally {
        $GLOBALS['rs'] = $saved;
        hardeningRm($tmp);
    }
}

/** The one rule for «is it here again»: what is really there now, for every kind of line; asleep or no answer is neither */
function testRestoreOldHere(): void
{
    $saved = $GLOBALS['rs'] ?? [];
    $tmp = hardeningTmp('restore-old-here');
    foreach (['hazel/appdata/full/x', 'hazel/appdata/hollow', 'hazel/docs/Fotos/x', 'hazel/docs/Leer', 'disk1/far', 'hazel/void', 'hazel/shell/.recycle.bin/x', 'hazel/shell/.Trashes', 'hazel/deep/sub', 'tpl'] as $d) {
        @mkdir("$tmp/mnt/$d", 0755, true);
    }
    touch("$tmp/mnt/tpl/my-Tpl.xml");
    foreach (['shell/.DS_Store', 'shell/._docs', 'shell/THUMBS.DB', 'shell/Desktop.ini', 'deep/.DS_Store', 'deep/sub/.DS_Store', 'appdata/hollow/.DS_Store'] as $n) {
        touch("$tmp/mnt/hazel/$n");
    }
    $cfg = fn (string $pool): array => ['shareUseCache' => 'only', 'shareCachePool' => $pool];
    $ctx = ['fs' => ['hazel' => 'zfs', 'disk1' => 'xfs'], 'asleep' => ['disk1' => true], 'settings' => [], 'shares_ini' => array_fill_keys(['appdata', 'docs', 'void', 'far', 'shell', 'deep', 'nofolder'], []), 'mnt' => "$tmp/mnt",
        'cfg' => ['appdata' => $cfg('hazel'), 'docs' => $cfg('hazel'), 'void' => $cfg('hazel'), 'shell' => $cfg('hazel'), 'deep' => $cfg('hazel'), 'nofolder' => $cfg('hazel'), 'far' => ['shareUseCache' => 'no'], 'gone' => []]];
    $f = fn (string $p): array => ['path' => "/mnt/user/$p", 'share' => explode('/', $p)[0]];
    $app = fn (string $n, array $folders, array $more = []): array => $more + ['name' => $n, 'folders' => array_map($f, $folders), 'shares' => [], 'containers' => [$n], 'templates' => ["my-$n.xml"]];
    $view = ['server' => ['set' => ['place' => 'packs', 'shares' => array_map(fn ($n) => ['name' => $n] + ($n === 'docs' ? ['ds_in' => ['docs/Fotos', 'docs/Leer']] : []), ['docs', 'void', 'shell', 'deep', 'nofolder', 'far', 'gone', 'packs', BACKUP_OFFICE_SHARE])]],
        'apps' => [$app('Runs', ['appdata/full']), $app('Hollow', ['appdata/hollow']), $app('NoMore', ['appdata/full']), $app('Tpl', ['appdata/full']), $app('Two', ['appdata/full', 'far/x']), $app('Bare', []), $app('Half', ['appdata/full', 'appdata/hollow']), $app('Lost', ['appdata/full', 'appdata/nowhere']), $app('Both', ['appdata/full', 'appdata/nowhere', 'appdata/hollow']), $app('None', ['appdata/nowhere', 'far/x']), $app('Off', ['appdata/full', 'appdata/nowhere']), $app('Lone', ['appdata/nowhere'])],
        'vms' => [['name' => 'Win', 'folders' => []], ['name' => 'Off', 'folders' => []]]];
    try {
        $now = ['vms' => ['Win' => 'shut off'], 'containers' => ['Runs' => [], 'Hollow' => [], 'Two' => [], 'Bare' => [], 'Half' => [], 'Lost' => [], 'Both' => [], 'None' => [], 'Lone' => []], 'templates' => "$tmp/mnt/tpl"];
        $h = rsoHere($view, $ctx, $now, $hollow, $absent);
        same('is it here (Z1, Z2): a share - something in it, empty, only what a Mac or Windows leaves behind, that in a folder of it (never looked deeper), no folder yet, a sleeping disk, no such share; never the backup place or the office\'s own', ['share:docs' => 'here', 'share:void' => 'empty', 'share:shell' => 'empty', 'share:deep' => 'here', 'share:nofolder' => 'empty', 'share:far' => 'asleep', 'share:gone' => 'missing'],
            array_filter($h, fn ($k) => str_starts_with($k, 'share:'), ARRAY_FILTER_USE_KEY));
        same('is it here: a dataset or folder in a share - something in it, or empty', ['here', 'empty'], [$h['inside:docs/Fotos'], $h['inside:docs/Leer']]);
        same('is it here: a VM - defined here or not', ['here', 'missing'], [$h['vm:Win'], $h['vm:Off']]);
        same('is it here: an app - container and data; an empty folder; data but neither container nor template; the template is enough; one of its folders on a sleeping disk; no folder at all; one folder with data and one empty (test4\'s S3 server: nobody knows whether it always was); Z4: one folder not there; both; none there and one asleep; not there, and no container; its only one not there',
            ['app:Runs' => 'here', 'app:Hollow' => 'missing', 'app:NoMore' => 'missing', 'app:Tpl' => 'here', 'app:Two' => 'asleep', 'app:Bare' => 'here', 'app:Half' => 'part', 'app:Lost' => 'part', 'app:Both' => 'part', 'app:None' => 'asleep', 'app:Off' => 'missing', 'app:Lone' => 'missing'], array_filter($h, fn ($k) => str_starts_with($k, 'app:'), ARRAY_FILTER_USE_KEY));
        same('is it here: … the empty one is named, and the one not there', [['app:Half' => ['appdata/hollow'], 'app:Both' => ['appdata/hollow']], ['app:Lost' => ['appdata/nowhere'], 'app:Both' => ['appdata/nowhere']]], [$hollow, $absent]);
        // Z1: an empty share whose last moment at a partner held something is missing; an earlier one, a small one or one without a size says nothing
        $at = fn (?int ...$bytes): string => rsoHere(['partners' => array_map(fn ($b, $i) => ['units' => [['unit' => 'share:void', 'snaps' => [['name' => 's', 'creation' => 10 - $i, 'referenced' => $b]]]]], $bytes, array_keys($bytes))] + $view, $ctx, $now)['share:void'];
        same('is it here Z1: an empty share - its last copy held 5 MB, just 1 MB, less, nobody knows; the newest of two partners\' counts; a copy from before the pairing', ['missing', 'missing', 'empty', 'empty', 'empty', 'missing', 'missing'],
            [$at(5 << 20), $at(1 << 20), $at((1 << 20) - 1), $at(null), $at(98304, 5 << 20), $at(5 << 20, 98304),
             rsoHere(['partners' => [['units' => [rsoUnit(['unit' => 'share:void', 'snaps' => [], 'old' => [['stamp' => 'x', 'snaps' => []], ['stamp' => 'y', 'snaps' => [['name' => 's', 'creation' => 3, 'referenced' => 5 << 20]]]]])]]]] + $view, $ctx, $now)['share:void']]);
        $quiet = rsoHere($view, $ctx, ['vms' => null, 'containers' => null] + $now);
        same('is it here: the VM service or Docker doesn\'t answer - not looked, never «missing»; an empty folder is missing all the same', ['asleep', 'asleep', 'here', 'missing'], [$quiet['vm:Off'], $quiet['app:NoMore'], $quiet['app:Tpl'], $quiet['app:Hollow']]);
    } finally {
        $GLOBALS['rs'] = $saved;
        hardeningRm($tmp);
    }
}

/** … on the page: what stands on the list, with what is here, and when his overview says so */
function testRestoreOldPage(): void
{
    $saved = $GLOBALS['rs'] ?? [];
    $tmp = hardeningTmp('restore-old-page');
    @mkdir("$tmp/data", 0700, true);
    $GLOBALS['rs'] = ['data' => "$tmp/data", 'state' => null];
    $file = "$tmp/data/old-server.json";
    $world = restoreOldWorld();
    // the state after this server's own set-up, his list with $here of it here: id => here|asleep, everything else missing
    $after = function (array $world, array $here = [], array $more = [], string $host = 'NewBox') use ($file): array {
        @unlink($file);
        rsoKeep($world);
        $old = rsoState(true, ['fs' => [], 'asleep' => [], 'settings' => [], 'cfg' => [], 'shares_ini' => []], fn () => null, ['vms' => [], 'containers' => [], 'templates' => '/nowhere']);
        $old[0]['here'] = array_replace(array_fill_keys(array_keys($old[0]['here']), 'missing'), $here === ['*'] ? array_fill_keys(array_keys($old[0]['here']), 'here') : $here);
        $old[0] = $more + $old[0];
        return restoreOldAfter($old, $host);
    };
    try {
        // the partner never answered the ticket; its units are only what the ticket was given for
        $silent = $world;
        $silent['partners'][0] = ['looked' => null, 'reachable' => null, 'units' => array_map(fn ($u) => ['known' => false, 'snaps' => [], 'newest' => null] + $u, $world['partners'][0]['units'])] + $world['partners'][0];
        // a USB disk of plain files, connected for restore: archiv is on it, media is not; both were set to go offsite there
        $disk = $world;
        $disk['partners'] = [];
        $disk['server']['set'] = ['targets' => [['id' => UF_ID, 'name' => 'USO-7e57', 'level' => 'usb', 'mode' => 'files']], 'shares' => array_map(fn ($s) => ['mode' => 'kopia', 'partner' => false, 'partners' => []] + ($s['name'] === 'archiv' ? ['usb' => ['n' => 1, 'newest' => 5, 'disks' => ['USO-7e57'], 'present' => true]] : []) + $s, $world['server']['set']['shares'])] + $world['server']['set'];
        $disk['targets']['rows'] = [['id' => UF_ID, 'key' => 'ro-' . UF_ID, 'name' => 'USO-7e57', 'kind' => 'usb', 'mode' => 'files', 'own' => false, 'server' => 'OldBox', 'list' => ['cut' => false]]];
        // … taken over before the set-up: it is this server's own then, and nothing is known of its states any more
        $taken = $disk;
        $taken['targets']['rows'] = [['own' => true, 'key' => UF_ID, 'server' => null, 'list' => null] + $disk['targets']['rows'][0]];
        $taken['server']['set']['shares'] = array_map(fn ($s) => array_diff_key($s, ['usb' => 1]), $disk['server']['set']['shares']);
        $afterTaken = $after($disk);
        @unlink($file);
        rsoKeep($disk);
        rsoKeep($taken);
        $afterTaken['old_server'][0]['view'] = rsoRead()[0]['view'];
        $all = ['share:archiv', 'share:media', 'share:domains', 'inside:docs/Fotos', 'vm:Half', 'share:appdata', 'share:docs', 'app:Jellyfin'];
        $twins = $world;                         // a share, an app and a VM of one name, on a USB disk
        $twins['partners'] = [];
        $twins['server']['set'] = ['targets' => [['id' => UF_ID, 'name' => 'USO-7e57', 'level' => 'usb', 'mode' => 'files']], 'shares' => [['name' => 'appdata', 'mode' => 'snapshot', 'partner' => false], ['name' => 'Jellyfin', 'mode' => 'off', 'partner' => false]]] + $world['server']['set'];
        $twins['apps'][0]['folders'][0]['taken'] = true;
        $twins['vms'] = [];
        $living = ['partners' => $world['partners']] + $after($world, [], [], 'OldBox');         // the ticket still open, the new server has the old one's name
        $broken = ['old_server' => null, 'old_broken' => '/d/old-server.json'] + $after($world);
        $two = $after($world);
        $two['old_server'][] = ['id' => 'aaaaaaaaaaaa', 'host' => 'Older'] + $two['old_server'][0];
        $cases = ['before' => $world, 'before_silent' => $silent, 'after' => $after($world), 'living' => $living, 'full' => $after($world, ['*'], [], 'OldBox'), 'some' => $after($world, ['share:docs' => 'here', 'app:Jellyfin' => 'asleep', 'vm:Half' => 'here', 'share:archiv' => 'asleep']),
            'back' => $after($world, [], ['back' => ['share:docs', 'app:Jellyfin']]), 'ticked' => $after($world, [], ['done' => $all]), 'part' => $after($world, [], ['done' => ['share:media', 'inside:docs/Fotos']]), 'silent' => $after($silent), 'disk' => $after($disk), 'taken' => $afterTaken,
            'hollow' => $after($world, ['app:Jellyfin' => 'part', 'share:docs' => 'here'], ['hollow' => ['app:Jellyfin' => ['appdata/jellyfin']]]), 'twins' => $after($twins), 'broken' => $broken, 'two' => $two];
        foreach (['en', 'de', 'it', 'fr', 'es'] as $lang) {
            $r = newServerNode($tmp, ['states' => $cases], $lang);
            if ($r === null) {
                return;
            }
            same("old server page ($lang): every word is there", [], $r['missing']);
            if ($lang !== 'en') {
                continue;
            }
            $ids = fn (string $c, string $k = 'rows', int $i = 0): array => array_column($r['states'][$c]['old'][$i][$k] ?? [], 'id');
            $text = fn (string $c): array => array_column($r['states'][$c]['old'][0]['rows'] ?? [], 'text', 'id');
            $move = fn (string $c): string => implode("\n", $r['states'][$c]['move']);
            $note = fn (string $c): string => implode("\n", array_filter($r['states'][$c]['notices'], fn ($l) => str_contains($l, 'still missing here')));
            same('old server page: before the set-up the steps have it; after it and the first run it is still named, also when the new server has the old one\'s name; and what had a copy and isn\'t here (F3)', [[], $all, $all], [$r['states']['before']['old'], $ids('after'), $ids('living')]);
            $facts = $r['states']['before']['facts'];
            same('old server page: … as steps 3 and 7 said before', [['archiv', 'media'], ['domains'], ['docs/Fotos'], ['Half']], [$facts['lostShares'], array_column($facts['partShares'], 'name'), $facts['inside'], $facts['lostVms']]);
            $t = $text('after');
            same('old server page: word for word', ['archiv: no copy outside OldBox', 'domains: only this had a copy: Half', 'docs/Fotos: was a ZFS dataset of its own, and in no copy I know of', 'VM Half: no complete copy', 'Share docs: was at Vault, isn\'t here yet', 'App Jellyfin: was at Vault, isn\'t here yet'],
                [$t['share:archiv'], $t['share:domains'], $t['inside:docs/Fotos'], $t['vm:Half'], $t['share:docs'], $t['app:Jellyfin']]);
            check('old server page: above the steps, once', strpos($move('after'), 'Still open from the old server OldBox') < strpos($move('after'), '1. Unraid') && substr_count($move('after'), 'archiv: no copy outside OldBox') === 1, $move('after'));
            same('old server page: a ticket still open and the old name - this server\'s own new share is never said to be missing at the partner', false, str_contains($move('living'), 'fresh: no copy outside OldBox'));
            same('old server page, one rule: all of it here, VMs and datasets too (the office installed anew on the very same server) - no alarm, the list of what had no copy still stands, with that word', ['', ['share:archiv', 'share:media', 'share:domains', 'inside:docs/Fotos', 'vm:Half'], [4, 1]],
                [$note('full'), $ids('full'), [substr_count($move('full'), 'not empty here'), substr_count($move('full'), "\nis here")]]);
            $some = $r['states']['some']['old'][0];
            same('old server page, one rule: only what is surely missing counts - not what is here, nor what sleeps; that is named as not looked', [true, ['share:archiv', 'share:media', 'share:domains', 'inside:docs/Fotos', 'vm:Half', 'share:appdata'], ['App Jellyfin'], true],
                [str_contains($note('some'), '4 things of the old server OldBox are still missing here'), array_column($some['rows'], 'id'), $some['unlooked'], str_contains($move('some'), 'I haven\'t looked') && substr_count($move('some'), "\nnot looked") === 1], $move('some'));
            // (2.0.4 Z2, Z5: it went without a word before)
            same('old server page: what had a copy and was here once isn\'t «not here yet» again - named all the same, folded, never as here', [[], true, false],
                [array_values(array_intersect($ids('back'), ['share:docs', 'app:Jellyfin'])), str_contains($move('back'), "> 2 were here once and aren't any more\n> - Share docs\n> - App Jellyfin"), str_contains($move('back'), 'have content here already')], $move('back'));
            same('old server page: ticked off - no longer open, folded away', [['share:archiv', 'share:domains', 'vm:Half', 'share:appdata', 'share:docs', 'app:Jellyfin'], true], [$ids('part', 'open'), str_contains($move('part'), '> media: no copy outside OldBox')]);
            check('old server page: everything ticked never sounds like everything back, and is no alarm any more', $note('ticked') === '' && str_contains($move('ticked'), 'That doesn\'t mean everything is back') && !str_contains($move('ticked'), 'Tick everything'), $move('ticked'));
            same('old server page F3: a ticket never answered - not known, never «there»; before the set-up step 7 says so too, and never that everything has a copy', ['Share docs: isn\'t here yet. Whether Vault has a copy isn\'t known, the ticket was never answered', [], true, true, false],
                [$text('silent')['share:docs'] ?? null, array_values(array_filter($text('silent'), fn ($x) => str_contains($x, 'was at Vault'))), str_contains($move('before_silent'), 'Whether Vault has a copy of these isn\'t known yet'), str_contains($move('before_silent'), "\n- docs"), str_contains($move('before_silent'), 'Every share and VM')], $move('before_silent'));
            same('old server page, one rule: an app with an empty folder - on the list with that folder, no alarm for it', ['App Jellyfin: is here, but nothing lies in appdata/jellyfin. If that was always empty, tick it', true],
                [$text('hollow')['app:Jellyfin'] ?? null, str_contains($note('hollow'), '6 things of the old server OldBox')], $note('hollow'));
            $d = $text('taken');
            same('old server page W1: a USB disk taken over before the set-up - what its list said still holds: archiv is on it, media never was', ['Share archiv: only on a USB disk, isn\'t here yet', 'media: no copy outside OldBox', $text('disk')], [$d['share:archiv'] ?? null, $d['share:media'] ?? null, $d]);
            $w = $text('twins');
            same('old server page N1: a share and an app of one name - a line each, a tick each', [true, true], [str_contains($w['share:Jellyfin'] ?? '', 'no copy outside'), str_contains($w['app:Jellyfin'] ?? '', 'only on a USB disk')], jsonEncode($w));
            check('old server page N4: a file that can\'t be read is said, with where it lies', str_contains($move('broken'), '/d/old-server.json') && !str_contains($move('after'), '/d/old-server.json'), $move('broken'));
            same('old server page F1: two old servers - a list each, each named in the overview', [2, true, true], [count($r['states']['two']['old']), str_contains($note('two'), 'OldBox'), str_contains($note('two'), 'Older')]);
        }
    } finally {
        $GLOBALS['rs'] = $saved;
        hardeningRm($tmp);
    }
}

/**
 * The second review of it (Z1-Z5), agent and page together: a tree of folders, his look at it, then the list and the overview. An empty share that is here is
 * no loss, what a Mac leaves behind is no content, «was at Vault» holds for all of an app, a missing folder isn't a missing app, and nothing goes without a word.
 */
function testRestoreOldAgain(): void
{
    $saved = $GLOBALS['rs'] ?? [];
    $tmp = hardeningTmp('restore-old-again');
    @mkdir("$tmp/data", 0700, true);
    $GLOBALS['rs'] = ['data' => "$tmp/data", 'state' => null];
    $n = 0;
    // the state after the set-up, with this in the shares here («x/»: a folder, else a file) and these containers; $first: a look before it, the tree then
    $after = function (array $world, array $tree, array $apps = ['Jellyfin'], string $host = 'NewBox', ?array $first = null, array $done = []) use ($tmp, &$n): array {
        @unlink("$tmp/data/old-server.json");
        rsoKeep($world);
        $old = null;
        foreach ($first === null ? [$tree] : [$first, $tree] as $t) {
            $mnt = "$tmp/mnt" . ++$n;
            foreach ($t as $p) {
                @mkdir("$mnt/hazel/" . (str_ends_with($p, '/') ? $p : dirname($p)), 0755, true);
                str_ends_with($p, '/') || touch("$mnt/hazel/$p");
            }
            $names = array_values(array_unique(array_map(fn ($p) => explode('/', $p)[0], $t)));
            $old = rsoState(true, ['fs' => ['hazel' => 'zfs'], 'asleep' => [], 'settings' => [], 'shares_ini' => array_fill_keys($names, []), 'cfg' => array_fill_keys($names, ['shareUseCache' => 'only', 'shareCachePool' => 'hazel']), 'mnt' => $mnt],
                fn () => null, ['vms' => ['Half' => 'running'], 'containers' => array_fill_keys($apps, []), 'templates' => '/nowhere']);
        }
        $old[0]['done'] = $done;
        return restoreOldAfter($old, $host);
    };
    $sized = function (array $world, ?int $bytes): array {
        foreach ($world['partners'][0]['units'] as $i => $u) {
            $world['partners'][0]['units'][$i]['snaps'][0]['referenced'] = $bytes;
        }
        return $world;
    };
    try {
        // its pool isn't mounted, or there is none of that name: nobody looked - never «here and empty», which would be ticked off
        $off = ['fs' => ['maple' => 'zfs'], 'asleep' => [], 'settings' => [], 'shares_ini' => ['docs' => []], 'cfg' => ['docs' => ['shareUseCache' => 'only', 'shareCachePool' => 'hazel']], 'mnt' => "$tmp/none"];
        $on = ['fs' => ['hazel' => 'zfs']] + $off;
        same('old server: a share whose pool isn\'t mounted is not looked at, never empty; mounted and nothing on it - empty',
            [['asleep', false], ['asleep', false], ['missing', true]], [[rsoPath('docs', $off, $e), $e], [rsoPath('docs/a', $off, $e), $e], [rsoPath('docs', $on, $e), $e]]);
        $world = restoreOldWorld();                 // (without the dataset in docs and the VM that lay there only in part)
        $world['vms'] = [];
        $world['apps'][0]['containers'] = [['name' => 'Jellyfin']];
        foreach ($world['server']['set']['shares'] as $i => $s) {
            unset($world['server']['set']['shares'][$i]['ds_in']);
        }
        $bare = ['appdata/jellyfin/library.db', 'archiv/', 'docs/', 'domains/', 'media/'];
        // Z3: an app with a second folder in media
        $f = $world['apps'][0]['folders'][0];
        $two = $world;
        $two['apps'][0]['folders'] = [['own_ds' => null] + $f, ['path' => '/mnt/user/media/tv', 'share' => 'media', 'own_ds' => null] + $f];
        $two['apps'][0]['unit_holds'] = null;
        $at = $two;
        $at['partners'][0]['units'] = array_values(array_filter(array_map(fn ($u) => ['unit' => $u['unit'] === 'share:docs' ? 'share:media' : $u['unit']] + $u, $two['partners'][0]['units']), fn ($u) => in_array($u['unit'], ['place', 'share:media'], true)));
        $whole = $at;
        $whole['partners'][0]['units'][] = ['unit' => 'share:appdata'] + $at['partners'][0]['units'][1];
        $set = ['partners' => []] + $two;
        $set['server']['set'] = ['kopia' => true, 'shares' => array_map(fn ($s) => ['partner' => false, 'partners' => []] + $s, $two['server']['set']['shares'])] + $two['server']['set'];
        $set['apps'][0]['folders'][1]['taken'] = true;
        $usb = $set;
        $usb['server']['set'] = ['kopia' => false, 'targets' => [['id' => UF_ID, 'name' => 'USO-7e57', 'level' => 'usb', 'mode' => 'files']]] + $set['server']['set'];
        $usb['apps'][0]['folders'][1] = ['taken' => false, 'usb' => ['n' => 1, 'newest' => 5, 'disks' => ['USO-7e57'], 'present' => true]] + $set['apps'][0]['folders'][1];
        $usb['targets']['rows'] = [['id' => UF_ID, 'key' => 'ro-' . UF_ID, 'name' => 'USO-7e57', 'kind' => 'usb', 'mode' => 'files', 'own' => false, 'server' => 'OldBox', 'list' => ['cut' => false]]];
        // everything went offsite, the VM too, and all of it is here
        $off = restoreOldWorld();
        $off['partners'] = [];
        $off['apps'] = $world['apps'];
        $off['server']['set'] = ['kopia' => true, 'vm_kopia' => ['Half'], 'shares' => array_map(fn ($s) => ['mode' => 'kopia', 'partner' => false, 'partners' => []] + $s, $off['server']['set']['shares'])] + $off['server']['set'];
        $off['apps'][0]['folders'][0]['taken'] = true;
        $full = ['appdata/jellyfin/library.db', 'archiv/x', 'docs/Fotos/x', 'domains/x', 'media/x'];
        $every = ['share:appdata', 'share:archiv', 'share:docs', 'share:domains', 'share:media', 'app:Jellyfin', 'vm:Half'];
        $mac = ['docs/.DS_Store', 'docs/._x', 'docs/.recycle.bin/', 'docs/Thumbs.db'];
        $cases = ['same' => $after($world, $bare, ['Jellyfin'], 'oldbox'), 'same_had' => $after($sized($world, 5 << 20), $bare, ['Jellyfin'], 'oldbox'), 'other' => $after($world, $bare), 'nosize' => $after($sized($world, null), $bare),
            'mac' => $after($sized($world, 5 << 20), [...$bare, ...$mac]), 'mac_back' => $after($sized($world, 5 << 20), $bare, ['Jellyfin'], 'NewBox', [...$bare, 'docs/letter.odt']),
            'at' => $after($at, ['docs/'], []), 'whole' => $after($whole, ['docs/'], []), 'set' => $after($set, ['docs/'], []), 'usb' => $after($usb, ['docs/'], []),
            'gone' => $after($whole, ['appdata/jellyfin/x', 'docs/']), 'gone_empty' => $after($whole, ['appdata/jellyfin/', 'media/tv/x']),
            'fold' => $after($off, $full), 'fold_done' => $after($off, $full, ['Jellyfin'], 'NewBox', null, $every)];
        foreach (['en', 'de', 'it', 'fr', 'es'] as $lang) {
            $r = newServerNode($tmp, ['states' => $cases], $lang);
            if ($r === null) {
                return;
            }
            same("old server again ($lang): every word is there", [], $r['missing']);
            if ($lang !== 'en') {
                continue;
            }
            $text = fn (string $c): array => array_column($r['states'][$c]['old'][0]['rows'] ?? [], 'text', 'id');
            $move = fn (string $c): string => implode("\n", $r['states'][$c]['move']);
            $note = fn (string $c): string => implode("\n", array_filter($r['states'][$c]['notices'], fn ($l) => str_contains($l, 'still missing here')));
            same('old server Z1: the office anew on the very same server, its shares always empty - no alarm, each on the list with its word, never «the old server»',
                ['', 'archiv: no copy outside OldBox. It is here and empty. If it always was, tick it', 'Share docs: is here and empty. If it always was, tick it', true, false],
                [$note('same'), $text('same')['share:archiv'] ?? null, $text('same')['share:docs'] ?? null, str_contains($move('same'), 'From OldBox, before the new setup'), str_contains($move('same'), 'old server OldBox')], $move('same'));
            same('old server Z1: … a share that held something at the partner is missing all the same, in the overview by the same word; no size known - on the list, no alarm',
                ['One thing from OldBox, before the new setup, is still missing here. It stays on my list until you tick it.', 'Share docs: was at Vault, isn\'t here yet', '', 'Share docs: is here and empty. If it always was, tick it'],
                [$note('same_had'), $text('same_had')['share:docs'] ?? null, $note('nosize'), $text('nosize')['share:docs'] ?? null]);
            same('old server Z1: … under another name it is the old server', [true, false], [str_contains($move('other'), 'Still open from the old server OldBox'), str_contains($move('other'), 'before the new setup')]);
            same('old server Z2: a new share only opened on a Mac - what lay at the partner is still missing', ['Share docs: was at Vault, isn\'t here yet', [], true],
                [$text('mac')['share:docs'] ?? null, array_values(array_intersect($cases['mac']['old_server'][0]['back'], ['share:docs'])), str_contains($note('mac'), 'One thing of the old server OldBox')], $move('mac'));
            same('old server Z2: a share with content once and emptied since - no line any more, and named under the list', [false, true], [isset($text('mac_back')['share:docs']), str_contains($move('mac_back'), "> 1 was here once and isn't any more\n> - Share docs")], $move('mac_back'));
            same('old server Z3: an app of which only one folder lay there - said with that folder: at the partner, by the settings, on a USB disk; all of it there - as before',
                ['App Jellyfin: isn\'t here yet, was only partly at Vault: media/tv', 'App Jellyfin: was at Vault, isn\'t here yet', 'App Jellyfin: isn\'t here yet. By the settings a copy of only this went offsite or to a partner: media/tv', 'App Jellyfin: isn\'t here yet, only partly on a USB disk: media/tv'],
                array_map(fn ($c) => $text($c)['app:Jellyfin'] ?? null, ['at', 'whole', 'set', 'usb']));
            same('old server Z4: a running app without one of its folders - here, with what is missing, no alarm for it; another one empty',
                ['App Jellyfin: is here, but media/tv is missing', 'App Jellyfin: is here, but nothing lies in appdata/jellyfin. If that was always empty, tick it', false],
                [$text('gone')['app:Jellyfin'] ?? null, $text('gone_empty')['app:Jellyfin'] ?? null, in_array('missing', array_column(array_filter($r['states']['gone']['old'][0]['rows'], fn ($x) => $x['id'] === 'app:Jellyfin'), 'now'), true)]);
            same('old server Z5: an app started from its template has content - named under the list, never as the old state', [false, true],
                [isset($text('same')['app:Jellyfin']), str_contains($move('same'), "have content here already\n> - Share appdata\n> - App Jellyfin\n> Whether it is the old state, I don't know.")], $move('same'));
            same('old server Z5: only that is left - the list stays with it, a VM as defined and no more, and «Tick everything» closes it', [[], true, true, true, false],
                [array_keys($text('fold')), str_contains($move('fold'), '> 6 have content here already'), str_contains($move('fold'), "> 1 VM is defined here already\n> - VM Half\n> Whether"), str_contains($move('fold'), '[Tick everything]'), str_contains($move('fold_done'), 'OldBox')], $move('fold') . "\n--\n" . $move('fold_done'));
        }
    } finally {
        $GLOBALS['rs'] = $saved;
        hardeningRm($tmp);
    }
}

/** N4: a folder in the fetched appdata that belongs to no app of the last package is named, with the way to its place */
function testRestoreNoApp(): void
{
    $saved = $GLOBALS['rs'] ?? [];
    $tmp = hardeningTmp('restore-noapp');
    try {
        $mnt = "$tmp/restored/Vault-share-appdata";
        foreach (['immich/library', 'jellyfin/config', 'leer', '.UnraidSecretaryOffice-restore-20261223-085301', 'old.aside-20261223-085301', 'half/data', BACKUP_OFFICE_SHARE . '/data'] as $d) {
            @mkdir("$mnt/$d", 0755, true);
        }
        foreach (['immich/library/a', 'jellyfin/config/b', '.UnraidSecretaryOffice-restore-20261223-085301/c', 'old.aside-20261223-085301/c', 'half/data/d', 'loose.txt', BACKUP_OFFICE_SHARE . '/data/office.json'] as $x) {
            file_put_contents("$mnt/$x", 'x');
        }
        symlink('/etc', "$mnt/link");
        @mkdir("$tmp/mnt/hazel/appdata/half", 0755, true);
        file_put_contents("$tmp/mnt/hazel/appdata/half/e", 'x');
        $ds = 'hazel/UnraidSecretaryOffice-restored/share-appdata';
        file_put_contents("$tmp/mounts", "$ds $mnt zfs ro 0 0\n");
        $GLOBALS['rs'] = ['data' => "$tmp/data", 'job_file' => "$tmp/job.json", 'restored_root' => "$tmp/restored", 'mounts_file' => "$tmp/mounts", 'state' => null];
        rsPrivateDir("$tmp/data");
        $id = '20261223-085301-aa01';
        rsPrivateDir("$tmp/data/$id");
        $j = ['id' => $id, 'kind' => 'partner', 'what' => 'appdata', 'target' => ['pair' => 'a1b2c3d4', 'unit' => 'share:appdata', 'dataset' => $ds, 'path' => '/mnt/user/appdata', 'snap' => 'uso-backup-20261223-0440'], 'result' => 'ok', 'steps' => [], 'created' => 1, 'finished' => 2,
            'pulled' => [['dataset' => $ds, 'pair' => 'a1b2c3d4', 'partner' => 'Vault', 'unit' => 'share:appdata', 'snap' => 'uso-backup-20261223-0440', 'time' => 1, 'mount' => $mnt, 'path' => '/mnt/user/appdata']]];
        file_put_contents("$tmp/data/$id/journal.json", json_encode($j));
        $apps = [['id' => 'Jellyfin', 'name' => 'Jellyfin', 'folders' => [['path' => '/mnt/user/appdata/jellyfin']], 'shares' => [['path' => '/mnt/user/media']]]];
        $ctx = ['mnt' => "$tmp/mnt", 'fs' => ['hazel' => 'zfs'], 'asleep' => [], 'settings' => [], 'cfg' => ['appdata' => ['shareUseCache' => 'only', 'shareCachePool' => 'hazel']], 'shares_ini' => null];
        $of = fn (array $r, ?array $a = null, ?array $c = null): ?array => rsoNoApp([$r], $a ?? $apps, [], $c ?? $ctx, [])[0]['no_app'] ?? null;
        $row = rsJournals()[0];
        $want = [['name' => 'half', 'here' => true], ['name' => 'immich', 'here' => false]];
        same('no app: immich lies in the fetched appdata and belongs to no app; what is here already is said; never an empty place, a link, a file or his own leftovers, nor the office\'s own folder (F4)', $want, $of($row));
        same('no app F4: … nor one that is this office\'s own place here - its button would only be refused', [['name' => 'half', 'here' => true]], rsoNoApp([$row], $apps, [], $ctx, [], '/mnt/user/appdata/immich/restore')[0]['no_app'] ?? null);
        $far = ['fs' => ['hazel' => 'zfs', 'disk1' => 'xfs'], 'asleep' => ['disk1' => true], 'cfg' => ['appdata' => ['shareUseCache' => 'yes', 'shareCachePool' => 'hazel']]] + $ctx;
        same('no app N6: a disk of the share here sleeps - not looked, never «not here»; what lies on the awake one is seen', [['name' => 'half', 'here' => true], ['name' => 'immich', 'here' => null]], $of($row, null, $far));
        @mkdir("$tmp/many", 0755, true);
        foreach (range(1, RSO_NOAPP_MAX) as $i) {
            touch("$tmp/many/" . sprintf('%05d', $i));
        }
        @mkdir("$tmp/many/zlast/x", 0755, true);
        same('no app: no package at hand - nobody knows whose a folder is: nothing said', null, $of($row, []));
        same('no app: put back, failed or swapped in: nothing', [null, null, null], [$of(['putback' => ['result' => 'ok']] + $row), $of(['result' => 'failed'] + $row), $of(['swapped_by' => 'x'] + $row)]);
        same('no app: another share than the apps\' is no matter of apps', null, $of(['target' => ['unit' => 'share:docs'] + $row['target']] + $row));
        $asleep = ['asleep' => ['hazel' => true]] + $ctx;
        $GLOBALS['rs']['state'] = ['restores' => [['no_app' => [['name' => 'immich', 'here' => false]]] + $row]];
        $kept = $of($row, null, $asleep);
        $GLOBALS['rs']['state'] = null;
        same('no app: its pool asleep - as seen last, else nothing; never woken', [[['name' => 'immich', 'here' => false]], null], [$kept, $of($row, null, $asleep)]);
        // a whole share out of Kopia, in his restore folder
        @mkdir("$tmp/got/immich", 0755, true);
        @mkdir("$tmp/split/hazel/immich", 0755, true);
        file_put_contents("$tmp/got/immich/a", 'x');
        $kid = '20261223-095301-aa02';
        rsPrivateDir("$tmp/data/$kid");
        $kopia = function (string $host, array $target = []) use ($tmp, $kid): array {
            file_put_contents("$tmp/data/$kid/journal.json", json_encode(['id' => $kid, 'kind' => 'kopia', 'what' => 'appdata', 'target' => $target + ['source' => 'appdata', 'snapshot' => 'ab'], 'result' => 'ok', 'steps' => [['do' => 'kopia', 'state' => 'ok', 'host' => $host]], 'created' => 3, 'finished' => 4]));
            return rsJournals()[0];
        };
        same('no app: … the same for appdata out of Kopia; one that lies there per pool, or only one path of it: nothing guessed', [[['name' => 'immich', 'here' => false]], null, null],
            [$of($kopia("$tmp/got")), $of($kopia("$tmp/split")), $of($kopia("$tmp/got", ['path' => 'immich', 'live' => '/mnt/user/appdata/immich']))]);
        $many = rsoNoApp([$kopia("$tmp/many")], $apps, [], $ctx, [])[0];
        $few = rsoNoApp([$kopia("$tmp/got")], $apps, [], $ctx, [])[0];
        same('no app N6: more entries than he looks at - said, with how many', [RSO_NOAPP_MAX, false], [$many['no_app_more'] ?? null, isset($few['no_app_more'])]);
        @unlink("$tmp/data/$kid/journal.json");

        $world = restoreOldWorld();
        $world['restores'] = [['no_app' => [...$want, ['name' => 'sleeper', 'here' => null]], 'no_app_more' => RSO_NOAPP_MAX, 'finished' => 7] + $row, ['id' => '20261222-085301-aa00', 'no_app' => [['name' => 'immich', 'here' => false]]] + $row];
        foreach (['en', 'de', 'it', 'fr', 'es'] as $lang) {
            $r = newServerNode($tmp, ['states' => ['x' => $world]], $lang);
            if ($r === null) {
                return;
            }
            same("no app page ($lang): every word is there", [], $r['missing']);
            if ($lang !== 'en') {
                continue;
            }
            $x = $r['states']['x'];
            same('no app page: under the apps - only what isn\'t here yet, once, with its path and the way', ['This folder lies in appdata, but belongs to no app', 'immich', true], [$x['noApp']['open'][0] ?? null, $x['noApp']['open'][2] ?? null, in_array('[Now to its place…]', $x['noApp']['open'], true) && count(array_keys($x['noApp']['open'], 'immich', true)) === 1]);
            check('no app page: in the entry of the fetch all of them', in_array('half', $x['noApp']['each'][0], true) && in_array('immich', $x['noApp']['each'][0], true), jsonEncode($x['noApp']['each']));
            check('no app page N6: a folder whose disk sleeps here is «not looked» there, and none that isn\'t here yet under the apps; more than he looked at is said', in_array('sleeper', $x['noApp']['each'][0], true) && in_array('not looked', $x['noApp']['each'][0], true) && !in_array('sleeper', $x['noApp']['open'], true)
                && str_contains(implode("\n", $x['noApp']['each'][0]), 'more than 2000 entries') && !str_contains(implode("\n", $x['noApp']['each'][1]), 'entries'), jsonEncode($x['noApp']));
            check('no app page: on the way onto a new server in step 5, after the apps', ($at = array_search('immich', $x['move'], true)) !== false && $at > array_search('5. Bring everything else back', $x['move'], true) && $at < array_search('6. Only now: the backup', $x['move'], true), jsonEncode($x['move']));
        }
    } finally {
        $GLOBALS['rs'] = $saved;
        hardeningRm($tmp);
    }
}

/** The leftovers of 2.0.2 on the partner's way: what a state lacks, a second partner at a swap, a look's end, a ticket after pairing anew */
function testRestorePartnerLeftovers(): void
{
    $saved = $GLOBALS['rs'] ?? [];
    $tmp = hardeningTmp('partner-leftovers');
    foreach (["$tmp/place/server/shares", "$tmp/ub/state"] as $d) {
        @mkdir($d, 0755, true);
    }
    file_put_contents("$tmp/place/server/zfs-list.txt", "NAME USED REFER MOUNTPOINT\ncache/domains/V 1G 1G /mnt/cache/domains/V\ncache/domains/V/data 1G 1G /mnt/cache/domains/V/data\ncache/appdata/jellyfin 1G 1G /mnt/cache/appdata/jellyfin\ncache/appdata/jellyfin/data 1G 1G /mnt/cache/appdata/jellyfin/data\n");
    file_put_contents("$tmp/place/server/run.json", json_encode(['run' => '20261223-0440', 'files' => [['path' => 'zfs-list.txt', 'run' => '20261223-0440']]]));
    $pid = 'aabbccdd';
    $line = fn (string $run, array $left): string => json_encode(['run' => $run, 'started' => 1, 'finished' => 2, 'result' => 'ok', 'kopia' => ['done' => []], 'partner' => ['partners' => [['id' => $pid, 'name' => 'Vault']],
        'done' => array_map(fn ($u) => ['id' => $pid, 'unit' => $u, 'snap' => "uso-backup-$run", 'from' => null, 'bytes' => 1, 'seconds' => 1], ['place', 'vm:V', 'app:J']), 'skipped' => [], 'failed' => [], 'left_out' => $left]]) . "\n";
    file_put_contents("$tmp/ub/state/history.jsonl", $line('20261222-0440', [['id' => $pid, 'unit' => 'place', 'dataset' => 'cache/UnraidSecretaryOffice/x', 'folder' => 'x'],
        ['id' => $pid, 'unit' => 'app:J', 'dataset' => 'cache/appdata/jellyfin/cache', 'folder' => 'cache']]));
    $GLOBALS['rs'] = ['ub_data' => "$tmp/ub"] + $saved;
    $state = ['apps' => [['name' => 'J', 'folders' => [], 'unit_holds' => ['/mnt/user/appdata/jellyfin'], 'unit_ds' => '/mnt/user/appdata/jellyfin']], 'vms' => []];
    $c = ['old_shares' => "$tmp/place/server/shares"];
    same('partner leftovers R2: the backup place\'s states name what they lack, as the dialog does', [['lacks' => ['UnraidSecretaryOffice/x']], []],
        [rspSnapLacks($c, $state, $pid, 'place', 'uso-backup-20261222-0440'), rspSnapLacks($c, $state, $pid, 'place', 'uso-backup-20261101-0440')]);
    $g = rspUnitGaps($c, 'app:J', 'uso-backup-20261222-0440', $state, $pid);
    same('partner leftovers R3: one lacks for sure, another perhaps - when that one was a dataset, by its path, not by the unit\'s name', [['cache'], ['data'], (int) rsRunTime('20261223-0440')], [$g['names'], $g['maybe'], $g['maybe_when'] ?? 0]);
    check('partner leftovers R3: … the plan takes that time', str_contains((string) file_get_contents(OFFICE_DIR . '/agent/desks/restore-partner.php'), "'when' => \$gaps['maybe_when']"));
    $GLOBALS['rs'] = $saved;
    foreach (['en' => 'no record', 'de' => 'keine Aufzeichnung', 'it' => 'annotazioni', 'fr' => 'plus de trace', 'es' => 'registro'] as $l => $not) {
        $t = langFile(OFFICE_WEB . "/desks/restore/lang/$l.json")['pt.lacks_maybe_hint'];
        check("partner leftovers R1 ($l): «perhaps» claims no missing record - it comes with one, too", !str_contains($t, $not), $t);
    }
    if (posix_geteuid() !== 0) {
        check('partner leftovers: the rest as root only - not run here', true);
        hardeningRm($tmp);
        return;
    }
    exec('rm -rf ' . escapeshellarg($tmp) . '/*');
    [$A, $B, $id] = restorePartnerTestPair($tmp);
    $as = fn (string $code) => partnerTestAs($A, $A['pre'] . $code);
    // a share swapped in: the partner its copy came from has its own word; every other one it goes to is named, unless it goes on from the very same run
    same('partner leftovers, swap: the other partner the share goes to - its newest is of another run; of the same one, the one it came from, a share it never gets', [['homeserver'], [], [], []],
        $as('return [rspSwapOthers("ffffffff", "share:appdata", "uso-backup-20261006-0200"), rspSwapOthers("ffffffff", "share:appdata", "uso-backup-20261007-0200"), rspSwapOthers("' . $id . '", "share:appdata", "uso-backup-20261006-0200"), rspSwapOthers("ffffffff", "share:other", "uso-backup-20261006-0200")];'));
    // a look asked for or going on: its end is looked for within seconds; at rest once a minute
    $next = fn (string $before) => $as('$now = time(); partnerDirReady(dirname(rspHeldFile("' . $id . '"))); partnerWritePrivate(rspHeldFile("' . $id . '"), ["v" => 1, "looked" => $now, "tried" => $now, "reachable" => true, "why" => null, "units" => [], "unit_why" => []]); @unlink(rspWantFile());'
        . '$GLOBALS["rspLaunched"] = $now; ' . $before . ' $GLOBALS["rspNext"] = 0; rspTick(); @unlink(rspWantFile()); return $GLOBALS["rspNext"] - $now <= 5;');
    same('partner leftovers: «Look again» - its end is seen within seconds, not a minute later; nothing asked: once a minute', [true, false], [$next('rspWantLook();'), $next('')]);
    // paired with the ticket's partner since it was asked last
    same('partner leftovers F9: paired anew with the ticket\'s partner since its last answer - asked again (by the name or a host key); paired before, or with another: not', [true, true, false, false],
        $as('$p = partnerPairs()[0]; $t = ["kind" => "ticket", "name" => strtoupper($p["name"]), "pair" => ["host_keys" => []]]; $k = ["name" => "other", "pair" => ["host_keys" => $p["host_keys"]]] + $t; $o = ["name" => "other"] + $t;'
            . 'return [rspPairedSince($t, $p["paired"] - 5), rspPairedSince($k, $p["paired"] - 5), rspPairedSince($t, $p["paired"] + 5), rspPairedSince($o, $p["paired"] - 5)];'));
    // «Let go…» keeps for a day what a broken-off fetch goes on from - also after this server restarted (RAM empty); no longer than that, whatever a clock said
    $unit = 'share:appdata.old-20261005-0331';
    $open = fn (string $before = '') => partnerTestAs($B, $before . 'return partnerFetchOpen("' . $id . '", "' . $unit . '");');
    $first = $open('partnerDirReady(partnerDir()); touch(partnerFetchMark("' . $id . '", "' . $unit . '"));');
    exec('rm -rf ' . escapeshellarg("$B[run]/partner"));
    same('partner leftovers: the day for a fetch that broke off - it begins, a restart doesn\'t end it, the day does', [true, true, false],
        [$first, $open(), $open('touch(partnerFetchMark("' . $id . '", "' . $unit . '"), time() - 90000);')]);
    same('partner leftovers: … a mark from a clock that was ahead keeps the copy, and its day begins now: it ends, too', [true, true], partnerTestAs($B, '$f = partnerFetchMark("' . $id . '", "' . $unit . '"); touch($f, time() + 900000); $open = partnerFetchOpen("' . $id . '", "' . $unit . '"); clearstatcache(); return [$open, abs(time() - filemtime($f)) < 30];'));
    same('partner leftovers: … the mark of a door before this version (in RAM) still counts', true, $open('@unlink(partnerFetchMark("' . $id . '", "' . $unit . '")); partnerDirReady(partnerRunDir()); touch(partnerRunDir() . "/" . basename(partnerFetchMark("' . $id . '", "' . $unit . '")));'));
    same('partner leftovers W4: fetched whole - no mark is left, also not the one a door before this version set in RAM', [true, false], partnerTestAs($B, '$u = "' . $unit . '"; $id = "' . $id . '"; partnerDirReady(partnerRunDir()); touch(partnerFetchMark($id, $u)); touch(partnerRunDir() . "/" . basename(partnerFetchMark($id, $u)));'
        . '$open = partnerFetchOpen($id, $u); partnerFetchDone($id, $u); return [$open, partnerFetchOpen($id, $u)];'));
    same('partner leftovers: … one nobody came back for goes after a week, nothing else does', [false, true, true], partnerTestAs($B, '$a = partnerFetchMark("' . $id . '", "' . $unit . '"); $b = partnerFetchMark("' . $id . '", "place.old-20261006-0331-2"); $c = partnerDir() . "/notes.fetch-mine";'
        . 'touch($a, time() - 8 * 86400); touch($b, time() + 9 * 86400); touch($c, 5); partnerFetchSweep(); clearstatcache(); return [is_file($a), is_file($b), is_file($c)];'));
    hardeningRm($tmp);
}

/** The small things of the restore testers in the agent: a database that is another app, a folder that was a dataset, a VM that went */
function testRestoreTesterSmall(): void
{
    $saved = $GLOBALS['rs'] ?? [];
    $tmp = hardeningTmp('restore-small');
    $pkg = function (string $id, array $m) use ($tmp): void {
        @mkdir("$tmp/apps/$id", 0755, true);
        file_put_contents("$tmp/apps/$id/manifest.json", json_encode($m + ['name' => $id, 'run' => '20261223-0440', 'result' => 'ok', 'type' => 'template', 'files' => []]));
    };
    $c = fn (string $name, string $image, array $env = []): array => ['name' => $name, 'image' => $image, 'inspect' => ['Config' => ['Env' => $env], 'Mounts' => []]];
    $pkg('mariadb-nextcloud', ['containers' => [$c('mariadb-nextcloud', 'mariadb:11')], 'dumps' => [['container' => 'mariadb-nextcloud', 'type' => 'mariadb', 'state' => 'ok']], 'files' => [['path' => 'db/mariadb_mariadb-nextcloud_nextcloud.sql.gz', 'bytes' => 5, 'run' => '20261223-0440', 'what' => 'dump', 'container' => 'mariadb-nextcloud']]]);
    $pkg('Nextcloud', ['containers' => [$c('Nextcloud', 'nextcloud', ['MYSQL_HOST=mariadb-nextcloud:3306', 'MYSQL_PASSWORD=zz-secret'])]]);
    $pkg('Files', ['containers' => [$c('Files', 'filebrowser', ['NOTE=not the mariadb-nextcloud-2'])]]);
    $apps = array_column(rsPackagesRead($tmp)['apps'], null, 'id');
    same('restore small: Nextcloud\'s row names the app whose dump brings its database back; an app that names no other has none', [[['id' => 'mariadb-nextcloud', 'name' => 'mariadb-nextcloud']], null, null, 1],
        [$apps['Nextcloud']['db_in'] ?? null, $apps['Files']['db_in'] ?? null, $apps['mariadb-nextcloud']['db_in'] ?? null, count($apps['mariadb-nextcloud']['dumps'])]);
    check('restore small: … and never a value of a variable', !str_contains(jsonEncode($apps['Nextcloud']), 'zz-secret'));
    // it was a dataset of its own and comes back as a folder
    $f = fn (array $more): array => ['apps' => [['folders' => [['path' => '/mnt/user/appdata/jellyfin', 'whole' => false] + $more]]], 'vms' => []];
    $notes = function (array $state, string $method, array $steps = [1]): array { $plan = ['method' => $method, 'steps' => $steps, 'notes' => []]; rsPlanWasDataset($plan, $state, '/mnt/user/appdata/jellyfin'); return array_column($plan['notes'], 'key'); };
    $gone = $f(['own_ds' => true, 'places' => []]);
    $here = $f(['own_ds' => true, 'places' => [['exists' => true, 'own_dataset' => true]]]);
    same('restore small: to its place as an ordinary folder - said; beside, blocked, still a dataset here, or never one: nothing to say', [['note.files_was_dataset'], [], [], [], []],
        [$notes($gone, 'swap'), $notes($gone, 'copy'), $notes($gone, 'swap', []), $notes($here, 'swap'), $notes($f(['places' => []]), 'swap')]);
    // which VMs run, by libvirt's own notes in RAM: one stopped and removed changes the stamp his look goes by
    @mkdir("$tmp/libvirt/qemu", 0755, true);
    touch("$tmp/libvirt/libvirt-sock");
    touch("$tmp/libvirt/qemu/Testlinux.xml");
    $on = rsVmsStamp("$tmp/libvirt/libvirt-sock");
    unlink("$tmp/libvirt/qemu/Testlinux.xml");
    $off = rsVmsStamp("$tmp/libvirt/libvirt-sock");
    unlink("$tmp/libvirt/libvirt-sock");
    same('restore small: a VM that stopped changes what his look goes by; the service off is something else again', [true, true, true, false],
        [str_contains($on, 'Testlinux'), $on !== $off, $off !== rsVmsStamp("$tmp/libvirt/libvirt-sock"), str_contains($off, 'Testlinux')]);
    $GLOBALS['rs'] = $saved;
    hardeningRm($tmp);
}

/** … and on the pages (under node): the words that were not true, or not there */
function testRestoreTesterPages(): void
{
    $node = testsNode();
    if ($node === '') {
        check('tester pages: node is missing here - skipped', true);
        return;
    }
    $tmp = hardeningTmp('restore-pages');
    file_put_contents("$tmp/t.js", <<<'JS'
const fs = require('fs');
globalThis.OFFICE_DESK_TESTS = {};
globalThis.document = { hidden: false };
const T = (k, p) => k + (p && Object.keys(p).length ? ' ' + JSON.stringify(p) : '');
const mk = (tag, cls, text) => ({ tag, cls, text, textContent: text || '', dataset: {}, style: {}, kids: [], append(...c) { this.kids.push(...c); }, appendChild(c) { this.kids.push(c); return c; }, insertBefore(c) { this.kids.push(c); return c; }, setAttribute() {}, addEventListener() {}, querySelector: () => null, querySelectorAll: () => [] });
const texts = (e) => (e == null ? [] : typeof e === 'string' ? [e] : [e.textContent, ...(e.kids || []).flatMap(texts)].filter(Boolean));
const calls = [];
let next = null, timers = [], answer = { age: 0 };
globalThis.setTimeout = (f, ms) => { timers.push([f, ms]); return timers.length; };
globalThis.clearTimeout = () => {};
globalThis.window = { print: () => calls.push('print') };
globalThis.Office = { scope: () => T, t: T, el: mk, store: () => null, storeJson: () => null, desk: () => {}, places: () => {}, placesFrom: () => {}, placesTook: () => {}, has: () => false, selbar: () => {}, locale: 'en', agent: { running: true }, desks: new Map(),
  place: (a, n) => n, guideLine: () => null, namesSome: (l) => l.join(', '), keepInPlace: (r, f) => f(), sectionHead: (t, s, ...x) => { const h = mk('div'); h.append(t, ...x.filter((e) => e && e.tag)); return h; }, kopiaBack: { need: () => null, parts: () => [] }, safeHref: (h) => h, backupChip: () => null, toast: () => {}, stat: (o) => ({ o, dataset: {} }),
  sections: () => ({ el: {}, body: { querySelector: () => null, querySelectorAll: () => [] }, active: () => '', places: () => [], mount: () => false, render() {}, clear() {}, pick: (s) => calls.push('open ' + s), note: () => ({ tile: '' }) }),
  loadState: async (id, o, took) => { calls.push(o.stored ? 'kept' : o.fresh ? 'fresh' : 'look'); const j = { ok: true, state: next, ...answer }; took(j); return j; }, dialog: (x) => { calls.push('dialog ' + x.title + ': ' + texts(x.body).map((y) => y.split(' ')[0]).join(', ')); },
  fmt: { size: (b) => b + ' B', relative: (t) => 'rel ' + t, date: (t) => 'date ' + Math.floor(t / 60), time: (t) => 'time ' + t, number: String, duration: (s) => s + ' s', cron: String } };
(0, eval)(fs.readFileSync(process.argv[2] + '/desks/restore/desk.js', 'utf8'));
(0, eval)(fs.readFileSync(process.argv[2] + '/desks/backup/desk.js', 'utf8'));
const R = OFFICE_DESK_TESTS.restore, B = OFFICE_DESK_TESTS.backup, out = {};
const base = { engine: { found: true, settings: true, kopia: false }, kopia: {}, place: { share: 'UnraidSecretaryOffice', found: true, base: '/b' }, shares: [], shares_back: [], apps: [], vms: [], restores: [], partners: [], kept: [], server: null, offsite: { from: 'here', place: { how: 'off' }, shares: [], maps: {} }, networks: { list: [] }, targets: { rows: [], found: [], unknown: 0, kopia: null } };
const usb = (id, unit, more) => ({ id, time: 600, usb: { name: 'USO-1', unit }, ...more });
R.setState(base);
// the drill says what it doesn't try, only what there is
out.untried = [R.drillHelpers().untried()];
R.setState({ ...base, partners: [{ id: 'a', name: 'Tower', kind: 'pair', units: [{ unit: 'place', snaps: [{ name: 'x' }] }] }, { id: 't', name: 'Old', kind: 'ticket', units: [{ unit: 'place', snaps: [{ name: 'x' }] }] }, { id: 'b', name: 'Never', kind: 'pair', units: [{ unit: 'place', snaps: [] }] }], targets: { ...base.targets, rows: [{ own: true, name: 'USO-1' }, { own: false, name: 'theirs' }] } });
out.untried.push(R.drillHelpers().untried());
// two states of one disk and one time: whose; an empty one says so
const two = { moments: [usb('1', 'Shares/drop'), usb('2', 'Apps/Drop')] };
out.moments = [R.momentLabel(two.moments[0], two), R.momentLabel(two.moments[1], two), R.momentLabel(two.moments[0], { moments: [two.moments[0]] }), R.momentLabel(usb('1', 'Shares/drop', { holds: [] }), {}), R.momentLabel(usb('1', 'Shares/drop', { holds: null }), {})];
// a disk nobody looked at yet needs no Kopia; one in Kopia mode does
const kop = { container: null, docker: 'up' };
const sec = (tg) => { R.setState({ ...base, targets: { ...base.targets, kopia: kop, ...tg } }); return texts(R.targetsSection()).some((x) => x.startsWith('tg.no_container')); };
out.usb = [sec({ unknown: 1 }), sec({ found: [{ mode: 'files', label: 'x', whose: 'other_server' }] }), sec({ found: [{ mode: 'kopia', label: 'x', whose: 'other_server' }] })];
(async () => {
  // printing: a fresh look first, then the page as it is now
  next = { ...base, time: 2 };
  R.setState({ ...base, time: 1 });
  const find = (e, t) => (e && e.kids ? (e.textContent === t ? e : e.kids.map((k) => find(k, t)).find(Boolean)) : null);
  const print = async (a, running = true) => {
    answer = a; Office.agent.running = running;
    const b = find(R.moveSection(), 'move.print');
    calls.length = 0; timers = [];
    await (b && b.onclick ? b.onclick({}) : null);
    timers.forEach(([f]) => f());
    Office.agent.running = true;
    return calls.slice();
  };
  out.print = await print({ age: 0 });
  // the look didn't come about: the answer is the one he kept
  out.print_old = [await print({ age: 400 }), await print({ age: 400 }, false), await print({ ok: false, state: undefined })];
  // Mr. Backupsy: the reception, the run's word, the summary, the bubble after «I know, thanks»
  const sh = (name, partners) => [name, partners];
  const st = { found: true, shares: [{ name: 'a', mode: 'snapshot' }, { name: 'b', mode: 'snapshot' }, { name: 'c', mode: 'off' }], protection: { 'share:a': { level: 'local', partners: ['Tower'] }, 'share:b': { level: 'local', partners: [] } }, partners: [], history: [], containers: {}, targets: [] };
  B.setState(st);
  out.fact = [B.sharesFact()];
  B.setState({ ...st, protection: {} });
  out.fact.push(B.sharesFact());
  out.hint = [B.runHint('backup', false)];
  B.setState({ ...st, partners: [{ id: 'aabbccdd', name: 'Tower', units: ['share:a'] }] });
  out.hint.push(B.runHint('backup', false));
  B.setup.plan = { partners: [{ id: 'aabbccdd', name: 'Tower' }], shares: [{ name: 'a', partner_ok: true, exists: true }], vms: [], apps: [] };
  B.setup.model = { vms: [], apps: [] };
  B.setup.draft = { 'share|a|mode': 'snapshot' };
  out.sum = [B.sumLevel(1)];
  B.setup.draft = { 'share|a|mode': 'snapshot', 'share|a|partner': ['aabbccdd'] };
  out.sum.push(B.sumLevel(1), B.sumLevel(0));
  const run = { run: 'r', started: 5, finished: Date.now() / 1000, result: 'warnings', warnings: 1, kopia: [], warning_items: [{ code: 'partner_left', params: {} }], partner: [{ id: 'aabbccdd', name: 'Tower', left: [{ path: 'docs/Fotos' }] }] };
  const bubble = (left) => { B.setState({ ...st, history: [run], partner_left: left, schedule: null }); return B.bubbleText('').filter((x) => x.startsWith('bubble.left_known')); };
  const other = (items, warnings) => { B.setState({ ...st, history: [{ ...run, warning_items: items.map((code) => ({ code, params: {} })), warnings }], partner_left: null, schedule: null }); return B.bubbleText('').filter((x) => x.startsWith('bubble.left_known')).length; };
  out.other = [other(['nc_datadir_readable'], 1), other(['partner_left', 'nc_datadir_readable'], 2), other(['partner_left'], 2), other([], 1), other(['partner_left', 'partner_left'], 2)];
  out.bubble = [bubble(null), bubble({ known: [], partners: [{ id: 'aabbccdd', name: 'Tower', list: ['docs/Fotos'] }] })];
  console.log(JSON.stringify(out));
})().catch((e) => console.log(JSON.stringify({ error: String(e && e.stack) })));
JS);
    $raw = (string) shell_exec(escapeshellarg($node) . ' ' . escapeshellarg("$tmp/t.js") . ' ' . escapeshellarg(OFFICE_WEB) . ' 2>&1');
    $lines = array_values(array_filter(explode("\n", trim($raw))));
    $o = json_decode((string) end($lines), true);
    if (!is_array($o) || isset($o['error'])) {
        check('tester pages: ran under node', false, $raw);
        hardeningRm($tmp);
        return;
    }
    same('tester pages: the drill names what it doesn\'t check - the partners that have something and this server\'s own disks; with neither, nothing', ['', true, true, false, false],
        [$o['untried'][0], str_contains($o['untried'][1], 'Tower'), str_contains($o['untried'][1], 'USO-1'), str_contains($o['untried'][1], 'Never') || str_contains($o['untried'][1], 'Old'), str_contains($o['untried'][1], 'theirs')]);
    same('tester pages: two states of one run on one disk are told apart, one alone isn\'t; an empty one says so, one not looked into doesn\'t', [true, true, false, true, false],
        [$o['moments'][0] !== $o['moments'][1], str_contains($o['moments'][0], 'tg.kind.share drop'), str_contains($o['moments'][2], 'tg.kind'), str_contains($o['moments'][3], 'rd.m_empty'), str_contains($o['moments'][4], 'rd.m_empty')]);
    same('tester pages: «no Kopia container» only where a disk needs one', [false, false, true], $o['usb']);
    same('tester pages: «Print» looks anew first - never paper from before the last backup (N3)', ['open move', 'fresh', 'open move', 'print'], $o['print']);
    same('tester pages F2: no new look (the messenger busy, away, no answer) - nothing is printed, and it says so with the way', [false, true, true, true],
        [str_contains(json_encode($o['print_old']), '"print"'), str_starts_with(end($o['print_old'][0]), 'dialog move.print_not: move.print_old, move.print_busy'), str_ends_with(end($o['print_old'][1]), 'move.print_away'), str_starts_with(end($o['print_old'][2]), 'dialog move.print_not')], json_encode($o['print_old']));
    same('tester pages W3: «you know the reason already» only when that was the run\'s one warning - not for another one, nor beside another, nor with one that has no code', [0, 0, 0, 0, 1], $o['other']);
    same('tester pages: the reception - a share with a copy at a partner isn\'t «only local»', [true, true, true], [str_starts_with($o['fact'][0], 'fact.shares_partner '), str_contains($o['fact'][0], '"partner":1,"local":1'), str_starts_with($o['fact'][1], 'fact.shares {')]);
    same('tester pages: «Start backup» - «nothing goes offsite» not while partners get their copies', [true, true], [str_starts_with($o['hint'][0], 'mode_hint.backup_local') && !str_contains($o['hint'][0], 'partners'), str_starts_with($o['hint'][1], 'mode_hint.backup_local_partners') && str_contains($o['hint'][1], 'Tower')]);
    same('tester pages: the setup\'s summary - «local only» not while a unit goes to a partner', ['setup.sum_level.1', 'setup.sum_level.1_partner', 'setup.sum_level.0'], $o['sum']);
    same('tester pages: after «I know, thanks» the bubble still says why the last backup had a warning; before it the callout does', [true, []], [str_contains($o['bubble'][0][0] ?? '', 'docs/Fotos'), $o['bubble'][1]]);
    hardeningRm($tmp);
}

/** W5: whose licence it is stands beside the word, wherever Mr. Restori speaks of it */
function testRestoreLicenceWords(): void
{
    foreach (['en' => 'licen[cs]e', 'de' => 'lizenz', 'it' => 'licenza', 'fr' => 'licence', 'es' => 'licencia'] as $lang => $word) {
        $bad = [];
        foreach (langFile(OFFICE_WEB . "/desks/restore/lang/$lang.json") as $k => $v) {
            foreach (is_array($v) ? $v : [$v] as $t) {
                if (preg_match_all("/$word/iu", (string) $t) > preg_match_all("/(unraid[- ])$word|$word(?:schlüssel)? (de |di )?unraid/iu", (string) $t)) {
                    $bad[] = $k;
                }
            }
        }
        same("licence ($lang): always Unraid's, never a bare «licence» somebody could take for the office's", [], $bad);
    }
}
