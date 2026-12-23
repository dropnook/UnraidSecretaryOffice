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

/** N5: the list outlives this server's own set-up and first run, a ticket that ended before it, and goes line by line */
function testRestoreOldList(): void
{
    $saved = $GLOBALS['rs'] ?? [];
    $tmp = hardeningTmp('restore-old');
    @mkdir("$tmp/data", 0700, true);
    $GLOBALS['rs'] = ['data' => "$tmp/data", 'state' => null];
    try {
        $world = restoreOldWorld();
        same('old server: nothing kept, nothing said', [null, null], [rsoState(true), rsoState(false)]);
        rsoKeep(['offsite' => ['from' => 'here'], 'engine' => ['settings' => true]] + $world);
        check('old server: a server that is set up keeps nothing of its own as «the old one\'s»', !is_file("$tmp/data/old-server.json"));
        rsoKeep($world);
        $kept = rsoRead();
        same('old server: kept from his look while nothing is set up here - root only; before the set-up the page has it all itself', ['OldBox', 1766460000, [], '600', null],
            [$kept['host'] ?? null, $kept['run_time'] ?? null, $kept['done'] ?? null, decoct((int) @fileperms("$tmp/data/old-server.json") & 0777), rsoState(false)]);
        check('old server: … never more than the list asks for (no path of a package, no moment\'s size)', !str_contains(jsonEncode($kept), '/b/apps') && !str_contains(jsonEncode($kept), 'referenced'));
        // paired anew just before the set-up: the ticket is over, what it had answered still holds
        $ended = $world;
        $ended['partners'][0] = ['ended' => true, 'units' => [], 'living' => 'ffff0000'] + $ended['partners'][0];
        rsoKeep($ended);
        same('old server: a ticket that ended before the set-up - its answer stays', 5, count(rsoRead()['view']['partners'][0]['units'] ?? []));
        $was = (string) file_get_contents("$tmp/data/old-server.json");
        clearstatcache();
        $ino = fileinode("$tmp/data/old-server.json");
        rsoKeep($ended);
        clearstatcache();
        same('old server: nothing changed, nothing written', [$was, $ino], [(string) file_get_contents("$tmp/data/old-server.json"), fileinode("$tmp/data/old-server.json")]);

        // set up here, the first run over: the place holds this server's own settings now, under the same or another name
        $row = fn (string $n, string $s): array => ['name' => $n, 'path' => "/mnt/user/$n", 'state' => $s, 'exists' => $s !== 'missing', 'mode' => 'snapshot', 'protection' => 'local', 'protection_note' => null, 'asleep' => false, 'places' => [], 'snaps' => 0, 'newest' => null, 'oldest' => null, 'kopia' => null, 'at_partner' => [], 'pulled' => 0, 'fill' => null, 'whole_of' => [], 'folders_of' => [], 'vms' => [], 'old' => null];
        $after = function (string $host) use ($row): array {
            $s = newServerState(['engine' => ['found' => true, 'settings' => true, 'kopia' => false, 'mount_root' => '/m'], 'host' => $host, 'run_time' => 1766480000, 'shares' => [['name' => 'docs', 'mode' => 'snapshot', 'last' => null], ['name' => 'media', 'mode' => 'snapshot', 'last' => null]],
                'shares_back' => [$row('archiv', 'missing'), $row('docs', 'data'), $row('media', 'data')], 'place' => ['share' => 'UnraidSecretaryOffice', 'base' => '/p', 'asleep' => false, 'found' => true, 'from' => 'settings', 'snaps' => 0], 'targets' => ['rows' => [], 'found' => [], 'unknown' => 0, 'kopia' => null],
                'server' => ['set' => ['host' => $host, 'kopia' => false, 'place' => 'UnraidSecretaryOffice', 'vm_kopia' => [], 'vm_partner' => [], 'targets' => [], 'shares' => [['name' => 'docs', 'mode' => 'snapshot', 'partner' => true], ['name' => 'fresh', 'mode' => 'snapshot', 'partner' => false]]]]]);
            $s['offsite']['from'] = 'here';
            return ['old_server' => rsoState(true)] + $s;
        };
        $GLOBALS['rs']['state'] = $after('NewBox');
        $r = rsoDone(['ids' => ['share:media', 'inside:docs/Fotos'], 'on' => true]);
        same('old server: two lines ticked off, kept and in his state at once', [true, ['share:media', 'inside:docs/Fotos'], ['share:media', 'inside:docs/Fotos']], [$r['ok'], $r['state']['old_server']['done'], rsoRead()['done']]);
        $ticked = $after('NewBox');
        rsoDone(['ids' => ['share:media'], 'on' => false]);
        same('old server: … and one of them open again', ['inside:docs/Fotos'], rsoRead()['done']);
        foreach ([['ids' => ['share:nowhere'], 'on' => true], ['ids' => ['vm:Jellyfin'], 'on' => true], ['ids' => ['inside:nowhere/x'], 'on' => true], ['ids' => ["share:media\n"], 'on' => true], ['ids' => ['media'], 'on' => true], ['ids' => ['share:media'], 'on' => 'yes'], ['ids' => [], 'on' => true]] as $bad) {
            $why = null;
            try {
                rsoDone($bad);
            } catch (Problem $e) {
                $why = $e->key;
            }
            check('old server: refused - a name it never had, or no proper request: ' . jsonEncode($bad), in_array($why, ['unknown_target', 'bad_request', 'no_selection'], true), (string) $why);
        }
        // «second time»: the same name, another backup of it - a server replaced twice mostly keeps its name
        $again = $world;
        $again['run_time'] = 1766470000;
        rsoKeep($again);
        same('old server: another backup of a server of the same name - its list starts with no tick', [], rsoRead()['done']);
        rsoKeep(['server' => ['set' => ['host' => 'Third'] + $world['server']['set']]] + $world);
        same('old server: another old server: its own list, nothing of the one before', ['Third', []], [rsoRead()['host'], rsoRead()['done']]);
        file_put_contents("$tmp/data/old-server.json", '{"v":1,"view":{"server":{}}}');
        same('old server: a file not in its shape: none', [null, null], [rsoRead(), rsoState(true)]);

        // the page
        @unlink("$tmp/data/old-server.json");
        rsoKeep($world);
        rsoKeep($ended);
        $living = ['partners' => $world['partners']] + $after('OldBox');         // the ticket still open, the new server has the old one's name
        // the office installed anew on the very same server: every share is there, with what was in it
        $full = $after('OldBox');
        $full['shares_back'] = array_map(fn ($n) => $row($n, 'data'), ['archiv', 'domains', 'media']);
        $full['old_server']['view']['vms'] = [];
        unset($full['old_server']['view']['server']['set']['shares'][2]['ds_in']);
        foreach (['en', 'de', 'it', 'fr', 'es'] as $lang) {
            $r = newServerNode($tmp, ['states' => ['full' => $full, 'before' => $world, 'after' => $after('NewBox'), 'same' => $after('OldBox'), 'ticked' => $ticked, 'living' => $living]], $lang);
            if ($r === null) {
                return;
            }
            same("old server page ($lang): every word is there", [], $r['missing']);
            if ($lang !== 'en') {
                continue;
            }
            $ids = fn (string $c, string $k = 'rows'): array => array_column($r['states'][$c]['old'][$k] ?? [], 'id');
            $all = ['share:archiv', 'share:media', 'share:domains', 'inside:docs/Fotos', 'vm:Half'];
            same('old server page: before the set-up the steps have it; after it and the first run the very same things are still named, also when the new server has the old one\'s name', [null, $all, $all],
                [$r['states']['before']['old'], $ids('after'), $ids('same')]);
            $facts = $r['states']['before']['facts'];
            same('old server page: … as steps 3 and 7 said before', [['archiv', 'media'], ['domains'], ['docs/Fotos'], ['Half']], [$facts['lostShares'], array_column($facts['partShares'], 'name'), $facts['inside'], $facts['lostVms']]);
            $m = implode("\n", $r['states']['after']['move']);
            check('old server page: named in words, above the steps, with the one that has something in it here', str_contains($m, 'Still open from the old server OldBox') && str_contains($m, 'archiv: no copy outside OldBox') && str_contains($m, 'domains: only this had a copy: Half')
                && str_contains($m, 'docs/Fotos: was a ZFS dataset of its own') && str_contains($m, 'VM Half: no complete copy') && substr_count($m, 'not empty here') === 1 && strpos($m, 'Still open from') < strpos($m, '1. Unraid'), $m);
            check('old server page: his overview says that something is open; the list is never there twice', str_contains(implode("\n", $r['states']['after']['notices']), '5 points of the old server OldBox are still open') && substr_count($m, 'archiv: no copy outside OldBox') === 1, $m);
            same('old server page: ticked off - no longer open, folded away', [['share:archiv', 'share:domains', 'vm:Half'], true], [$ids('ticked', 'open'), str_contains(implode("\n", $r['states']['ticked']['move']), '> media: no copy outside OldBox')]);
            same('old server page: a ticket still open and the old name - this server\'s own new share is never said to be missing at the partner', [$all, false], [$ids('living'), str_contains(implode("\n", $r['states']['living']['move']), 'fresh: no copy outside OldBox')]);
            same('old server page: every share of it has something in it here - no alarm in the overview, the list still stands', [false, true, ['share:archiv', 'share:domains', 'share:media']],
                [str_contains(implode("\n", $r['states']['full']['notices']), 'OldBox'), str_contains(implode("\n", $r['states']['full']['move']), 'Still open from the old server OldBox'), $ids('full')]);
            check('old server page: a server that never was a new one has no such list', !str_contains(implode("\n", $r['states']['before']['move']), 'Still open'));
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
        foreach (['immich/library', 'jellyfin/config', 'leer', '.UnraidSecretaryOffice-restore-20261223-085301', 'old.aside-20261223-085301', 'half/data'] as $d) {
            @mkdir("$mnt/$d", 0755, true);
        }
        foreach (['immich/library/a', 'jellyfin/config/b', '.UnraidSecretaryOffice-restore-20261223-085301/c', 'old.aside-20261223-085301/c', 'half/data/d', 'loose.txt'] as $x) {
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
        same('no app: immich lies in the fetched appdata and belongs to no app; what is here already is said; never an empty place, a link, a file or his own leftovers', $want, $of($row));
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
        @unlink("$tmp/data/$kid/journal.json");

        $world = restoreOldWorld();
        $world['restores'] = [['no_app' => $want, 'finished' => 7] + $row, ['id' => '20261222-085301-aa00', 'no_app' => [['name' => 'immich', 'here' => false]]] + $row];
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
let next = null, timers = [];
globalThis.setTimeout = (f, ms) => { timers.push([f, ms]); return timers.length; };
globalThis.clearTimeout = () => {};
globalThis.window = { print: () => calls.push('print') };
globalThis.Office = { scope: () => T, t: T, el: mk, store: () => null, storeJson: () => null, desk: () => {}, places: () => {}, placesFrom: () => {}, placesTook: () => {}, has: () => false, selbar: () => {}, locale: 'en', agent: { running: true }, desks: new Map(),
  place: (a, n) => n, namesSome: (l) => l.join(', '), keepInPlace: (r, f) => f(), sectionHead: (t, s, ...x) => { const h = mk('div'); h.append(t, ...x.filter((e) => e && e.tag)); return h; }, kopiaBack: { need: () => null, parts: () => [] }, safeHref: (h) => h, backupChip: () => null, toast: () => {}, stat: (o) => ({ o, dataset: {} }),
  sections: () => ({ el: {}, body: { querySelector: () => null, querySelectorAll: () => [] }, active: () => '', places: () => [], mount: () => false, render() {}, clear() {}, pick: (s) => calls.push('open ' + s), note: () => ({ tile: '' }) }),
  loadState: async (id, o, took) => { calls.push(o.stored ? 'kept' : o.fresh ? 'fresh' : 'look'); took({ ok: true, state: next }); return { ok: true }; },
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
  const b = find(R.moveSection(), 'move.print');
  calls.length = 0; timers = [];
  await (b && b.onclick ? b.onclick({}) : null);
  timers.forEach(([f]) => f());
  out.print = calls.slice();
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
    same('tester pages: the reception - a share with a copy at a partner isn\'t «only local»', [true, true, true], [str_starts_with($o['fact'][0], 'fact.shares_partner '), str_contains($o['fact'][0], '"partner":1,"local":1'), str_starts_with($o['fact'][1], 'fact.shares {')]);
    same('tester pages: «Start backup» - «nothing goes offsite» not while partners get their copies', [true, true], [str_starts_with($o['hint'][0], 'mode_hint.backup_local') && !str_contains($o['hint'][0], 'partners'), str_starts_with($o['hint'][1], 'mode_hint.backup_local_partners') && str_contains($o['hint'][1], 'Tower')]);
    same('tester pages: the setup\'s summary - «local only» not while a unit goes to a partner', ['setup.sum_level.1', 'setup.sum_level.1_partner', 'setup.sum_level.0'], $o['sum']);
    same('tester pages: after «I know, thanks» the bubble still says why the last backup had a warning; before it the callout does', [true, []], [str_contains($o['bubble'][0][0] ?? '', 'docs/Fotos'), $o['bubble'][1]]);
    hardeningRm($tmp);
}
