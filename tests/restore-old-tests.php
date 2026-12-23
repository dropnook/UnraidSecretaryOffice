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
                'server' => ['set' => ['host' => $host, 'kopia' => false, 'place' => 'UnraidSecretaryOffice', 'vm_kopia' => [], 'vm_partner' => [], 'targets' => [], 'shares' => [['name' => 'docs', 'mode' => 'snapshot', 'partner' => true]]]]]);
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
        foreach (['en', 'de', 'it', 'fr', 'es'] as $lang) {
            $r = newServerNode($tmp, ['states' => ['before' => $world, 'after' => $after('NewBox'), 'same' => $after('OldBox'), 'ticked' => $ticked]], $lang);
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
            check('old server page: a server that never was a new one has no such list', !str_contains(implode("\n", $r['states']['before']['move']), 'Still open'));
        }
    } finally {
        $GLOBALS['rs'] = $saved;
        hardeningRm($tmp);
    }
}
