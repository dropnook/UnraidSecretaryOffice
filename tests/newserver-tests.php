<?php
declare(strict_types=1);

/*
 * The server is gone, its backups lie offsite in Kopia, a new server stands there (the tester's findings of 2026-12-08):
 * what Mr. Restori knows of the old one (agent/desks/restore-offsite.php), what his page says and which commands it has
 * ready (tests/newserver.js: the real desk.js with the real words).
 */

/** The old server's settings.ini as its backup place keeps it: apps and VMs with a source of their own, shares offsite, one split */
function newServerSettings(string $more = ''): string
{
    return "[general]\ndumps_share = UnraidSecretaryOffice\nmount_root = /mnt/addons/UnraidSecretaryOffice/snapshots\n"
        . "[kopia]\nenabled = yes\ncontainer = kopia\nidentity = root@kopia\n[flash]\nmode = tar\n"
        . "[share \"UnraidSecretaryOffice\"]\nmode = kopia\nlocations = cache\n[share \"appdata\"]\nmode = snapshot\nlocations = cache\n[share \"domains\"]\nmode = snapshot\n"
        . "[share \"Fotos Ärger\"]\nmode = kopia\nlocations = disk1, disk2\nkopia_ignore = /Privates/\n[share \"nextcloud\"]\nmode = kopia\n[share \"media\"]\nmode = off\n"
        . "[app \"db\"]\nkopia = yes\nfolder = appdata/db\n[app \"half\"]\nkopia = yes\nfolder = nextcloud/half/data\n[app \"off\"]\nkopia = yes\nmode = off\nfolder = appdata/off\n"
        . "[app \"nopack\"]\nkopia = yes\nfolder = appdata/nopack\n[vm \"Win 11\"]\nkopia = yes\nfolder = domains/Win 11\n" . $more;
}

/** A container of a package with its binds (source => destination) */
function newServerApp(string $name, string $image, array $binds): array
{
    return ['id' => $name, 'name' => $name, 'containers' => [['name' => $name, 'image' => $image, 'template' => '',
        'binds' => array_map(fn ($s, $d) => ['source' => $s, 'dest' => $d, 'rw' => true], array_keys($binds), $binds)]]];
}

/** What he knows of Kopia, from the old server's settings and packages: never a guess, never a secret */
function testNewServerOffsite(): void
{
    $tmp = hardeningTmp('newserver');
    @mkdir("$tmp/place/server/shares", 0700, true);
    $ini = "$tmp/place/server/settings.ini";
    file_put_contents($ini, newServerSettings());
    file_put_contents("$tmp/place/server/shares/appdata.cfg", "shareUseCache=\"only\"\nshareCachePool=\"cache\"\n");
    file_put_contents("$tmp/place/server/shares/Fotos Ärger.cfg", "shareUseCache=\"yes\"\nshareCachePool=\"cache\"\n");
    $set = rsOldSettings("$tmp/place");
    same('new server: the old settings are read from the backup place; none there, none', ['root@kopia', [], []],
        [backupSetting($set, 'kopia', 'identity'), rsOldSettings("$tmp/none"), rsOldSettings(null)]);

    // where a folder lies in Kopia
    $ids = ['app|db' => 'db', 'app|half' => 'half', 'app|off' => 'off', 'vm|Win 11' => 'Win_11'];
    $at = fn (string $share, string $rel = '', ?array $s = null): array => array_map(fn ($p) => "{$p['source']} {$p['path']} > {$p['to']}", rsOffsiteParts($share, $rel, $s ?? $set, $ids, ['appdata' => ['docker']]));
    same('new server: an app\'s folder in its own source, inside it <share>/<folder>; a folder below it too', [['.apps/db appdata/db > appdata/db'], ['.apps/db appdata/db/sub > appdata/db/sub']],
        [$at('appdata', 'db'), $at('appdata', 'db/sub')]);
    same('new server: … a VM\'s source is named after its package\'s folder', ['.vms/Win_11 domains/Win 11 > domains/Win 11'], $at('domains', 'Win 11'));
    same('new server: a folder in a share that goes offsite, and the share itself', [['nextcloud files > nextcloud/files'], ['nextcloud  > nextcloud', '.apps/half nextcloud/half/data > nextcloud/half/data']],
        [$at('nextcloud', 'files'), $at('nextcloud')]);
    same('new server: a folder of which one part has a source of its own: the share\'s first, then that part (the share leaves it out)',
        ['nextcloud half > nextcloud/half', '.apps/half nextcloud/half/data > nextcloud/half/data'], $at('nextcloud', 'half'));
    same('new server: no copy offsite: only local, left out by a rule, the share off, the app\'s folders off, an app without a package, a share nobody knows', [[], [], [], [], [], []],
        [$at('appdata', 'other'), $at('Fotos Ärger', 'Privates'), $at('media', 'x'), $at('appdata', 'off'), $at('appdata', 'nopack'), $at('nowhere', 'x')]);
    $off = backupReadSettings($ini);
    $off['kopia']['enabled'] = ['no'];
    same('new server: … Kopia switched off there: nothing at all', [[], [], []], [$at('appdata', 'db', $off), $at('nextcloud', '', $off), $at('domains', 'Win 11', $off)]);

    // Kopia's old container path: from the Kopia app's package, else not known
    $root = '/mnt/addons/UnraidSecretaryOffice/snapshots';
    $kopia = newServerApp('kopia', 'ghcr.io/imagegenius/kopia:latest', ['/mnt/user/appdata/kopia' => '/config', $root => '/uso']);
    same('new server: Kopia\'s old container path from its package; without one, or from another app\'s bind: not known', ['/uso', null, null, null],
        [rsOldKopiaRoot($set, [$kopia]), rsOldKopiaRoot($set, []), rsOldKopiaRoot($set, [newServerApp('files', 'filebrowser', [$root => '/srv'])]),
         rsOldKopiaRoot($set, [newServerApp('kopia', 'imagegenius/kopia', ['/mnt/user/x' => '/uso'])])]);
    same('new server: … the one the old settings name wins over another Kopia', '/real', rsOldKopiaRoot($set, [newServerApp('kopia2', 'x/kopia', [$root => '/other']), newServerApp('kopia', 'x/kopia', [$root => '/real'])]));

    // the new server's Kopia: which shares it may write into
    $bind = fn (string $s, string $d, bool $rw = true): array => ['Type' => 'bind', 'Source' => $s, 'Destination' => $d, 'RW' => $rw];
    $h = ['containers' => ['web' => ['name' => 'web', 'image' => 'nginx', 'running' => true], 'kopia' => ['name' => 'kopia', 'image' => 'ghcr.io/imagegenius/kopia', 'running' => true]],
        'inspect' => ['Mounts' => [$bind('/mnt/user/appdata/kopia', '/config'), $bind('/mnt/user/appdata', '/restore/appdata'), $bind('/mnt/user/Fotos Ärger', '/zurück'), $bind('/mnt/user/media', '/media', false), $bind('/mnt/user', '/all')]]];
    same('new server: Kopia\'s container and the shares it may write into - never a read-only path, a folder in a share or /mnt/user as a whole',
        ['container' => 'kopia', 'running' => true, 'maps' => ['appdata' => '/restore/appdata', 'Fotos Ärger' => '/zurück']], rsOffsiteContainer($h));
    same('new server: … no Kopia yet; Docker didn\'t answer', [['container' => null, 'running' => false, 'maps' => []], null], [rsOffsiteContainer(['containers' => []]), rsOffsiteContainer(['containers' => null])]);

    // all of it, as the page gets it
    $ctx = ['fs' => ['cache' => 'zfs'], 'shares_ini' => ['appdata' => [], 'isos' => []]];
    $place = ['base' => "$tmp/place"];
    $pk = ['apps' => [$kopia], 'vms' => []];
    $o = rsOffsite([], [], ['root' => null], $place, $pk, [], $ctx, $h);
    same('new server: from the packages - who and where, the place as it was set, never «last copy» (that isn\'t in them)',
        ['packages', true, 'root@kopia', '/uso', null, 'kopia', 'tar', ['share' => 'UnraidSecretaryOffice', 'dir' => 'backup', 'how' => 'ok', 'last' => null, 'split' => false, 'parts' => []]],
        [$o['from'], $o['enabled'], $o['client'], $o['root'], $o['repo'], $o['container'], $o['flash'], $o['place']]);
    same('new server: … the old shares with their storage, also one with an umlaut; without a cfg it isn\'t known, never «array»',
        ['appdata' => ['cache', null], 'Fotos Ärger' => ['cache', 'array'], 'nextcloud' => [null, null]],
        array_intersect_key(array_combine(array_column($o['shares'], 'name'), array_map(fn ($x) => [$x['primary'], $x['secondary']], $o['shares'])), ['appdata' => 1, 'Fotos Ärger' => 1, 'nextcloud' => 1]));
    $none = rsOffsite([], [], ['root' => null], ['base' => null], null, [], $ctx, ['containers' => []]);
    same('new server: nothing is known - nothing is claimed', [null, false, null, null, null, [], null], [$none['from'], $none['enabled'], $none['client'], $none['root'], $none['place']['how'], $none['shares'], $none['flash']]);
    // the place in another share, only local, never copied, Kopia off
    $how = function (string $ini, array $last = [], bool $here = true) use ($tmp, $ctx): array {
        file_put_contents("$tmp/x.ini", $ini);
        $p = rsOffsite(backupReadSettings("$tmp/x.ini"), [], ['root' => '/uso', 'repo' => ['connected' => true, 'type' => 's3']], ['base' => null], null, $last, $ctx, ['cfgs' => "$tmp/none"])['place'];
        return [$p['share'], $p['dir'], $p['how'], $p['last']];
    };
    $ini = newServerSettings();
    same('old server: the place offsite with a copy, set but never copied, only local, Kopia off, in another share',
        [['UnraidSecretaryOffice', 'backup', 'ok', 77], ['UnraidSecretaryOffice', 'backup', 'never', null], ['UnraidSecretaryOffice', 'backup', 'local', null], ['UnraidSecretaryOffice', 'backup', 'off', 77], ['nextcloud', 'unraid-backup', 'ok', 5]],
        [$how($ini, ['UnraidSecretaryOffice' => 77]), $how($ini), $how(str_replace("[share \"UnraidSecretaryOffice\"]\nmode = kopia", "[share \"UnraidSecretaryOffice\"]\nmode = snapshot", $ini)),
         $how(str_replace('enabled = yes', 'enabled = no', $ini), ['UnraidSecretaryOffice' => 77]), $how(str_replace('dumps_share = UnraidSecretaryOffice', 'dumps_share = nextcloud', $ini), ['nextcloud' => 5])]);

    // the repository without its secrets
    file_put_contents("$tmp/repository.config", json_encode(['storage' => ['type' => 's3', 'config' => ['bucket' => 'b', 'endpoint' => 's3.example.com', 'prefix' => 'p/', 'accessKeyID' => 'AKSECRET1', 'secretAccessKey' => 'SKSECRET2', 'sessionToken' => 'TSECRET3']],
        'username' => 'root', 'hostname' => 'kopia', 'password' => 'PSECRET4']));
    $facts = kopiaRepoFacts("$tmp/repository.config");
    same('old server: the repository\'s storage, for the printed page', ['connected' => true, 'type' => 's3', 'bucket' => 'b', 'endpoint' => 's3.example.com', 'prefix' => 'p/', 'client' => 'root@kopia'], $facts);
    check('old server: … never a password or key', !str_contains((string) json_encode($facts), 'SECRET'));

    // beside each folder, app and share
    $f = fn (string $path, bool $whole = false): array => ['path' => "/mnt/user/$path", 'share' => explode('/', $path)[0], 'whole' => $whole];
    $state = ['apps' => [['name' => 'db', 'containers' => [['image' => 'mariadb']], 'folders' => [$f('appdata/db')], 'shares' => []],
                         ['name' => 'kopia', 'containers' => [['image' => 'x/kopia']], 'folders' => [$f('appdata/kopia'), $f('tools/kopia')], 'shares' => []],
                         ['name' => 'nc', 'containers' => [['image' => 'nextcloud']], 'folders' => [], 'shares' => [$f('nextcloud', true), $f('appdata', true)]]],
              'vms' => [['name' => 'Win 11', 'folders' => [$f('domains/Win 11')]]],
              'shares_back' => [['name' => 'appdata', 'path' => '/mnt/user/appdata'], ['name' => 'nextcloud', 'path' => '/mnt/user/nextcloud'], ['name' => 'tools', 'path' => '/mnt/user/tools'], ['name' => 'media', 'path' => '/mnt/user/media']]];
    $all = backupReadSettings("$tmp/place/server/settings.ini");
    $all['share|appdata']['mode'] = $all['share|tools']['mode'] = ['kopia'];
    $m = rsOffsiteMark($state, $all, ['apps' => [['id' => 'db', 'name' => 'db'], ['id' => 'half', 'name' => 'half']], 'vms' => [['id' => 'Win_11', 'name' => 'Win 11']]], ['appdata' => ['docker']]);
    same('new server: an app\'s folder and a VM\'s each with its source', [['.apps/db'], ['.vms/Win_11']], [array_column($m['apps'][0]['folders'][0]['offsite'], 'source'), array_column($m['vms'][0]['folders'][0]['offsite'], 'source')]);
    same('new server: Kopia\'s own folders: never a command, also when their share went offsite', [true, [], []], [$m['apps'][1]['offsite_kopia'], $m['apps'][1]['folders'][0]['offsite'], $m['apps'][1]['folders'][1]['offsite']]);
    same('new server: a share as a whole - never appdata nor one Kopia keeps a folder in', [['nextcloud', '.apps/half'], [], ['appdata' => false, 'nextcloud' => true, 'tools' => false, 'media' => true]],
        [array_column($m['apps'][2]['shares'][0]['offsite'], 'source'), $m['apps'][2]['shares'][1]['offsite'], array_column($m['shares_back'], 'offsite_whole', 'name')]);
    same('new server: … a share\'s row has only the share\'s own source (an app\'s comes back in its row)', [['nextcloud'], []], [array_column($m['shares_back'][1]['offsite'], 'source'), $m['shares_back'][3]['offsite']]);
    exec('rm -rf ' . escapeshellarg($tmp));
}

/** The page under node: its states, the language; null and a failed check when it didn't run */
function newServerNode(string $tmp, array $cases, string $lang = 'en'): ?array
{
    $node = trim((string) shell_exec('command -v node 2>/dev/null')) ?: (is_executable('/usr/local/bin/node') ? '/usr/local/bin/node' : '');
    if ($node === '') {
        check('new server page: node is missing here - skipped', true);
        return null;
    }
    file_put_contents("$tmp/cases.json", jsonEncode($cases));
    $raw = (string) shell_exec(escapeshellarg($node) . ' ' . escapeshellarg(__DIR__ . '/newserver.js') . ' ' . escapeshellarg(OFFICE_WEB) . ' ' . escapeshellarg("$tmp/cases.json") . " $lang 2>&1");
    $r = json_decode($raw, true);
    check("new server page ($lang): ran under node", is_array($r) && !isset($r['error']), $raw);
    return is_array($r) && !isset($r['error']) ? $r : null;
}

/** His state on a fresh server (nothing known), and changes to it */
function newServerState(array $more = []): array
{
    return array_replace(['time' => 1, 'host' => 'NewBox', 'engine' => ['found' => true, 'settings' => false, 'kopia' => false, 'mount_root' => '/mnt/addons/UnraidSecretaryOffice/snapshots'], 'place' => ['share' => '', 'base' => null, 'asleep' => false, 'found' => false, 'from' => 'office_share'],
        'kopia' => ['enabled' => false, 'container' => null, 'running' => false, 'root' => null, 'restore' => null], 'shares' => [], 'shares_back' => [], 'apps' => [], 'vms' => [], 'restores' => [], 'kept' => [], 'partners' => [],
        'server' => null, 'flash' => null, 'flash_backup' => ['mode' => 'off', 'boot' => null], 'run_time' => null, 'vm_service' => true, 'compose_root' => '/boot/config/plugins/compose.manager/projects',
        'offsite' => ['from' => null, 'enabled' => false, 'client' => null, 'root' => null, 'repo' => null, 'container' => null, 'running' => false, 'maps' => [],
            'place' => ['share' => 'UnraidSecretaryOffice', 'dir' => 'backup', 'how' => null, 'last' => null, 'split' => false, 'parts' => []], 'shares' => [], 'flash' => null]], $more);
}

/** The ready commands: one word per name for a real shell, whatever is in it - and none ever overwrites or deletes */
function testNewServerCommands(): void
{
    $tmp = hardeningTmp('newcmd');
    $odd = ['Fotos Ärger', "it's mine", 'a "b" c', '$HOME `id` $(id)', 'x; rm -rf ~', 'back\\slash', '-dash', '*?[a]', '<user@host>'];
    $cmds = array_map(fn ($n) => ['client' => 'root@kopia', 'root' => '/uso', 'path' => "$n/sub $n", 'to' => "$n/sub $n"], $odd);
    $bad = [['client' => 'root@kopia', 'root' => '/uso', 'path' => "a\nb", 'to' => 'a/b'], ['client' => 'root@kopia', 'root' => '/uso', 'path' => 'a/../b', 'to' => 'a/b'], ['client' => 'root@kopia', 'root' => '/uso', 'path' => 'a', 'to' => 'a/..']];
    $more = [['client' => null, 'root' => null, 'path' => 'UnraidSecretaryOffice/backup', 'to' => 'UnraidSecretaryOffice/backup'],
             ['client' => 'root@kopia', 'root' => '/uso', 'path' => '.vms/w/domains/w', 'to' => 'domains/w', 'sparse' => true, 'container' => 'my-kopia', 'maps' => ['domains' => '/mein Pfad']]];
    $r = newServerNode($tmp, ['commands' => [...$cmds, ...$bad, ...$more]]);
    if ($r === null) {
        return;
    }
    // a real shell hands each command to a «docker» that writes down its words
    @mkdir("$tmp/bin");
    file_put_contents("$tmp/bin/docker", "#!/bin/sh\nfor a in \"\$@\"; do printf '%s\\0' \"\$a\"; done > " . escapeshellarg("$tmp/words") . "\n");
    chmod("$tmp/bin/docker", 0755);
    $words = function (string $cmd) use ($tmp): array {
        @unlink("$tmp/words");
        file_put_contents("$tmp/c.sh", "PATH=" . escapeshellarg("$tmp/bin") . ":/usr/bin:/bin\n$cmd\n");
        exec('/bin/bash ' . escapeshellarg("$tmp/c.sh") . ' 2>&1');
        return explode("\0", rtrim((string) @file_get_contents("$tmp/words"), "\0"));
    };
    $flags = ['--mode=local', '--no-overwrite-directories', '--no-overwrite-files', '--no-overwrite-symlinks'];
    foreach ($odd as $i => $n) {
        same("command: «{$n}» reaches Kopia as it is, source and target one word each", ['exec', 'kopia', 'kopia', 'snapshot', 'restore', ...$flags, "root@kopia:/uso/$n/sub $n", "/restore/$n/sub $n"], $words((string) $r['commands'][$i]));
    }
    same('command: a name with a line break or a way out of the folder: no command', [null, null, null], array_slice($r['commands'], count($odd), 3));
    $place = $words((string) $r['commands'][count($odd) + 3]);
    same('command: nothing known - placeholders, still one word each (a shell would take < for a file)', ['<user@host>:<container path>/UnraidSecretaryOffice/backup', '/restore/UnraidSecretaryOffice/backup'], array_slice($place, -2));
    same('command: a VM\'s disks stay small; the container\'s name and the path it really has', ['exec', 'my-kopia', 'kopia', 'snapshot', 'restore', ...$flags, '--write-sparse-files', 'root@kopia:/uso/.vms/w/domains/w', '/mein Pfad/w'],
        $words((string) $r['commands'][count($odd) + 4]));
    exec('rm -rf ' . escapeshellarg($tmp));
}

/** «Onto a new server»: fresh, with the old one's place back, printed on the old one - in five languages, nothing false in any */
function testNewServerPage(): void
{
    $tmp = hardeningTmp('newpage');
    $keptShare = fn (string $n, ?string $prot = 'local'): array => ['name' => $n, 'path' => "/mnt/user/$n", 'exists' => true, 'protection' => $prot, 'protection_note' => null, 'at_partner' => [], 'places' => [], 'snaps' => 0];
    $old = newServerState(['host' => 'Tower', 'engine' => ['found' => true, 'settings' => true, 'kopia' => true], 'place' => ['share' => 'UnraidSecretaryOffice', 'base' => '/mnt/user/UnraidSecretaryOffice/backup', 'asleep' => false, 'found' => true, 'from' => 'settings'],
        'shares' => [['name' => 'appdata', 'mode' => 'snapshot'], ['name' => 'Filme', 'mode' => 'off'], ['name' => 'UnraidSecretaryOffice', 'mode' => 'kopia']], 'shares_back' => [$keptShare('appdata'), $keptShare('Filme', 'none')],
        'offsite' => ['from' => 'here', 'enabled' => true, 'client' => 'root@tower', 'root' => '/data', 'repo' => ['connected' => true, 'type' => 's3', 'bucket' => 'mybucket', 'endpoint' => 's3.example.com'], 'container' => null, 'running' => false, 'maps' => [],
            'place' => ['share' => 'UnraidSecretaryOffice', 'dir' => 'backup', 'how' => 'ok', 'last' => 77, 'split' => false, 'parts' => []], 'shares' => [['name' => 'appdata', 'primary' => 'cache', 'secondary' => null], ['name' => 'Filme', 'primary' => 'cache', 'secondary' => 'array']], 'flash' => 'tar']]);
    $how = fn (string $x, ?int $last = null): array => array_replace_recursive($old, ['offsite' => ['place' => ['how' => $x, 'last' => $last]]]);
    $how0 = function (string $x) use ($how): array { $s = $how($x); $s['offsite']['place']['last'] = null; return $s; };
    $split = array_replace_recursive($old, ['offsite' => ['place' => ['split' => true, 'parts' => ['cache', 'disk1']]]]);
    $at = ['id' => 'p', 'name' => 'Vault', 'kind' => 'pair', 'units' => [['unit' => 'place', 'snaps' => [['name' => 's', 'creation' => 1]]]]];
    $cases = ['fresh' => newServerState(), 'old' => $old, 'local' => $how0('local'), 'local_partner' => ['partners' => [$at]] + $how0('local'), 'never' => $how0('never'), 'off' => $how0('off'), 'off_kept' => $how('off', 77), 'split' => $split];
    foreach (['en', 'de', 'it', 'fr', 'es'] as $lang) {
        $r = newServerNode($tmp, ['states' => $cases], $lang);
        if ($r === null) {
            return;
        }
        same("new server page ($lang): every word is there", [], $r['missing']);
        $all = array_merge(...array_map(fn ($s) => $s['move'], array_values($r['states'])));
        same("new server page ($lang): no placeholder of ours is left on it", [], array_values(array_unique(preg_grep('/\{\w+\}|\bundefined\b|\bnull\b|\bNaN\b/', $all))));
        $cmds = fn (string $s): array => array_values(preg_grep('/^\$ docker exec .* snapshot restore /', $r['states'][$s]['move']));
        same("new server page ($lang): the old server has its own values in the command", ["\$ docker exec kopia kopia snapshot restore --mode=local --no-overwrite-directories --no-overwrite-files --no-overwrite-symlinks 'root@tower:/data/UnraidSecretaryOffice/backup' '/restore/UnraidSecretaryOffice/backup'"], $cmds('old'));
        check("new server page ($lang): no command on it deletes, and each fetch has the flags that keep what is there", !preg_grep('/^\$.*(\brm\b|--delete|--overwrite|--skip-existing)/', $all)
            && !array_filter(preg_grep('/^\$.*snapshot restore/', $all), fn ($l) => substr_count($l, '--no-overwrite-') !== 3));
        if ($lang !== 'en') {
            continue;
        }
        $en = $r['states'];
        $has = fn (string $s, string $text): bool => (bool) array_filter($en[$s]['move'], fn ($l) => str_contains($l, $text));
        check('new server page: fresh — it says it knows nothing yet, with placeholders, and neither «everything has a copy» nor «empty»', $has('fresh', "I don't know anything about the old server") && str_contains($cmds('fresh')[0] ?? '', "'<user@host>:<container path>/")
            && !$has('fresh', 'has a copy outside') && !$has('fresh', 'they are empty') && $has('fresh', "What doesn't come back I'll see"));
        check('new server page: one share per line (finding s), with its old storage', in_array('- Filme (before: primary storage cache, secondary storage array)', $en['old']['move'], true));
        check('new server page: the place only local: the guide isn\'t shown as if it helped; a partner keeps it: that way, no alarm', $cmds('local') === [] && $has('local', "doesn't go offsite. If this server is gone") && $cmds('local_partner') === []
            && $has('local_partner', 'From a partner office (Vault)') && !$has('local_partner', 'If this server is gone, so are'));
        check('new server page: set but no copy yet — said', $has('never', 'there is no copy yet') && count($cmds('never')) === 1);
        check('new server page: offsite off: no new copies — with an old copy the way stays, without one it goes', $has('off', 'No new copies are made') && $cmds('off') === [] && count($cmds('off_kept')) === 1);
        check('new server page: the place split over pools: said beside the command', $has('split', 'was on several pools or disks (cache, disk1)') && !$has('old', 'was on several pools or disks'));
        $pos = fn (string $text): int => (int) array_key_first(array_filter($en['old']['move'], fn ($l) => str_contains($l, $text)));
        check('new server page: the order - shares, the place, the office, the data, only then the backup', $pos('2. Docker') < $pos('e) Fetch') && $pos('e) Fetch') < $pos('4. Install the office') && $pos('4. Install the office') < $pos('5. Bring') && $pos('5. Bring') < $pos('6. Only now'));
        check('new server page: what goes wrong is folded, the straight way isn\'t', (bool) preg_grep('/^> .*non-empty directory/', $en['old']['move']) && !preg_grep('/^> .*Connect To Repository/', $en['old']['move']));
    }
    // on paper: every fold of a guide open, no command cut off
    $core = (string) file_get_contents(OFFICE_WEB . '/assets/core.js');
    $css = (string) file_get_contents(OFFICE_WEB . '/assets/office.css');
    check('new server page: printed, its folds open and its commands wrap (pre.code scrolls at 60vh on the screen)', str_contains($core, "addEventListener('beforeprint'") && str_contains($core, 'details[data-print-open]') && str_contains($core, "d.dataset.printOpen = '1'")
        && preg_match('/@media print\{[^@]*pre\.code\{max-height:none; overflow:visible; white-space:pre-wrap; overflow-wrap:anywhere/', $css) === 1);
    exec('rm -rf ' . escapeshellarg($tmp));
}
