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
        ['container' => 'kopia', 'running' => true, 'maps' => ['appdata' => '/restore/appdata', 'Fotos Ärger' => '/zurück'], 'whole' => '/all'], rsOffsiteContainer($h));
    same('new server: … no Kopia yet; Docker didn\'t answer', [['container' => null, 'running' => false, 'maps' => [], 'whole' => null], null], [rsOffsiteContainer(['containers' => []]), rsOffsiteContainer(['containers' => null])]);
    // the tester of 1.99.8 (reproduced on Tower, 7.4.0): /mnt/user as a whole - an exclusive share is only a link there, Kopia
    // stops with «mkdir …: file exists»; the shares Unraid lists as exclusive are named; read-only /mnt/user is no «whole»
    $lk = rsOffsite([], [], ['root' => null], ['base' => null], null, [], ['shares_ini' => ['appdata' => ['exclusive' => 'yes'], 'media' => ['exclusive' => 'no'], 'Fotos Ärger' => [], "bad\nname" => ['exclusive' => 'yes']]] + ['fs' => []], $h);
    $ro = $h;
    $ro['inspect']['Mounts'] = [$bind('/mnt/user/', '/all', false)];
    same('new server: Kopia with /mnt/user as a whole - its path and the exclusive shares; read-only - none', [['/all', ['appdata']], null], [[$lk['whole'], $lk['linked']], array_key_exists('whole', $c = rsOffsiteContainer($ro) ?? []) ? $c['whole'] : 'missing']);
    // review 3, F7: /mnt as a whole holds it too (below `user`), unless it is mapped at /mnt itself (the links work there) or read-only;
    // a mapping of /mnt/user itself wins, whichever comes first
    $wh = function (array ...$m) use ($h): mixed { $h['inspect']['Mounts'] = $m; return rsOffsiteContainer($h)['whole'] ?? null; };
    same('new server: Kopia with /mnt as a whole - the same with its `user`; at /mnt itself or read-only - none; /mnt/user of its own wins', ['/all/user', '/all/user', null, null, '/u', '/u'],
        [$wh($bind('/mnt', '/all')), $wh($bind('/mnt/', '/all/')), $wh($bind('/mnt', '/mnt')), $wh($bind('/mnt', '/all', false)), $wh($bind('/mnt', '/all'), $bind('/mnt/user', '/u')), $wh($bind('/mnt/user', '/u'), $bind('/mnt', '/all'))]);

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
    file_put_contents("$tmp/here.ini", newServerSettings());
    @mkdir("$tmp/cfgs");
    file_put_contents("$tmp/cfgs/appdata.cfg", "shareUseCache=\"only\"\nshareCachePool=\"cache\"\n");
    $ini = ['appdata' => ['useCache' => 'no'], 'loose' => ['useCache' => 'no', 'cachePool' => ''], 'moved' => ['useCache' => 'yes', 'cachePool' => 'cache', 'cachePool2' => ''], 'odd' => []];
    $mine = rsOffsite(backupReadSettings("$tmp/here.ini"), [], ['root' => '/uso'], ['base' => null], null, [], ['shares_ini' => $ini] + $ctx, ['cfgs' => "$tmp/cfgs"])['shares'];
    same('new server: this server\'s shares - by their cfg; one without (a folder never saved as a share) as Unraid lists it; neither: not known', ['appdata' => ['cache', null], 'loose' => ['array', null], 'moved' => ['cache', 'array'], 'odd' => [null, null]],
        array_intersect_key(array_combine(array_column($mine, 'name'), array_map(fn ($x) => [$x['primary'], $x['secondary']], $mine)), $ini));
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
    file_put_contents("$tmp/repository.config", json_encode(['storage' => ['type' => 's3', 'config' => ['bucket' => 'b', 'endpoint' => '10.0.0.5:9000', 'doNotUseTLS' => true]]]));
    $plain = kopiaRepoFacts("$tmp/repository.config");
    file_put_contents("$tmp/repository.config", json_encode(['storage' => ['type' => 's3', 'config' => ['bucket' => 'b', 'doNotUseTLS' => 'yes']]]));
    same('old server: plain HTTP to the storage is said; only Kopia\'s own true counts', [true, null], [$plain['http'] ?? null, kopiaRepoFacts("$tmp/repository.config")['http'] ?? null]);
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
    return array_replace(['time' => 1, 'host' => 'NewBox', 'engine' => ['found' => true, 'settings' => false, 'kopia' => false, 'mount_root' => '/mnt/addons/UnraidSecretaryOffice/snapshots'], 'place' => ['share' => '', 'base' => null, 'asleep' => false, 'found' => false, 'from' => 'settings'], 'unseen' => [], 'docker' => 'up',
        'kopia' => ['enabled' => false, 'container' => null, 'running' => false, 'root' => null, 'restore' => null], 'shares' => [], 'shares_back' => [], 'apps' => [], 'vms' => [], 'restores' => [], 'kept' => [], 'partners' => [],
        'server' => null, 'flash' => null, 'flash_backup' => ['mode' => 'off', 'boot' => null], 'run_time' => null, 'vm_service' => true, 'compose_root' => '/boot/config/plugins/compose.manager/projects',
        'offsite' => ['from' => null, 'enabled' => false, 'client' => null, 'root' => null, 'repo' => null, 'container' => null, 'running' => false, 'maps' => [],
            'place' => ['share' => 'UnraidSecretaryOffice', 'dir' => 'backup', 'how' => null, 'last' => null, 'split' => false, 'parts' => []], 'shares' => [], 'flash' => null]], $more);
}

/** The printed command's end for a folder inside a source: the newest whole snapshot's ID out of the list, the folder in it, the target */
function newServerInside(string $source, string $path, string $to): string
{
    return "\"\$(docker exec kopia kopia snapshot list --json '$source' | jq -r 'map(select(.incomplete | not))[-1].id')\"'/$path' '/restore/$to'";
}

/** The ready commands: one word per name for a real shell, whatever is in it - and none ever overwrites or deletes */
function testNewServerCommands(): void
{
    $tmp = hardeningTmp('newcmd');
    $odd = ['Fotos Ärger', "it's mine", 'a "b" c', '$HOME `id` $(id)', 'x; touch hit', 'back\\slash', '-dash', '*?[a]', '<user@host>'];
    $cmds = [];
    foreach ($odd as $n) {
        array_push($cmds, ['client' => 'root@kopia', 'root' => '/uso', 'source' => $n, 'path' => "sub $n", 'to' => "$n/sub $n"], ['client' => 'root@kopia', 'root' => '/uso', 'source' => $n, 'path' => '', 'to' => $n]);
    }
    $k = ['client' => 'root@kopia', 'root' => '/uso'];
    $bad = [$k + ['source' => "a\nb", 'path' => '', 'to' => 'a/b'], $k + ['source' => 'a', 'path' => '../b', 'to' => 'a/b'], $k + ['source' => 'a', 'path' => "b\r", 'to' => 'a/b'], $k + ['source' => 'a', 'path' => '', 'to' => 'a/..'], $k + ['source' => '..', 'path' => 'a', 'to' => 'a']];
    $more = [['client' => null, 'root' => null, 'source' => 'UnraidSecretaryOffice', 'path' => 'backup', 'to' => 'UnraidSecretaryOffice/backup'],
             $k + ['source' => '.vms/w', 'path' => 'domains/w', 'to' => 'domains/w', 'sparse' => true, 'container' => 'my-kopia', 'maps' => ['domains' => '/mein Pfad']],
             $k + ['source' => 'none', 'path' => 'b', 'to' => 'a/b'], $k + ['source' => 'broke', 'path' => 'b', 'to' => 'a/b']];
    $r = newServerNode($tmp, ['commands' => [...$cmds, ...$bad, ...$more]]);
    if ($r === null) {
        return;
    }
    $jq = trim((string) shell_exec('command -v jq 2>/dev/null'));
    if ($jq === '') {
        check('command: jq is missing here - skipped', true);
        return;
    }
    // a real shell hands each command to a «docker» that writes down its words, a line per call; asked for the list it answers like
    // Kopia 0.23.1 does: the oldest first, the ones that broke off too (here the last: the server died in a backup)
    @mkdir("$tmp/bin");
    @mkdir("$tmp/room");
    $snap = fn (string $id, ?string $broke = null): array => ['id' => $id] + ($broke === null ? [] : ['incomplete' => $broke]);
    $answer = fn (array $snaps): string => "printf '%s\\n' " . escapeshellarg(jsonEncode($snaps)) . ';;';
    file_put_contents("$tmp/bin/docker", "#!/bin/sh\n{ for a in \"\$@\"; do printf '%s\\0' \"\$a\"; done; printf '\\n'; } >> " . escapeshellarg("$tmp/words") . "\n[ \"\$5\" = list ] || exit 0\ncase \"\$7\" in\n*/none) " . $answer([])
        . "\n*/broke) " . $answer([$snap('0badbad0', 'canceled')]) . "\n*) " . $answer([$snap('01d01d01'), $snap('4711abcd'), $snap('0badbad0', 'checkpoint')]) . "\nesac\n");
    chmod("$tmp/bin/docker", 0755);
    symlink((string) realpath($jq), "$tmp/bin/jq");
    $words = function (string $cmd) use ($tmp): array {
        @unlink("$tmp/words");
        // a shell that finds nothing but the two stand-ins, in an empty folder that is its home too: what a broken quoting lets out meets nothing
        file_put_contents("$tmp/c.sh", "$cmd\n");
        exec('cd ' . escapeshellarg("$tmp/room") . ' && /usr/bin/env -i PATH=' . escapeshellarg("$tmp/bin") . ' HOME=' . escapeshellarg("$tmp/room") . ' /bin/bash --noprofile --norc ' . escapeshellarg("$tmp/c.sh") . ' 2>&1');
        return array_map(fn ($l) => explode("\0", rtrim($l, "\0")), explode("\n", rtrim((string) @file_get_contents("$tmp/words"), "\n")));
    };
    $flags = ['--mode=local', '--no-overwrite-directories', '--no-overwrite-files', '--no-overwrite-symlinks'];
    $list = fn (string $source, string $ct = 'kopia'): array => ['exec', $ct, 'kopia', 'snapshot', 'list', '--json', $source];
    foreach ($odd as $i => $n) {
        // by the source's name Kopia gives a folder inside it root, r-xr-xr-x and 1970 instead of its own owner, rights and time
        same("command: «{$n}», a folder inside a source - by the ID of the newest whole snapshot, never of one that broke off; every name one word", [$list("root@kopia:/uso/$n"), ['exec', 'kopia', 'kopia', 'snapshot', 'restore', ...$flags, "4711abcd/sub $n", "/restore/$n/sub $n"]], $words((string) $r['commands'][2 * $i]));
        same("command: «{$n}», the whole source - by its name", [['exec', 'kopia', 'kopia', 'snapshot', 'restore', ...$flags, "root@kopia:/uso/$n", "/restore/$n"]], $words((string) $r['commands'][2 * $i + 1]));
    }
    same('command: a name with a line break or a way out of the folder: no command', array_fill(0, count($bad), null), array_slice($r['commands'], count($cmds), count($bad)));
    $at = count($cmds) + count($bad);
    $place = $words((string) $r['commands'][$at]);
    same('command: nothing known - placeholders, still one word each (a shell would take < for a file)', ['<user@host>:<container path>/UnraidSecretaryOffice', ['4711abcd/backup', '/restore/UnraidSecretaryOffice/backup']], [end($place[0]), array_slice($place[1] ?? [], -2)]);
    same('command: a VM\'s disks stay small; the container\'s name, in both places, and the path it really has', [$list('root@kopia:/uso/.vms/w', 'my-kopia'), ['exec', 'my-kopia', 'kopia', 'snapshot', 'restore', ...$flags, '--write-sparse-files', '4711abcd/domains/w', '/mein Pfad/w']],
        $words((string) $r['commands'][$at + 1]));
    same('command: no such source, or only copies that broke off - no ID, and nothing else in its place (Kopia says «no snapshots contain data»)', ['null/b', 'null/b'],
        array_map(fn ($i) => array_slice($words((string) $r['commands'][$at + $i])[1] ?? [], -2)[0] ?? '', [2, 3]));
    exec('rm -rf ' . escapeshellarg($tmp));
}

/**
 * The first look (finding c: five minutes until the packages were on his page): while Mr. Backupsy was never set up here his
 * tick looks for them on the awake disks, and after that it costs one array read. Seconds are given, nothing is waited for.
 */
function testNewServerFirstLook(): void
{
    $tmp = hardeningTmp('newlook');
    $was = [$GLOBALS['rs'], $GLOBALS['backup'], $GLOBALS['disksIni'] ?? null, getenv('OFFICE_PLACE_MNT')];
    $GLOBALS['disksIni'] = "$tmp/disks.ini";
    putenv("OFFICE_PLACE_MNT=$tmp/mnt");
    $sleep = fn (string $cache, string $disk1) => file_put_contents("$tmp/disks.ini", "[\"cache\"]\nname=\"cache\"\nrotational=\"1\"\nspundown=\"$cache\"\n[\"disk1\"]\nname=\"disk1\"\nrotational=\"1\"\nspundown=\"$disk1\"\n");
    $sleep('0', '1');
    $mounts = array_map(fn ($b) => ['mount' => "$tmp/mnt/$b"], ['user', 'cache', 'disk1', 'cache/inner']);
    $dir = fn (string $b): string => "$tmp/mnt/$b/UnraidSecretaryOffice/backup";
    $put = function (string $f, string $text = 'x', int $at = 1000): void { @mkdir(dirname($f), 0700, true); file_put_contents($f, $text); touch($f, $at); touch(dirname($f), $at); };
    same('first look: the place on the awake pool only; the sleeping disk is named, /mnt/user and what lies deeper never looked at', ['awake' => ['cache' => $dir('cache')], 'asleep' => ['disk1']], backupPlaceSpots($mounts));
    $s = [backupPlaceStamp($mounts)];
    $put($dir('disk1') . '/server/run.json');                    // on the sleeping disk: never seen
    $s[] = backupPlaceStamp($mounts);
    @mkdir($dir('cache') . '/apps/db', 0700, true);              // Kopia makes the folder first …
    touch($dir('cache') . '/apps/db', 1000);
    touch($dir('cache') . '/apps', 1000);
    $s[] = backupPlaceStamp($mounts);
    file_put_contents($dir('cache') . '/apps/db/manifest.json', '{}');       // … its manifest comes later, the time of the folder as it was
    touch($dir('cache') . '/apps/db/manifest.json', 1000);
    touch($dir('cache') . '/apps/db', 1000);
    $s[] = backupPlaceStamp($mounts);
    $s[] = backupPlaceStamp($mounts);
    check('first look: the stamp — a package and its manifest change it; nothing new, or something on a sleeping disk, doesn\'t',
        $s[0] === $s[1] && $s[1] !== $s[2] && $s[2] !== $s[3] && $s[3] === $s[4]);
    $sleep('0', '0');
    check('first look: … the disk awake: what lies there counts', backupPlaceStamp($mounts) !== $s[4]);

    // his tick
    $state = fn (bool $set, string $from = 'settings'): array => ['engine' => ['settings' => $set], 'place' => ['from' => $from]];
    $n = ['stamp' => 0, 'scan' => 0, 'hired' => 0];
    $stamp = 'a';
    $vms = '-';
    $hired = true;
    @mkdir("$tmp/ub/state", 0700, true);
    $h = ['data' => "$tmp/ub", 'staff' => "$tmp/staff.json", 'stamp' => function () use (&$n, &$stamp) { $n['stamp']++; return $stamp; }, 'services' => function () use (&$vms) { return $vms; },
        'hired' => function () use (&$n, &$hired) { $n['hired']++; return $hired; }, 'scan' => function () use (&$n) { $n['scan']++; return $GLOBALS['rs']['state']; }];
    $fresh = function () use (&$n, $state): void { $n = ['stamp' => 0, 'scan' => 0, 'hired' => 0]; unset($GLOBALS['rs']['first']); $GLOBALS['rs']['state'] = $state(false); };
    $tick = function (float $from, float $to) use ($h): array { $out = []; for ($t = $from; $t <= $to; $t += 0.5) { if (rsFirstTick($t, $h) !== null) { $out[] = $t; } } return $out; };
    file_put_contents("$tmp/staff.json", '{}');
    $fresh();
    same('first look: nothing changes - no look of his, the place looked at every 3 s, the staff file read once', [[], 11, 1], [$tick(100, 130), $n['stamp'], $n['hired']]);
    $stamp = 'b';
    $at = $tick(130.5, 160);
    check('first look: packages came - looked at once they were calm, within 7 s, and only once', count($at) === 1 && $at[0] <= 137, json_encode($at));
    $vms = 'vms';
    same('first look: the VM service switched on or a container more (finding n): the same', 1, count($tick(160.5, 190)));
    $fresh();
    rsFirstTick(200.0, $h);
    $looks = 0;
    for ($t = 200.5; $t < 260; $t += 0.5) {                      // a long copy: something new every 5 s
        $stamp = 's' . intdiv((int) $t, 5);
        $looks += rsFirstTick($t, $h) !== null ? 1 : 0;
    }
    check('first look: a copy that goes on for a minute - never more than a look every 10 s', $looks <= 6, "$looks");
    // not hired: the packages once a minute, nothing else; hired: at once
    $fresh();
    $hired = false;
    $tick(300, 420);
    check('first look: not hired - the place once a minute', $n['stamp'] >= 2 && $n['stamp'] <= 3, "{$n['stamp']}");
    $hired = true;
    file_put_contents("$tmp/staff.json", '{"hired":{"restore":1}}');
    $at = $tick(420.5, 440);
    check('first look: … hired a moment ago - a look at once', count($at) === 1 && $at[0] <= 424, json_encode($at));
    // set up: one look, then nothing at all
    file_put_contents("$tmp/ub/settings.ini", '');
    $at = $tick(440.5, 460);
    check('first look: set up a moment ago - he looks once more', count($at) >= 1, json_encode($at));
    $off = [];
    foreach (['set up' => $state(true), 'set up, a place' => $state(true, 'settings'), 'the settings gone' => $state(false, 'last_run'), 'the office\'s share' => $state(false, 'office_share'), 'no look yet' => null] as $what => $st) {
        $fresh();
        $GLOBALS['rs']['state'] = $st;
        $tick(500, 520);
        $off[$what] = [$n, isset($GLOBALS['rs']['first'])];
    }
    same('first look: Mr. Backupsy set up, or only his settings gone - nothing is looked at, not one file', array_fill_keys(array_keys($off), [['stamp' => 0, 'scan' => 0, 'hired' => 0], false]), $off);

    // … and once Mr. Backupsy is set up (2026-12-12, the VM replay on test4: VM Manager on, his VM page said «off» for minutes)
    $cts = 'c';
    $busy = $asleep = false;
    $sv = ['staff' => "$tmp/staff.json", 'vms' => function () use (&$n, &$vms) { $n['stamp']++; return $vms; }, 'containers' => function () use (&$cts) { return $cts; },
           'held' => function () use (&$busy) { return $busy; }, 'asleep' => function () use (&$asleep) { return $asleep; }, 'hired' => $h['hired'], 'scan' => $h['scan']];
    $svTick = function (float $from, float $to) use ($sv): array { $out = []; for ($t = $from; $t <= $to; $t += 0.5) { if (rsServicesTick($t, $sv) !== null) { $out[] = $t; } } return $out; };
    $svFresh = function (?array $st) use (&$n): void { $n = ['stamp' => 0, 'scan' => 0, 'hired' => 0]; unset($GLOBALS['rs']['services']); $GLOBALS['rs']['state'] = $st; };
    $hired = true;
    $vms = '-';
    $svFresh($state(true));
    same('services: set up, nothing changes - no look, the stamp every 3 s, the staff file read once', [[], 11, 1], [$svTick(1000, 1030), $n['stamp'], $n['hired']]);
    $vms = 'vms';
    $at = $svTick(1030.5, 1200);
    check('services: the VM service switched on - looked at once it was calm, within 7 s, and only once', count($at) === 1 && $at[0] <= 1037, json_encode($at));
    $vms = '-';
    same('services: … and off again: the same', 1, count($svTick(1200.5, 1300)));
    // review 3, F5: a look at most once a minute, a job's container is none, nothing while the engine works, no disk kept awake
    $cts = 'c d';
    $at = $svTick(1300.5, 1500);
    check('services: a container that came - looked at once it was there for a minute, and only once', count($at) === 1 && $at[0] >= 1360 && $at[0] <= 1367, json_encode($at));
    $looks = [];
    for ($t = 1500.5; $t < 2400; $t += 0.5) {                    // a job every minute, its container there for 20 s
        $cts = fmod($t, 60) < 20 ? 'c d job' . intdiv((int) $t, 60) : 'c d';
        if (rsServicesTick($t, $sv) !== null) { $looks[] = $t; }
    }
    same('services: containers of a job every minute - no look at all', [], $looks);
    for ($t = 2400.5; $t < 3000; $t += 0.5) {                    // the VM service flaps every 10 s
        $vms = 'v' . intdiv((int) $t, 10);
        if (rsServicesTick($t, $sv) !== null) { $looks[] = $t; }
    }
    check('services: changes for ten minutes - never two looks within a minute', count($looks) >= 5 && min(array_map(fn ($i) => $looks[$i] - $looks[$i - 1], range(1, count($looks) - 1))) >= 60, json_encode($looks));
    foreach (['held' => &$busy, 'asleep' => &$asleep] as $what => &$on) {
        $svFresh($state(true));
        $vms = '-';
        $svTick(3000, 3010);
        $on = true;
        $vms = 'vms';
        $during = $svTick(3010.5, 3600);
        $on = false;
        $at = $svTick(3600.5, 3700);
        check("services: the engine's lock or its sleeping disk ($what) - no look meanwhile, one after it", $during === [] && count($at) === 1 && $at[0] <= 3631, json_encode([$during, $at]));
    }
    unset($on);
    @mkdir("$tmp/ct/aaa", 0700, true);
    $s = [rsContainersStamp("$tmp/ct")];
    mkdir("$tmp/ct/job");
    $s[] = rsContainersStamp("$tmp/ct");
    rmdir("$tmp/ct/job");
    $s[] = rsContainersStamp("$tmp/ct");
    check('services: the containers\' stamp is which ones there are - one that came and went leaves it as it was', $s[0] === $s[2] && $s[0] !== $s[1], json_encode($s));
    // … and what his last look missed for good costs him nothing: not one stat of it
    $tickSrc = preg_match('/^function rsServicesTick.*?^}/ms', (string) file_get_contents(OFFICE_DIR . '/agent/desks/restore.php'), $x) ? $x[0] : '';
    check('services: … set up, he never looks for the folders his last look missed', $tickSrc !== '' && !str_contains($tickSrc, 'rsServicesStamp') && !str_contains($tickSrc, 'rsBackStamp'));
    $svFresh($state(true));
    $hired = false;
    file_put_contents("$tmp/staff.json", '{"x":1}');
    $vms = 'a';
    $svTick(4000, 4010);
    $vms = 'b';
    same('services: not hired - no stamp, no look', [[], 0], [$svTick(4010.5, 4040), $n['stamp']]);
    $hired = true;
    $off = [];
    foreach (['never set up (rsFirstTick\'s)' => $state(false), '… found in the office\'s share' => $state(false, 'packages'), 'no look yet' => null] as $what => $st) {
        $svFresh($st);
        $vms = 'x';
        $svTick(4300, 4310);
        $vms = 'y';
        $svTick(4310.5, 4330);
        $off[$what] = [$n, isset($GLOBALS['rs']['services'])];
    }
    same('services: never set up, or no look yet - nothing, rsFirstTick() watches', array_fill_keys(array_keys($off), [['stamp' => 0, 'scan' => 0, 'hired' => 0], false]), $off);
    $svFresh($state(false, 'last_run'));
    $vms = 'x';
    $svTick(4400, 4410);
    $vms = 'y';
    same('services: only his settings gone (the last runs\' place) - watched too', 1, count($svTick(4410.5, 4430)));

    // Mr. Backupsy's page: «bring back first» within seconds too
    unlink("$tmp/ub/settings.ini");
    file_put_contents("$tmp/backup.json", '{}');
    $b = ['data' => "$tmp/ub", 'state_file' => "$tmp/backup.json", 'stamp' => $h['stamp'], 'hired' => fn () => true, 'scan' => fn () => ['looked']];
    $run = function (?bool $found, float $t) use ($b, &$stamp): array {
        unset($GLOBALS['backupFirstMemo']);
        $GLOBALS['backup'] = ['settings_found' => $found];
        $stamp = 'x';
        $out = [backupFirstTick($t, $b)];
        $stamp = 'y';
        return [...$out, backupFirstTick($t + 3, $b), backupFirstTick($t + 6, $b), backupFirstTick($t + 9, $b)];
    };
    $n['stamp'] = 0;
    same('first look: Mr. Backupsy never set up - packages that came are on his page after one look', [null, null, ['looked'], null], $run(false, 600.0));
    $n['stamp'] = 0;
    same('first look: … set up, or not looked yet: nothing, not one file', [array_fill(0, 4, null), array_fill(0, 4, null), 0], [$run(true, 700.0), $run(null, 800.0), $n['stamp']]);
    file_put_contents("$tmp/ub/state/history.jsonl", '');
    same('first look: … a backup ran here once: nothing', array_fill(0, 4, null), $run(false, 900.0));
    $tickOf = fn (string $desk): string => preg_match("/'tick'\s*=> function \(\): void \{.*?\n    \}/s", (string) file_get_contents(OFFICE_DIR . "/agent/desks/$desk.php"), $m) ? $m[0] : '';
    check('first look: both are in their desk\'s tick', (bool) preg_match('/^\s+rsFirstTick\(\);/m', $tickOf('restore')) && (bool) preg_match('/^\s+backupFirstTick\(\);/m', $tickOf('backup')));
    check('services: in his tick, right after rsFirstTick()', (bool) preg_match('/^\s+rsFirstTick\(\);[^\n]*\n\s+rsServicesTick\(\);/m', $tickOf('restore')));
    [$GLOBALS['rs'], $GLOBALS['backup'], $GLOBALS['disksIni']] = $was;
    if ($was[2] === null) { unset($GLOBALS['disksIni']); }
    unset($GLOBALS['backupFirstMemo']);
    putenv('OFFICE_PLACE_MNT' . ($was[3] === false ? '' : "={$was[3]}"));
    exec('rm -rf ' . escapeshellarg($tmp));
}

/** While nothing is here: never a word that leads into the first backup, nothing called «off» or «lost» that isn't known to be */
function testNewServerWords(): void
{
    $tmp = hardeningTmp('newwords');
    $base = '/mnt/user/UnraidSecretaryOffice/backup';
    $share = fn (string $n, array $off, bool $whole = true): array => ['name' => $n, 'path' => "/mnt/user/$n", 'exists' => true, 'protection' => null, 'protection_note' => null, 'at_partner' => [], 'places' => [], 'snaps' => 0, 'offsite' => $off, 'offsite_whole' => $whole];
    $part = fn (string $n): array => [['source' => $n, 'path' => '', 'to' => $n]];
    $off = ['from' => 'packages', 'enabled' => true, 'client' => 'root@kopia', 'root' => '/uso', 'repo' => null, 'container' => 'kopia', 'running' => true, 'maps' => ['photos' => '/restore/photos'],
        'place' => ['share' => 'UnraidSecretaryOffice', 'dir' => 'backup', 'how' => 'ok', 'last' => null, 'split' => false, 'parts' => []], 'shares' => [['name' => 'big', 'primary' => null, 'secondary' => null, 'on' => ['disk1', 'disk2']]], 'flash' => 'tar'];
    $vm = ['id' => 'w', 'name' => 'w', 'path' => "$base/vms/w", 'time' => 5, 'xml' => 'w.xml', 'uuid' => 'u', 'nvram' => [], 'tpm' => false, 'snapshotdb' => false, 'autostart' => false, 'hostdev' => 0, 'stale' => false,
        'disks' => [], 'folders' => [], 'needs' => [], 'kopia' => [], 'at_partner' => [], 'state' => null];
    $found = newServerState(['place' => ['share' => 'UnraidSecretaryOffice', 'base' => $base, 'asleep' => false, 'found' => true, 'from' => 'packages'], 'run_time' => 5, 'vm_service' => false,
        'vms' => [$vm, ['name' => 'gone', 'state' => 'missing'] + $vm, ['name' => 'here', 'state' => 'shut off'] + $vm], 'offsite' => $off,
        'shares_back' => [$share('photos', $part('photos')), $share('big', $part('big')), $share('appdata', $part('appdata'), false), $share('media', [])]]);
    $cases = ['fresh' => newServerState(), 'looking' => newServerState(['looking' => true]), 'asleep' => newServerState(['unseen' => ['disk1', 'disk2']]), 'found' => $found,
        'local' => array_replace_recursive($found, ['offsite' => ['enabled' => false]]),
        'no_kopia' => array_replace($found, ['offsite' => ['container' => null, 'maps' => [], 'client' => null] + $off]),
        'set' => newServerState(['engine' => ['found' => true, 'settings' => true], 'place' => ['share' => 'x', 'base' => $base, 'asleep' => false, 'found' => false, 'from' => 'settings']])];
    $r = null;
    foreach (['de', 'it', 'fr', 'es', 'en'] as $lang) {
        $r = newServerNode($tmp, ['states' => $cases], $lang);
        if ($r === null) {
            return;
        }
        same("first words ($lang): every word is there", [], $r['missing']);
        $all = array_merge(...array_map(fn ($s) => [$s['bubble'], ...$s['notices'], ...$s['empty'], ...$s['kopia'], ...array_merge([], ...array_values($s['vms']))], array_values($r['states'])));
        same("first words ($lang): no placeholder of ours is left", [], array_values(array_unique(preg_grep('/\{\w+\}|\bundefined\b|\bnull\b|\bNaN\b/', $all))));
        $words = langFile(OFFICE_WEB . "/desks/restore/lang/$lang.json");
        check("first words ($lang): step 4 names the button as it is called", str_contains((string) $words['move.s4_text'], (string) $words['look_now']));
    }
    $s = $r['states'];
    $said = fn (string $n): string => implode(' ', [$s[$n]['bubble'], ...$s[$n]['notices'], ...$s[$n]['empty']]);
    check('first words: never set up, nothing found - that, and the way for a lost server; never «they come with the first backup», never «Set up…»', str_contains($said('fresh'), 'I found no packages on this server.')
        && str_contains($said('fresh'), 'start with «Onto a new server»') && !preg_match('/first backup run|Set up…|Basics/', $said('fresh')), $said('fresh'));
    check('first words: … with «Onto a new server» and «Look again now» beside it', in_array('[Onto a new server]', $s['fresh']['notices'], true) && in_array('[Look again now]', $s['fresh']['notices'], true));
    same('first words: while he looks he says that, and nothing else', ["I'm looking whether there are packages on this server …", [], array_fill(0, 3, "I'm looking whether there are packages on this server …")], [$s['looking']['bubble'], $s['looking']['notices'], $s['looking']['empty']]);
    check('first words: a disk asleep - only the awake ones are claimed, the others named', str_contains($said('asleep'), 'on the disks that are awake') && str_contains($said('asleep'), "are asleep. I haven't looked there.") && str_contains($said('asleep'), 'disk1')
        && !str_contains($said('asleep'), 'on this server.  '));
    check('first words: set up, no backup yet - as ever (there it is true)', str_contains($said('set'), "they come with Mr. Backupsy's first backup run") && !in_array('[Look again now]', $s['set']['notices'], true));
    same('first words: the tiles Offsite and Flash - «not set up here» and «no archive here», never «switched off» and «not backed up»; set up: as ever',
        [['not set up here', 'no archive here'], ['switched off', 'not backed up']], [array_values($s['fresh']['tiles']), array_values($s['set']['tiles'])]);
    $k = fn (string $n): array => $s[$n]['kopia'];
    $cmd = fn (string $n): array => array_values(preg_grep('/^\$/', $k($n)));
    $flags = '--mode=local --no-overwrite-directories --no-overwrite-files --no-overwrite-symlinks';
    same('first words: the Offsite tile has a ready command per share - never appdata as a whole, never one that has no copy',
        ["\$ docker exec kopia kopia snapshot restore $flags 'root@kopia:/uso/photos' '/restore/photos'", "\$ docker exec kopia kopia snapshot restore $flags 'root@kopia:/uso/big' '/restore/big'"], $cmd('found'));
    $txt = implode(' ', $k('found'));
    check('first words: … the path that is missing in Kopia\'s container, only that one; the share that was on two disks explained', str_contains($txt, 'needs a path for it first: /restore/big.') && str_contains($txt, 'big was on several pools or disks (disk1, disk2)'), $txt);
    check('first words: … no Kopia here yet: said, and what stands in angle brackets', str_contains(implode(' ', $k('no_kopia')), "Kopia isn't installed here yet") && str_contains(implode(' ', $k('no_kopia')), 'replace what is in angle brackets') && str_contains($cmd('no_kopia')[0] ?? '', "'<user@host>:/uso/photos'"));
    check('first words: … the old server had Kopia off: that, no command; nothing known: the way', $cmd('local') === [] && str_contains(implode(' ', $k('local')), "By the old server's settings nothing went offsite")
        && $cmd('fresh') === [] && str_contains(implode(' ', $k('fresh')), '«Onto a new server» shows how'));
    $vm = fn (string $n): string => implode(' ', $s['found']['vms'][$n]);
    check('first words: a VM with the VM service off - not known, never «it still exists»; gone: neither; there: that (finding m)', str_contains($vm('w'), 'Whether this VM already exists here') && !str_contains($vm('w'), 'It still exists')
        && !preg_match('/It still exists|Whether this VM/', $vm('gone')) && str_contains($vm('here'), 'It still exists'));
    // the Team Lead and Mr. Backupsy
    $src = (string) file_get_contents(OFFICE_DIR . '/agent/desks/backup.php');
    $bk = (string) file_get_contents(OFFICE_WEB . '/desks/backup/desk.js');
    check('first words: the Team Lead\'s must «set up» - packages of an earlier backup here: bring back first, the link to Mr. Restori',
        str_contains($src, "backupPlaceShare([], \$data)['from'] === 'packages') {\n        \$out[] = finding('setup_after', 'required', false, [], '#/restore');"));
    check('first words: Mr. Backupsy never set up, no packages here - backups of another server come first, the button leads to «Onto a new server»', str_contains($bk, "(state.packages || {}).from === 'settings'") && str_contains($bk, "Office.go('#/restore/move')"));
    exec('rm -rf ' . escapeshellarg($tmp));
}

/** A gone app or VM on a new server: its data before the first start, the database last — with ready commands (findings f, h, l) */
function testNewServerDataFirst(): void
{
    $tmp = hardeningTmp('newfirst');
    // an app bound to a pool the old server had and this one doesn't: its folder is still its folder
    $fs = $GLOBALS['rs']['fs'] ?? null;
    $ctx = ['fs' => ['tank' => 'zfs'], 'old_bases' => true];
    same('data first: a path out of another server\'s package - by the share, on a pool here, on a pool only the old one had; never an unassigned disk or an addon',
        [['appdata', 'db', null], ['appdata', 'db', 'tank'], ['appdata', 'db', null, 'cache'], null, null, null],
        array_map(fn ($p) => rsOldSharePath($p, $ctx), ['/mnt/user/appdata/db', '/mnt/tank/appdata/db', '/mnt/cache/appdata/db', '/mnt/disks/appdata/db', '/mnt/addons/x/y', '/mnt/cache/.x/y']));
    same('data first: … this server\'s own packages: as ever, a pool that isn\'t here is no share', null, rsOldSharePath('/mnt/cache/appdata/db', ['fs' => ['tank' => 'zfs']]));

    // the plan of «Restore…» for the template: «don't start yet» stands before «Add Container»
    @mkdir("$tmp/p", 0700, true);
    file_put_contents("$tmp/p/my-db.xml", '<Container/>');
    $pkg = ['path' => "$tmp/p", 'compose' => null, 'containers' => [['name' => 'usot-no-such-app', 'template' => 'my-db.xml']]];
    $items = [['from' => "$tmp/p/my-db.xml", 'to' => "$tmp/flash/my-db.xml", 'what' => 'template', 'now' => 'missing']];
    $after = fn (array $missing): array => rsPlanConfigFor(['id' => 'db', 'name' => 'db'], $pkg, null, $items, '20261208-120000', "$tmp/flash", missing: $missing)['after'];
    same('data first: the plan - a folder isn\'t here: don\'t start it yet, then how; all here: only how', [['after.data_first', 'after.tpl_add'], '/mnt/user/appdata/db, /mnt/user/x', ['after.tpl_add']],
        [array_column($after(['/mnt/user/appdata/db', '/mnt/user/x']), 'key'), $after(['/mnt/user/appdata/db', '/mnt/user/x'])[0]['params']['paths'], array_column($after([]), 'key')]);

    // his tick: a folder that came back is seen
    @mkdir("$tmp/mnt/cache/appdata/there", 0700, true);
    $spots = ['awake' => ['cache' => "$tmp/mnt/cache/UnraidSecretaryOffice/backup"], 'asleep' => ['disk1']];
    $st = fn (array $f): array => ['apps' => [['folders' => $f, 'shares' => []]], 'vms' => []];
    $miss = [['path' => '/mnt/user/appdata/db', 'exists' => false], ['path' => '/mnt/user/appdata/there', 'exists' => true]];
    $was = rsBackStamp($st($miss), $spots);
    @mkdir("$tmp/mnt/cache/appdata/db");
    check('data first: … the folder fetched from Kopia changes his stamp; one that was there all along doesn\'t', $was === rsBackStamp(['apps' => [], 'vms' => []], $spots) && rsBackStamp($st($miss), $spots) !== $was);

    // the rows
    $base = '/mnt/user/UnraidSecretaryOffice/backup';
    $f = fn (string $share, string $name, array $more = []): array => array_replace(['path' => "/mnt/user/$share" . ($name === '' ? '' : "/$name"), 'share' => $share, 'whole' => $name === '', 'containers' => ['db'], 'exists' => false, 'asleep' => false,
        'protection' => null, 'protection_note' => null, 'places' => [], 'snaps' => 0, 'offsite' => [['source' => '.apps/db', 'path' => "$share/$name", 'to' => "$share/$name"]]], $more);
    $app = fn (string $name, array $more = []): array => array_replace(['id' => $name, 'name' => $name, 'type' => 'template', 'path' => "$base/apps/$name", 'time' => 5, 'result' => 'ok', 'containers' => [['name' => $name, 'image' => 'mariadb:11', 'digest' => '', 'template' => "my-$name.xml", 'db' => 'mariadb', 'now' => 'missing']],
        'dumps' => [['file' => 'db/x.sql.gz', 'container' => $name, 'type' => 'mariadb', 'bytes' => 5, 'time' => 5, 'kept' => false, 'login' => 'root', 'user_var' => '', 'password_var' => 'P', 'client' => 'mariadb', 'db' => 'x']], 'templates' => [['file' => "my-$name.xml", 'now' => 'missing']],
        'compose' => null, 'nextcloud' => [], 'sqlite' => [], 'own_backups' => [], 'stale' => false, 'immich' => false, 'db_only' => true, 'present' => false, 'folders' => [$f('appdata', $name)], 'shares' => [], 'needs' => [], 'kopia' => [], 'at_partner' => [], 'offsite_kopia' => false], $more);
    $vm = fn (string $name, array $more = []): array => array_replace(['id' => $name, 'name' => $name, 'path' => "$base/vms/$name", 'time' => 5, 'xml' => "$name.xml", 'uuid' => 'u', 'nvram' => [], 'tpm' => false, 'snapshotdb' => false, 'autostart' => false, 'hostdev' => 0, 'stale' => false,
        'disks' => [['source' => "/mnt/user/domains/$name/vdisk1.img", 'snapshot' => '']], 'folders' => [$f('domains', $name, ['offsite' => [['source' => ".vms/$name", 'path' => "domains/$name", 'to' => "domains/$name"]]])], 'needs' => [], 'kopia' => [], 'at_partner' => [], 'state' => 'missing'], $more);
    $on = fn (string ...$fs): array => ['places' => array_map(fn ($x) => ['base' => "on$x", 'fs' => $x], $fs), 'offsite' => [['source' => '.vms/x', 'path' => 'domains/x', 'to' => 'domains/x']]];
    $share = fn (string $n, array $more): array => array_replace(['name' => $n, 'path' => "/mnt/user/$n", 'exists' => true, 'protection' => null, 'protection_note' => null, 'at_partner' => [], 'places' => [], 'snaps' => 0, 'offsite' => [], 'offsite_whole' => true], $more);
    $new = newServerState(['place' => ['share' => 'UnraidSecretaryOffice', 'base' => $base, 'asleep' => false, 'found' => true, 'from' => 'packages', 'snaps' => 0], 'run_time' => 5, 'vm_service' => false,
        'offsite' => ['from' => 'packages', 'enabled' => true, 'client' => 'root@kopia', 'root' => '/uso', 'repo' => null, 'container' => 'kopia', 'running' => true, 'maps' => ['appdata' => '/restore/appdata'], 'place' => ['share' => 'UnraidSecretaryOffice', 'dir' => 'backup', 'how' => 'ok'], 'shares' => [], 'flash' => 'tar'],
        'apps' => [$app('db'), $app('stack', ['type' => 'compose', 'templates' => [], 'compose' => ['dir' => 'stack', 'files' => ['c.yml'], 'now' => [['file' => 'c.yml', 'now' => 'missing']]], 'dumps' => []]), $app('none', ['folders' => [$f('appdata', 'none', ['offsite' => []])]]),
            $app('pool', ['folders' => [$f('appdata', 'pool', ['old_pools' => ['cache']])]]), $app('early', ['present' => true, 'folders' => [$f('appdata', 'early', ['exists' => true])]]), $app('back', ['folders' => [$f('appdata', 'back', ['exists' => true])]]), $app('kopia', ['offsite_kopia' => true, 'folders' => [$f('appdata', 'kopia', ['offsite' => []])]])],
        'vms' => [$vm('w'), $vm('raw', ['disks' => [['source' => '/dev/disk/by-id/x', 'snapshot' => '']], 'folders' => []]), $vm('xfs', ['folders' => [$f('domains', 'xfs', $on('xfs'))]]), $vm('zfs', ['folders' => [$f('domains', 'zfs', $on('zfs'))]]), $vm('both', ['folders' => [$f('domains', 'both', $on('btrfs', 'zfs'))]]), $vm('here', ['state' => 'shut off']), $vm('dark', ['state' => null])],
        'shares_back' => [$share('photos', ['offsite' => [['source' => 'photos', 'path' => '', 'to' => 'photos']]]), $share('appdata', ['offsite' => [['source' => 'appdata', 'path' => '', 'to' => 'appdata']], 'offsite_whole' => false]), $share('domains', ['vms' => ['w']]), $share('media', [])]]);
    $set = array_replace($new, ['engine' => ['found' => true, 'settings' => true], 'place' => ['from' => 'settings'] + $new['place']]);
    $r = null;
    foreach (['de', 'it', 'fr', 'es', 'en'] as $lang) {
        $r = newServerNode($tmp, ['states' => ['new' => $new, 'set' => $set]], $lang);
        if ($r === null) {
            return;
        }
        $s = $r['states']['new'];
        $all = array_merge(...array_values($s['apps']), ...array_values($s['vms']), ...array_values($s['shares']), ...array_values($s['metas']));
        same("data first ($lang): every word is there, no placeholder of ours left", [[], []], [$r['missing'], array_values(array_unique(preg_grep('/\{\w+\}|\bundefined\b|\bnull\b|\bNaN\b/', $all)))]);
    }
    $s = $r['states']['new'];
    $old = $r['states']['set'];
    $titles = fn (array $l): array => array_values(preg_grep('/^\d\. /', $l));
    $txt = fn (array $l): string => implode("\n", $l);
    $flags = '--mode=local --no-overwrite-directories --no-overwrite-files --no-overwrite-symlinks';
    same('data first: a gone app - data, template, start, the database last', ['1. Bring the data folder back', '2. Bring the template back', '3. Start the app', '4. The database, only if needed'], $titles($s['apps']['db']));
    same('data first: … a stack: its compose files; no dump, no step for it', ['1. Bring the data folder back', '2. Bring the compose files back', '3. Start the app'], $titles($s['apps']['stack']));
    $p = fn (array $l, string $what): int => (int) (array_key_first(array_filter($l, fn ($x) => str_contains($x, $what))) ?? -1);
    check('data first: … the ready command comes before «Add Container», the dump after it', str_contains($txt($s['apps']['db']), newServerInside('root@kopia:/uso/.apps/db', 'appdata/db', 'appdata/db')) && $p($s['apps']['db'], 'docker exec kopia') < $p($s['apps']['db'], 'Add Container')
        && $p($s['apps']['db'], 'Add Container') < $p($s['apps']['db'], 'x.sql.gz') && substr_count($txt($s['apps']['db']), 'Add Container') === 1 && str_contains($txt($s['apps']['db']), 'Otherwise it starts empty.'));
    check('data first: no copy in Kopia by the old settings - that, no command', str_contains($txt($s['apps']['none']), 'there is no copy of /mnt/user/appdata/none in Kopia') && !preg_grep('/^\$ docker exec kopia/', $s['apps']['none']));
    check('data first: bound to a pool that isn\'t here - said beside the folder; others don\'t say it', str_contains($txt($s['apps']['pool']), 'This server has no pool cache') && !str_contains($txt($s['apps']['db']), 'has no pool'));
    check('data first: started too early - stop it, the folder another name, then the command; nothing is overwritten', str_contains($txt($s['apps']['early']), 'is already there') && str_contains($txt($s['apps']['early']), 'give the folder another name') && $titles($s['apps']['early']) === []);
    check('data first: Kopia itself - set up anew, no command for its folder', str_contains($txt($s['apps']['kopia']), 'This is Kopia itself') && !preg_grep('/^\$ docker exec kopia/', $s['apps']['kopia']));
    same('data first: a VM - disks, definition with the VM service on, start', [['1. Bring the disks back', '2. Bring the definition back', '3. Start the VM'], true, true],
        [$titles($s['vms']['w']), in_array("\$ docker exec kopia kopia snapshot restore $flags " . newServerInside('root@kopia:/uso/.vms/w', 'domains/w', 'domains/w'), $s['vms']['w'], true), str_contains($txt($s['vms']['w']), 'The VM service must run for that: Settings')]);
    // Kopia 0.23.1 breaks off with --write-sparse-files on ZFS's 128 KiB blocks and leaves an empty disk
    same('data first: … its disk stays small on XFS and Btrfs; on ZFS, on both, or not known where: without that flag, and the room it needs is said',
        ['xfs' => [true, false], 'zfs' => [false, true], 'both' => [false, true], 'w' => [false, true], 'db' => [false, false]], array_map(fn ($l) => [str_contains($txt($l), "$flags --write-sparse-files "), str_contains($txt($l), 'can take up their full size')],
            ['xfs' => $s['vms']['xfs'], 'zfs' => $s['vms']['zfs'], 'both' => $s['vms']['both'], 'w' => $s['vms']['w'], 'db' => $s['apps']['db']]));
    same('data first: … the VM service is off, whether it exists isn\'t known: the same order', $titles($s['vms']['w']), $titles($s['vms']['dark']));
    check('data first: … a disk outside a share is named: it doesn\'t come back; a VM in its folder isn\'t', str_contains($txt($s['vms']['raw']), "don't come back with it: /dev/disk/by-id/x") && !str_contains($txt($s['vms']['w']), "don't come back with it") && !str_contains($txt($s['vms']['raw']), 'None of its containers'));
    check('data first: the shares - a command; appdata never as a whole; only VMs of it offsite; no copy', str_contains($txt($s['shares']['photos']), "'root@kopia:/uso/photos' '/restore/photos'") && str_contains($txt($s['shares']['photos']), 'bring single folders back instead') === false
        && str_contains($txt($s['shares']['photos']), 'Bring single folders back instead')
        && str_contains($txt($s['shares']['photos']), "$flags " . newServerInside('root@kopia:/uso/photos', '<folder>', 'photos/<folder>')) && !preg_grep('/^\$/', [...$s['shares']['appdata'], ...$s['shares']['domains'], ...$s['shares']['media']]) && str_contains($txt($s['shares']['appdata']), 'never comes back as a whole')
        && str_contains($txt($s['shares']['domains']), 'as a whole in Kopia') && str_contains($txt($s['shares']['media']), 'no copy of media in Kopia'));
    same('data first: the chip - where a folder is missing and could come back, nowhere else', ['db' => true, 'stack' => true, 'none' => false, 'pool' => true, 'early' => false, 'back' => false, 'kopia' => false, 'w' => true, 'raw' => false, 'xfs' => true, 'zfs' => true, 'both' => true, 'here' => false, 'dark' => true],
        array_map(fn ($m) => in_array('data first', $m, true), $s['metas']));
    check('data first: on a server that is set up nothing of it - the page as ever', !preg_grep('/^\d\. /', [...$old['apps']['db'], ...$old['vms']['w']]) && !array_filter($old['metas'], fn ($m) => in_array('data first', $m, true)) && !preg_grep('/^\$ docker exec kopia/', array_merge(...array_values($old['apps']), ...array_values($old['shares']))));
    if ($fs !== null) { $GLOBALS['rs']['fs'] = $fs; }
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
    $cases = ['fresh' => newServerState(), 'old' => $old, 'local' => $how0('local'), 'local_partner' => ['partners' => [$at]] + $how0('local'), 'never' => $how0('never'), 'off' => $how0('off'), 'off_kept' => $how('off', 77), 'split' => $split,
        'http' => array_replace_recursive($old, ['offsite' => ['repo' => ['http' => true]]])];
    foreach (['en', 'de', 'it', 'fr', 'es'] as $lang) {
        $r = newServerNode($tmp, ['states' => $cases], $lang);
        if ($r === null) {
            return;
        }
        same("new server page ($lang): every word is there", [], $r['missing']);
        $all = array_merge(...array_map(fn ($s) => $s['move'], array_values($r['states'])));
        same("new server page ($lang): no placeholder of ours is left on it", [], array_values(array_unique(preg_grep('/\{\w+\}|\bundefined\b|\bnull\b|\bNaN\b/', $all))));
        $cmds = fn (string $s): array => array_values(preg_grep('/^\$ docker exec .* snapshot restore /', $r['states'][$s]['move']));
        same("new server page ($lang): the old server has its own values in the command", ["\$ docker exec kopia kopia snapshot restore --mode=local --no-overwrite-directories --no-overwrite-files --no-overwrite-symlinks " . newServerInside('root@tower:/data/UnraidSecretaryOffice', 'backup', 'UnraidSecretaryOffice/backup')], $cmds('old'));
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
        check('new server page: the place only local: the guide isn\'t shown as if it helped; a partner keeps it: that way, no alarm', $cmds('local') === [] && $has('local', 'I know of no copy of the backup place outside this server') && $cmds('local_partner') === []
            && $has('local_partner', 'From a partner office (Vault)') && !$has('local_partner', 'I know of no copy') && $has('local_partner', "From Kopia the backup place can't be brought back"));
        check('new server page: set but no copy yet — said', $has('never', 'There is no copy of the backup place yet') && count($cmds('never')) === 1);
        check('new server page: offsite off - with an old copy: that one only, the way stays; without one: only here, the way folded', $has('off', 'I know of no copy of the backup place outside this server') && !$has('off', 'only the last copy') && $cmds('off') === [] && $has('off_kept', 'only the last copy of the backup place') && count($cmds('off_kept')) === 1);
        check('new server page: the place split over pools: said beside the command', $has('split', 'was on several pools or disks (cache, disk1)') && !$has('old', 'was on several pools or disks'));
        same('new server page: … and that a folder can be on several of them: once, beside the command; not known whether it was split: in the help', [1, 0, 0, 1],
            [...array_map('count', [preg_grep('/^A folder can be spread/', $en['split']['move']), preg_grep('/^> A folder can be spread/', $en['split']['move'])]), ...array_map('count', [preg_grep('/^A folder can be spread/', $en['old']['move']), preg_grep('/^> A folder can be spread/', $en['old']['move'])])]);
        $pos = fn (string $text): int => (int) array_key_first(array_filter($en['old']['move'], fn ($l) => str_contains($l, $text)));
        check('new server page: the order - shares, the place, the office, the data, only then the backup', $pos('2. Docker') < $pos('e) Fetch') && $pos('e) Fetch') < $pos('4. Install the office') && $pos('4. Install the office') < $pos('5. Bring') && $pos('5. Bring') < $pos('6. Only now'));
        check('new server page: plain HTTP to the storage is on the storage line, with the KopiaUI\'s tick; not otherwise',
            $has('http', 'Use HTTP connection (insecure)') && !$has('old', 'Use HTTP connection'));
        // the lane rule (2026-12-12): Mr. Restori says his part - bring back first - never how Mr. Backupsy's offsite copies age
        // or what his setup proposes (his setup says it on its rows, setup.old.*)
        check('new server page: step 6 says only Mr. Restori\'s part - bring back first; nothing of Mr. Backupsy\'s copies, retention or proposals',
            $has('old', 'Is something you still need not back yet? Bring it back first.')
            && !$has('old', 'old copies') && !$has('old', 'proposes') && !$has('old', 'Nothing goes offsite'));
        check('new server page: what goes wrong is folded, the straight way isn\'t', (bool) preg_grep('/^> .*non-empty directory/', $en['old']['move']) && !preg_grep('/^> .*Connect To Repository/', $en['old']['move']));
    }
    // on paper: every fold of a guide open, no command cut off
    $core = (string) file_get_contents(OFFICE_WEB . '/assets/core.js');
    $css = (string) file_get_contents(OFFICE_WEB . '/assets/office.css');
    check('new server page: printed, its folds open and nothing in a block cut off (pre.code scrolls at 60vh on the screen; its commands: testPaperCommands)', str_contains($core, "addEventListener('beforeprint'") && str_contains($core, 'details[data-print-open]') && str_contains($core, "d.dataset.printOpen = '1'")
        && preg_match('/@media print\{[^@]*pre\.code\{max-height:none; overflow:visible; white-space:pre-wrap; overflow-wrap:anywhere/', $css) === 1);
    exec('rm -rf ' . escapeshellarg($tmp));
}

/**
 * What a shell makes of a text, without anything of it being run: a restricted bash in an empty folder that is its home too and
 * finds nothing but stand-ins; each writes down the words it was called with and what came in on stdin. (In a pipe each
 * has to read the one before it, else they write down side by side, in any order.)
 */
function paperWords(string $tmp, string $cmd): array
{
    if (!is_dir("$tmp/pbin")) {
        array_map('mkdir', ["$tmp/pbin", "$tmp/proom"]);
        file_put_contents("$tmp/say", "#!/bin/sh\nin=\$(/bin/cat)\n{ printf '<%s>\\n' \"\${0##*/}\" \"\$@\"; printf 'stdin: %s\\n' \"\$in\"; } >> \"\$SAID\"\nprintf 'ID\\n'\n");
        chmod("$tmp/say", 0755);
        foreach (['docker', 'kopia', 'jq', 'ls', 'mkdir', 'chown', 'chmod', 'cp', 'rm', 'virsh', 'gunzip', 'zcat', 'gzip', 'sed', 'dd', 'sfdisk'] as $name) {
            symlink("$tmp/say", "$tmp/pbin/$name");
        }
    }
    @unlink("$tmp/said");
    file_put_contents("$tmp/p.sh", $cmd . "\n");
    exec('cd ' . escapeshellarg("$tmp/proom") . ' && /usr/bin/env -i PATH=' . escapeshellarg("$tmp/pbin") . ' HOME=' . escapeshellarg("$tmp/proom") . ' SAID=' . escapeshellarg("$tmp/said")
        . ' /bin/bash --noprofile --norc -r ' . escapeshellarg("$tmp/p.sh") . ' 2>&1 >/dev/null </dev/null', $err, $code);
    return [(string) @file_get_contents("$tmp/said"), preg_replace('/^.*?line \d+: /', '', $err), $code];
}

/** A text as a browser broke it in print until 2.0.9: at a blank or after a hyphen, with nothing at the line's end */
function paperBrowser(string $text, int $cols = 86): string
{
    $out = [];
    foreach (explode("\n", $text) as $l) {
        while (strlen($l) > $cols) {
            $at = max((int) strrpos(substr($l, 0, $cols + 1), ' '), (int) strrpos(substr($l, 0, $cols), '-') + 1);
            $at = $at > 1 ? $at : $cols;
            $out[] = rtrim(substr($l, 0, $at));
            $l = ltrim(substr($l, $at));
        }
        $out[] = $l;
    }
    return implode("\n", $out);
}

/**
 * Commands on paper (J12: «--no-» / «overwrite-files» out of the PDF, with an empty server in front of one): broken only between two
 * words of the shell, with « \» at the end - for every command of Mr. Restori's page and the Consultant's sheet a shell reads the
 * same words as from the one line, and as the browser broke them it doesn't
 */
function testPaperCommands(): void
{
    $tmp = hardeningTmp('paper');
    $base = '/mnt/user/UnraidSecretaryOffice/backup';
    $share = fn (string $n): array => ['name' => $n, 'primary' => 'cache', 'secondary' => null, 'on' => []];
    $names = ['appdata', 'Fotos Ärger', 'Old.', '2025', 'UnraidSecretaryOffice'];
    $old = newServerState(['host' => 'Tower', 'bases' => ['cache', 'disk1'], 'engine' => ['found' => true, 'settings' => true, 'kopia' => true], 'place' => ['share' => 'UnraidSecretaryOffice', 'base' => $base, 'asleep' => false, 'found' => true, 'from' => 'settings'],
        'shares' => array_map(fn ($n) => ['name' => $n, 'mode' => 'kopia'], $names),
        'networks' => ['known' => true, 'keep' => true, 'list' => [['name' => 'proxy', 'here' => true, 'taken' => null, 'unraid' => false, 'fixed' => true, 'subnet' => '172.28.0.0/16', 'apps' => [], 'containers' => ['x'], 'command' => 'docker network create --subnet 172.28.0.0/16 --gateway 172.28.0.1 a-network-with-a-rather-long-name']]],
        'offsite' => ['from' => 'here', 'enabled' => true, 'client' => 'root@tower', 'root' => '/data', 'repo' => ['connected' => true, 'type' => 's3', 'bucket' => 'mybucket', 'endpoint' => 's3.example.com'], 'container' => 'kopia', 'running' => true, 'maps' => [],
            'place' => ['share' => 'UnraidSecretaryOffice', 'dir' => 'backup', 'how' => 'ok', 'last' => 77, 'split' => false, 'parts' => []], 'shares' => array_map($share, $names), 'flash' => 'tar']]);
    $folder = ['path' => '/mnt/user/appdata/db', 'share' => 'appdata', 'whole' => false, 'containers' => ['db'], 'exists' => false, 'asleep' => false, 'protection' => null, 'protection_note' => null, 'places' => [], 'snaps' => 0, 'offsite' => [['source' => '.apps/it\'s mine', 'path' => 'appdata/it\'s mine', 'to' => 'appdata/it\'s mine']]];
    $dump = fn (string $type): array => ['file' => "db/$type.sql.gz", 'container' => $type, 'type' => $type, 'bytes' => 5, 'time' => 5, 'kept' => false, 'login' => 'root', 'user_var' => 'U', 'password_var' => 'P', 'client' => $type === 'postgres' ? 'psql' : 'mariadb', 'db' => 'x'];
    $app = fn (string $name, array $more = []): array => array_replace(['id' => $name, 'name' => $name, 'type' => 'template', 'path' => "$base/apps/$name", 'time' => 5, 'result' => 'ok', 'containers' => [['name' => $name, 'image' => 'x:1', 'digest' => '', 'template' => "my-$name.xml", 'db' => '', 'now' => 'missing']],
        'dumps' => [], 'templates' => [['file' => "my-$name.xml", 'now' => 'missing'], ['file' => "my-$name with a blank.xml", 'now' => 'missing']], 'compose' => null, 'nextcloud' => [], 'sqlite' => [], 'own_backups' => [], 'stale' => false, 'immich' => false, 'db_only' => false, 'present' => false,
        'folders' => [$folder], 'shares' => [], 'needs' => [], 'kopia' => [], 'at_partner' => [], 'offsite_kopia' => false], $more);
    $vm = ['id' => 'w', 'name' => 'Win 11', 'path' => "$base/vms/Win 11", 'time' => 5, 'xml' => 'Win 11.xml', 'uuid' => '0badc0de-0000', 'nvram' => ['0badc0de-0000_VARS-pure-efi-tpm.fd', '0badc0de-0000S20261201120000_VARS-pure-efi-tpm.fd'], 'tpm' => true, 'snapshotdb' => true, 'autostart' => true, 'hostdev' => 0, 'stale' => false,
        'disks' => [['source' => '/mnt/user/domains/Win 11/vdisk1.img', 'snapshot' => '']], 'folders' => [], 'needs' => [], 'kopia' => [], 'at_partner' => [], 'state' => 'missing'];
    $new = array_replace($old, ['engine' => ['found' => true, 'settings' => false, 'kopia' => false], 'place' => ['from' => 'packages'] + $old['place'], 'run_time' => 5, 'apps' => [$app('db', ['dumps' => [$dump('mariadb'), $dump('postgres')]]), $app('stack', ['type' => 'compose', 'compose' => ['dir' => 'stack', 'files' => ['c.yml'], 'now' => [['file' => 'c.yml', 'now' => 'missing']]]]),
        $app('immich', ['immich' => true, 'dumps' => [$dump('postgres')]]), $app('cloud', ['dumps' => [$dump('mariadb')], 'nextcloud' => [['container' => 'cloud', 'user' => 'www-data', 'occ' => '/var/www/html/occ', 'open' => 'nc_maintenance']]])], 'vms' => [$vm],
        'shares_back' => [['name' => 'Fotos Ärger', 'path' => '/mnt/user/Fotos Ärger', 'exists' => true, 'protection' => null, 'protection_note' => null, 'at_partner' => [], 'places' => [], 'snaps' => 0, 'offsite' => [['source' => 'Fotos Ärger', 'path' => '', 'to' => 'Fotos Ärger']], 'offsite_whole' => true]]]);
    $new['offsite']['from'] = 'packages';
    $s3 = ['server' => 'Tower', 'time' => 1, 'storage' => 's3', 'provider' => 's3', 'endpoint' => 's3.example.com', 'region' => 'eu-central-1', 'bucket' => 'b', 'prefix' => 'p/', 'container' => 'kopia', 'client' => 'root@tower', 'sources' => ['host' => '/mnt/addons/UnraidSecretaryOffice/snapshots', 'target' => '/data'], 'lock' => null];
    $sheets = [$s3, ['storage' => 'filesystem', 'path' => '/repository/on-the-nas/in-a-folder-with-a-long-name/kopia-tower', 'path_host' => '/mnt/remotes/nas/kopia'] + $s3];

    // any shell text: where it may break, and what is left as it stands
    $w = str_repeat('word-', 6);
    $long = "$w $w $w";
    $breaks = ["ls $long", "ls 'a  $long' \"b  $long\" $long", "ls a\\ \\ $w\\ $w\\ $w $long", "ls $long && ls $long | jq $long ; ls $long", "ls $long # said, not run: ls $long", "# ls $long\nls $long", "ls $long \\\n  $long \\\n  $long",
        "ls \"\$(docker '$long' \"\$(jq \"$long\" $long)\" $long | jq '$long')\"'/x  y' $long", "ls \"\$HOME  \${HOME}\" \$HOME $long $long", "ls $long 2>&1 ; jq <<< \"$long\" $long", "ls\t$long\t$long", "ls '$w\n  $long' $long\nls $long",
        "dd $long\nsfdisk $long $long <<'EOF'\n$long  $long\nEOF\nls $long", "sfdisk <<-\"A B\" $long\n\t$long $long\n\tA B\nls $long"];
    $whole = ["ls `docker $long` $long", "ls \$((1 + 2)) $long", "(ls $long; ls $long)", "a=($long $long)", "case x in x) ls $long $long;; esac", "ls \"\$(case x in x) ls \"$long  $long\";; esac)\" $long", "ls '$long $long", "ls \"$long $long", "ls \$'a\\'b' $long $long", "ls \"\${HOME:-$long $long}\"", "ls \$(sfdisk <<A\n$long $long\nA\n)", "sfdisk <<A $long\n$long $long", "ls $long )"];
    $r = newServerNode($tmp, ['states' => ['old' => $old, 'new' => $new], 'sheets' => $sheets, 'papers' => [...$breaks, ...$whole, "ls $w $w --k=<abc key> $w", "cp /$w$w$w$w$w x"]]);
    if ($r === null) {
        return;
    }
    $cols = fn (string $s): int => max(array_map('mb_strlen', explode("\n", strtr($s, ["\t" => '        ']))));
    foreach ($breaks as $i => $text) {
        $as = paperWords($tmp, $text);
        check("paper: text $i - broken, and the shell reads the same words", $r['papers'][$i] !== $text && $as[0] !== '' && $as === paperWords($tmp, $r['papers'][$i]), $r['papers'][$i]);
    }
    same('paper: a line ends with « \\» and the next one is indented', "ls $w $w \\\n  $w", $r['papers'][0]);
    check('paper: a here-document and its command stay as they are, what stands around it is broken', str_contains($r['papers'][12], "\nsfdisk $long $long <<'EOF'\n$long  $long\nEOF\nls $w $w \\\n"));
    same('paper: what isn\'t read for certain isn\'t broken', $whole, array_slice($r['papers'], count($breaks), count($whole)));
    same('paper: a word longer than the line stays in one piece', "cp \\\n  /$w$w$w$w$w \\\n  x", end($r['papers']));

    same('paper: a value to fill in stays in one piece without quotes too', "ls $w $w \\\n  --k=<abc key> $w", $r['papers'][count($breaks) + count($whole)] ?? null);

    // every command of the pages and sheets, in every language (the values to fill in are said in it)
    foreach (['en', 'de', 'it', 'fr', 'es'] as $lang) {
        $r = $lang === 'en' ? $r : newServerNode($tmp, ['states' => ['old' => $old, 'new' => $new], 'sheets' => $sheets], $lang);
        if ($r === null) {
            return;
        }
        same("paper ($lang): what stands in a block and isn't marked as a command is none (Kopia's name of a source)", [], array_values(array_filter($r['plain'], fn ($p) => !preg_match('#^\S+@\S+:/\S+$#', $p[1]))));
        same("paper ($lang): each of the Consultant's sheets puts its commands on paper", count($sheets), $r['made'] ?? null);
        $seen = $wrong = $wide = $was = $silent = [];
        foreach ($r['paper'] as [$where, $text, $paper]) {
            $seen[explode(' ', $where)[0]][strtok($text, ' ')] = true;
            $as = paperWords($tmp, $text);
            if ($as[0] === '' || $as[1] !== [] || $as !== paperWords($tmp, $paper)) {
                $wrong[] = [$where, $text, $paper, $as[1]];
            }
            if (str_replace(" \\\n  ", ' ', $paper) !== str_replace(" \\\n  ", ' ', $text)) {
                $silent[] = $paper;
            }
            if (in_array($where, ['move', 'sheet', 'lost', 'howto'], true) && $cols($paper) > 76) {
                $wide[] = $paper;
            }
            if (in_array($where, ['move', 'sheet'], true) && $cols($text) > 86) {
                $was[] = $as !== paperWords($tmp, paperBrowser($text));
            }
        }
        same("paper ($lang): every command - the shell reads the same words from the paper as from the one line, and finds nothing wrong in either", [], $wrong);
        same("paper ($lang): … nothing but « \\» and the line's end was added", [], $silent);
        same("paper ($lang): … none on the printed sheets is wider than the paper", [], $wide);
        check("paper ($lang): … as the browser broke them until now, the shell reads something else", count($was) >= 3 && !in_array(false, $was, true), json_encode($was));
        same("paper ($lang): the commands looked at: Mr. Restori's page, his apps and VMs, a share, the sheets, the guide with its Object Lock commands", array_fill(0, 7, true),
            [isset($seen['move']['docker'], $seen['move']['ls'], $seen['move']['mkdir']), isset($seen['app']['cp'], $seen['app']['mkdir'], $seen['app']['docker']), isset($seen['vm']['cp'], $seen['vm']['mkdir']), isset($seen['share']['docker']), isset($seen['sheet']['docker'], $seen['sheet']['kopia']), isset($seen['lost']['docker']), isset($seen['howto']['docker'], $seen['howto']['kopia'])]);
    }
    // black on white whatever the page looks like (the page itself, its copy buttons and the way back after the print: tools/ui-clicks.mjs)
    $css = (string) file_get_contents(OFFICE_WEB . '/assets/office.css');
    $print = substr($css, (int) strpos($css, '@media print{'), 1800);
    same('paper: in print the office\'s colours are mixed from black on white, over every theme and the theme switch', [], array_values(array_filter(['--text-color:#000 !important', '--background-color:#fff !important', '--mild-background-color:#fff !important', 'color-scheme:light !important'], fn ($x) => !str_contains($print, $x))));
    exec('rm -rf ' . escapeshellarg($tmp));
}

/**
 * The Consultant's connect command, on his sheet and in his Object Lock guide: each value is one word for the shell, whatever is in
 * it; an ordinary one stands without quotes; a key put in place of the text between them arrives as it is, + / = and $ too
 */
function testSheetCommandValues(): void
{
    $tmp = hardeningTmp('sheetvalues');
    $s3 = ['server' => 'Tower', 'time' => 1, 'storage' => 's3', 'provider' => 's3', 'endpoint' => 's3.example.com:9000', 'region' => 'eu-central-1', 'bucket' => 'my-bucket', 'prefix' => 'tower/', 'container' => 'kopia', 'client' => 'root@tower',
        'sources' => ['host' => '/mnt/addons/UnraidSecretaryOffice/snapshots', 'target' => '/data'], 'lock' => null];
    $fs = fn (string $path, string $client = 'root@tower'): array => ['storage' => 'filesystem', 'path' => $path, 'path_host' => '/mnt/remotes/nas/kopia', 'client' => $client] + $s3;
    $odd = '/my repo/it\'s "mine" $HOME `id` $(id) <x>';
    $sheets = [$s3, ['bucket' => 'a b', 'endpoint' => 'host;x', 'region' => 'r&d', 'prefix' => "it's mine/"] + $s3, $fs('/repo'), $fs('/my repo/kopia'), $fs($odd, "it's me@my host")];
    $key = 'AK+/=$HOME$(id)"x"';
    // the calls a text makes, each as its words
    $calls = function (string $text) use ($tmp): array {
        [$said, $err] = paperWords($tmp, $text);
        $of = [];
        foreach (array_slice(explode('stdin: ', "\n" . $said), 0, -1) as $c) {
            preg_match_all('/^<(.*)>$/m', $c, $m);
            $of[] = $m[1];
        }
        return $err === [] ? $of : ['error' => $err];
    };
    $set = fn (string $user, string $host): array => ['kopia', 'repository', 'set-client', "--username=$user", "--hostname=$host"];
    foreach (['en', 'de', 'it', 'fr', 'es'] as $lang) {
        $r = newServerNode($tmp, ['sheets' => $sheets], $lang);
        if ($r === null) {
            return;
        }
        $w = json_decode((string) file_get_contents(OFFICE_WEB . "/desks/advisor/lang/$lang.json"), true);
        $cli = array_values(array_map(fn ($p) => $p[1], array_filter($r['paper'], fn ($p) => $p[0] === 'sheet' && str_starts_with($p[1], 'kopia repository connect'))));
        same("sheet values ($lang): ordinary values stand as they are, the keys to fill in between single quotes",
            [5, "kopia repository connect s3 \\\n  --bucket=my-bucket \\\n  --endpoint=s3.example.com:9000 \\\n  --region=eu-central-1 \\\n  --prefix=tower/ \\\n  --access-key='<{$w['kr.access_key']}>' \\\n  --secret-access-key='<{$w['kr.secret_key']}>'\nkopia repository set-client --username=root --hostname=tower",
             "kopia repository connect filesystem --path=/repo\nkopia repository set-client --username=root --hostname=tower"], [count($cli), $cli[0] ?? null, $cli[2] ?? null]);
        same("sheet values ($lang): a path with a blank, one with quotes and what else a shell reads - one word each, the user and the host too",
            [[['kopia', 'repository', 'connect', 'filesystem', '--path=/my repo/kopia'], $set('root', 'tower')], [['kopia', 'repository', 'connect', 'filesystem', "--path=$odd"], $set("it's me", 'my host')]],
            [$calls($cli[3] ?? ''), $calls($cli[4] ?? '')]);
        $filled = strtr($cli[1] ?? '', ["<{$w['kr.access_key']}>" => $key, "<{$w['kr.secret_key']}>" => "$key/2"]);
        same("sheet values ($lang): a bucket, an endpoint, a region and a prefix too; the keys filled in, with + / = and \$ in them, arrive as they are",
            [['kopia', 'repository', 'connect', 's3', '--bucket=a b', '--endpoint=host;x', '--region=r&d', "--prefix=it's mine/", "--access-key=$key", "--secret-access-key=$key/2"], $set('root', 'tower')], $calls($filled));
        // his guide: the key in place of whatever stands between < and >
        $guide = array_values(array_filter($r['paper'], fn ($p) => $p[0] === 'howto' && preg_match('/^(kopia (--config-file=\S+ )?repository|docker exec versitygw) /', $p[1]) === 1 && str_contains($p[1], '<')));
        $lost = [];
        foreach ($guide as [, $text, $onPaper]) {
            $n = preg_match_all('/<[^<>]+>/', $text);
            foreach ([$text, $onPaper] as $as) {
                $got = $calls((string) preg_replace_callback('/<[^<>]+>/', fn () => $key, $as));
                if (count($got) !== 1 || count($got[0] ?? []) !== count($calls($text)[0] ?? []) || count(array_filter($got[0] ?? [], fn ($x) => str_contains($x, $key))) !== $n) {
                    $lost[] = [$as, $got];
                }
            }
        }
        same("sheet values ($lang): the guide's four Object Lock commands with values to fill in are commands for the paper, and every value stays one word", [4, []], [count($guide), $lost]);
    }
    exec('rm -rf ' . escapeshellarg($tmp));
}

/** The Consultant's Kopia guide «After a total loss» and his printed recovery sheet: the same way as Mr. Restori's, the same words */
function testNewServerConsultant(): void
{
    $tmp = hardeningTmp('newconsult');
    $s3 = ['server' => 'Tower', 'time' => 1, 'storage' => 's3', 'provider' => 's3', 'endpoint' => 's3.example.com', 'bucket' => 'b', 'container' => 'kopia', 'image' => 'ghcr.io/imagegenius/kopia', 'client' => 'root@tower',
        'sources' => ['host' => '/mnt/addons/UnraidSecretaryOffice/snapshots', 'target' => '/data'], 'lock' => null];
    $fs = ['storage' => 'filesystem', 'path' => '/repo', 'path_host' => '/mnt/remotes/nas/kopia'] + $s3;
    $at = fn (array $lines, string $text): int => (int) (array_key_first(array_filter($lines, fn ($l) => str_contains($l, $text))) ?? -1);
    foreach (['en', 'de', 'it', 'fr', 'es'] as $lang) {
        $r = newServerNode($tmp, ['states' => ['fresh' => newServerState()], 'sheets' => [$s3, $fs]], $lang);
        if ($r === null) {
            return;
        }
        same("consultant ($lang): every word is there, no placeholder of ours left", [[], []], [$r['missing'], array_values(preg_grep('/\{\w+\}|\bundefined\b|\bNaN\b/', array_merge($r['lost'], $r['howto'], ...$r['sheets'])))]);
        // a) to e) are the very lines of «Onto a new server» where nothing is known of the old one
        $part = function (array $lines): array {
            $from = array_key_first(preg_grep('/^a\) /', $lines));
            $to = array_key_last(preg_grep('/entry not found/', $lines));
            return $from === null || $to === null ? ['not found'] : array_slice($lines, $from, $to - $from + 1);
        };
        $mine = $part($r['lost']);
        $his = $part($r['states']['fresh']['move']);
        $noPaths = fn (array $l): array => array_values(preg_grep('#^/(restore|mnt/user)/[^/]+$#', $l, PREG_GREP_INVERT));
        check("consultant ($lang): a) to e) are there", count($mine) > 30);
        same("consultant ($lang): a) to e) in the same words as Mr. Restori's, his placeholders too", $noPaths($his), $noPaths($mine));
        $cmd = "docker exec kopia kopia snapshot restore --mode=local --no-overwrite-directories --no-overwrite-files --no-overwrite-symlinks " . newServerInside('root@tower:/data/UnraidSecretaryOffice', 'backup', 'UnraidSecretaryOffice/backup');
        foreach ($r['sheets'] as $i => $sheet) {
            $order = [$at($sheet, '/restore/<'), $at($sheet, 'Connect To Repository'), $at($sheet, $cmd), $at($sheet, 'Restori'), $at($sheet, 'Read Only - Slave')];
            $sorted = $order;
            sort($sorted);
            check("consultant ($lang): the recovery sheet " . ($i + 1) . ': writable paths, connect, the backup place, the office, the read-only path and Mr. Backupsy last', !in_array(-1, $order, true) && $order === $sorted && (array_key_first(preg_grep('/Backups[iy]/', $sheet)) ?? -1) >= $order[4], json_encode($order));
        }
        $other = langFile(OFFICE_WEB . "/desks/advisor/lang/$lang.json")['sheet.step4_other'];
        same("consultant ($lang): … a place in another share: what changes, right under the command, on every sheet", [1], array_values(array_unique(array_map(fn ($l) => $at($l, $other) - $at($l, $cmd), $r['sheets']))));
        check("consultant ($lang): a repository in a folder needs its path again, an S3 one doesn't", $at($r['sheets'][1], '/mnt/remotes/nas/kopia)') > 0 && $at($r['sheets'][0], '/mnt/remotes') === -1);
        if ($lang === 'en') {
            $first = array_key_first(preg_grep('/^> - /', $r['howto']));
            check('consultant: the guide says before its first step that a gone server goes another way', $at($r['howto'], 'Is your old server gone?') > -1 && $at($r['howto'], 'Is your old server gone?') < $first);
            check('consultant: a place in another share is told where the share isn\'t known', $at($mine, 'No such line?') > -1 && $at($mine, '/<share> instead of the first /UnraidSecretaryOffice, and /unraid-backup instead of the first /backup') > -1);
        }
    }
    exec('rm -rf ' . escapeshellarg($tmp));
}

/**
 * What the trial with a real Kopia on Unraid 7.4.1 showed (2026-12-08): the KopiaUI's user name, «Appdata» behind ⟦Show more
 * settings⟧, names Unraid refuses, a share that was on several pools, Kopia's own words when a source or folder isn't there.
 */
function testNewServerTried(): void
{
    $tmp = hardeningTmp('newtried');
    $share = fn (string $n, array $on = []): array => ['name' => $n, 'primary' => 'cache', 'secondary' => null, 'on' => $on];
    $two = ['cache', 'disk1'];
    $off = ['from' => 'packages', 'enabled' => true, 'client' => 'root@kopia', 'root' => '/uso', 'repo' => null, 'container' => 'kopia', 'running' => true, 'maps' => ['Fotos_Aerger' => '/restore/Fotos Ärger'],
        'place' => ['share' => 'UnraidSecretaryOffice', 'dir' => 'backup', 'how' => 'ok', 'last' => null, 'split' => false, 'parts' => []], 'shares' => [$share('Fotos Ärger'), $share('big', $two), $share('one', ['cache']), $share('appdata', $two), $share('2025'), $share('Old.')], 'flash' => 'tar'];
    $back = fn (string $n): array => ['name' => $n, 'path' => "/mnt/user/$n", 'exists' => true, 'protection' => null, 'protection_note' => null, 'at_partner' => [], 'places' => [], 'snaps' => 0, 'offsite' => [['source' => $n, 'path' => '', 'to' => $n]], 'offsite_whole' => true];
    $app = fn (string $n, string $source, string $path): array => ['id' => $n, 'name' => $n, 'type' => 'template', 'path' => "/x/$n", 'time' => 5, 'result' => 'ok', 'containers' => [], 'dumps' => [], 'templates' => [], 'compose' => null, 'nextcloud' => [], 'sqlite' => [], 'own_backups' => [], 'stale' => false, 'immich' => false, 'db_only' => false, 'present' => false,
        'folders' => [['path' => "/mnt/user/appdata/$n", 'share' => 'appdata', 'whole' => false, 'containers' => [], 'exists' => false, 'asleep' => false, 'protection' => null, 'protection_note' => null, 'places' => [], 'snaps' => 0, 'offsite' => [['source' => $source, 'path' => $path, 'to' => "appdata/$n"]]]],
        'shares' => [], 'needs' => [], 'kopia' => [], 'at_partner' => [], 'offsite_kopia' => false];
    $new = newServerState(['place' => ['share' => 'UnraidSecretaryOffice', 'base' => '/mnt/user/UnraidSecretaryOffice/backup', 'asleep' => false, 'found' => true, 'from' => 'packages', 'snaps' => 0], 'run_time' => 5, 'offsite' => $off,
        'server' => ['set' => ['host' => 'Old', 'kopia' => true, 'place' => 'UnraidSecretaryOffice', 'shares' => array_map(fn ($n) => ['name' => $n, 'mode' => 'kopia', 'partner' => false], ['Fotos Ärger', 'big', 'one', 'appdata', '2025', 'Old.']), 'vm_kopia' => [], 'vm_partner' => []]],
        'apps' => [$app('own', '.apps/own', 'appdata/own'), $app('with', 'appdata', 'with')], 'shares_back' => array_map($back, ['Fotos Ärger', 'big', 'one'])]);
    $plain = $new;
    $plain['server']['set']['shares'] = array_slice($new['server']['set']['shares'], 1, 3);
    $needed = $new;                                             // an app has a folder in one of them: step 2 creates it
    $needed['apps'][1]['folders'][0]['share'] = 'Fotos Ärger';
    $s3 = array_replace_recursive($new, ['offsite' => ['repo' => ['type' => 's3', 'connected' => true]]]);
    // Kopia here maps /mnt/user as a whole, two shares of the list are exclusive (only links there), one Unraid lists isn't asked for
    $wholeSt = array_replace_recursive($new, ['offsite' => ['whole' => '/mnt/user', 'linked' => ['UnraidSecretaryOffice', 'one', 'notasked']]]);
    foreach (['de', 'it', 'fr', 'es', 'en'] as $lang) {
        $r = newServerNode($tmp, ['states' => ['new' => $new, 'plain' => $plain, 'needed' => $needed, 's3' => $s3, 'whole' => $wholeSt], 'sheets' => [['server' => 'T', 'time' => 1, 'storage' => 's3', 'provider' => 's3', 'bucket' => 'b', 'client' => 'root@tower', 'lock' => null]]], $lang);
        if ($r === null) {
            return;
        }
        $s = $r['states'];
        $o = array_map(fn ($x) => is_string($x) ? str_replace(['⟦', '⟧'], '', $x) : $x, langFile(OFFICE_WEB . "/lang/$lang.json"));
        $w = array_map(fn ($x) => is_string($x) ? str_replace(['⟦', '⟧'], '', $x) : $x, langFile(OFFICE_WEB . "/desks/restore/lang/$lang.json"));
        $fill = fn (string $text, array $p): string => str_replace(array_map(fn ($k) => '{' . $k . '}', array_keys($p)), array_values($p), $text);
        $all = array_merge($s['new']['move'], $s['new']['kopia'], ...array_values($s['new']['apps']), ...array_values($s['new']['shares']));
        same("tried ($lang): every word is there, no placeholder of ours left", [[], []], [$r['missing'], array_values(preg_grep('/\{\w+\}|\bundefined\b|\bNaN\b/', $all))]);
        $at = fn (string $l): int => (int) (array_search($l, $s['new']['move'], true) ?: -1);
        check("tried ($lang): the form in its order - what is seen at once, then what is behind «Show more settings», all of it", $at('- ' . $o['kback.a_password']) > 0 && $at('- ' . $o['kback.a_password']) < $at('- ' . $o['kback.a_appdata'])
            && $at('- ' . $o['kback.a_appdata']) + 1 === $at('- ' . $o['kback.a_root']) && str_contains($o['kback.a_appdata'], 'Show more settings') && str_contains($o['kback.a_root'], 'PUID 0'));
        check("tried ($lang): the KopiaUI asks for a user name: it is said, on the recovery sheet too", (bool) preg_match('/WebUI\. [^.]* kopia,/u', $o['kback.c_text']) && (bool) preg_grep('/WebUI \([^)]* kopia,[^)]*PASSWORD/u', $r['sheets'][0]));
        check("tried ($lang): «no such file or directory» - told where the repository can be in a folder, not for S3", in_array('> ' . $o['kback.c_no_dir'], $s['new']['move'], true) && !in_array('> ' . $o['kback.c_no_dir'], $s['s3']['move'], true));
        // where each stands: step 2 (the shares an app gets a folder back into) or step 5 (the others)
        $odd = function (string $st) use ($s, $w, $fill): array {
            $m = $s[$st]['move'];
            $three = (int) array_search($w['move.s3'], $m, true);
            $out = ['2' => [], '5' => []];
            foreach ($m as $i => $l) {
                if (str_starts_with($l, explode('{', $w['move.odd_command'])[0])) {            // (the command keeps the old name: one advice, F38)
                    $n = preg_match('/^' . str_replace('\{names\}', '(.*?)', preg_quote($w['move.odd_command'], '/')) . '$/u', $l, $x) ? explode(', ', $x[1]) : ['?'];
                    sort($n);
                    $out[$i < $three ? '2' : '5'] = $n;
                }
            }
            return $out;
        };
        same("tried ($lang): names Unraid refuses (a blank, an umlaut, a digit first, a dot last) are named where their share is created, with the way round; names it takes aren't",
            [['2' => [], '5' => ['2025', 'Fotos Ärger', 'Old.']], ['2' => ['Fotos Ärger'], '5' => ['2025', 'Old.']], ['2' => [], '5' => []]], [$odd('new'), $odd('needed'), $odd('plain')]);
        $txt = fn (array $l): string => implode("\n", $l);
        $need = fn (string $n): string => $fill($w['ob.path'], ['paths' => "/restore/$n"]);
        check("tried ($lang): … its old name in the container, a new one on the server: the path counts as there", !str_contains($txt($s['new']['shares']['Fotos Ärger']), $need('Fotos Ärger')) && str_contains($txt($s['new']['shares']['big']), $need('big')));
        // a share on several pools: whole, it comes with a folder per pool; a folder of it needs the pool's name
        $whole = $fill($w['ob.split_whole'], ['share' => 'big', 'on' => 'cache, disk1']);
        same("tried ($lang): a share that was on two pools, as a whole - said beside the command, what to do with the pools' folders; one on one pool: nothing", [true, false, true],
            [count(array_keys($s['new']['shares']['big'], $whole, true)) === 1 && substr_count($txt($s['new']['shares']['big']), explode('}', $w['ob.split_whole'])[2]) === 1, str_contains($txt($s['new']['shares']['one']), explode('}', explode('{', $w['ob.split_whole'])[1])[1]), in_array($whole, $s['new']['kopia'], true)]);
        $split = fn (string $to, string $from): string => '> ' . $fill($w['ob.split'], ['share' => 'appdata', 'on' => 'cache, disk1', 'to' => $to, 'from' => $from]);
        same("tried ($lang): … an app's folder of it - the pool's name where it belongs: after the share in a source of its own, first in the share's", [true, true],
            [in_array($split('/appdata/cache/own', '/appdata/own'), $s['new']['apps']['own'], true), in_array($split('/cache/with', '/with'), $s['new']['apps']['with'], true)]);
        $single = '> ' . $fill($w['ob.split'], ['share' => 'big', 'on' => 'cache, disk1', 'to' => "/cache/{$w['ob.ph_folder']}", 'from' => "/{$w['ob.ph_folder']}"]);
        same("tried ($lang): … a single folder of such a share too; a folder can be on several pools: said beside each, not for a share on one pool", [true, [true, true, true, false], true],
            [in_array($single, $s['new']['shares']['big'], true), array_map(fn ($l) => in_array('> ' . $o['kback.spread'], $l, true), [$s['new']['shares']['big'], $s['new']['apps']['own'], $s['new']['apps']['with'], $s['new']['shares']['one']]), in_array('> ' . $o['kback.spread'], $s['new']['move'], true)]);
        check("tried ($lang): the last copy broke off, d) lists no copy then - told right after the list; what Kopia doesn't keep in step 7", $at($o['kback.d_broken']) === $at($o['kback.d_own']) + 1 && $at($w['move.s7_acl']) > $at($w['move.s7']) && $at($w['move.s7']) > 0);
        check("tried ($lang): Kopia's own words for a source and for a folder that isn't there", str_contains($w['ob.no_data'], 'no snapshots contain data') && str_contains($w['ob.no_data'], 'entry not found') && str_contains($o['kback.e_no_data'], 'no snapshots contain data') && str_contains($o['kback.e_no_entry'], 'entry not found')
            && in_array('> ' . $fill($o['kback.e_no_entry'], ['dir' => 'backup']), $s['new']['move'], true) && in_array('> ' . $o['kback.e_no_data'], $s['new']['move'], true)
            && array_filter([$s['new']['apps']['own'], $s['new']['shares']['one'], $s['new']['shares']['big'], $s['new']['kopia']], fn ($l) => !in_array('> ' . $w['ob.no_data'], $l, true)) === []);
        // the tester of 1.99.8: /mnt/user mapped whole, a cache-only share only a link there - Kopia's «mkdir …: file exists»
        check("tried ($lang): Kopia's «file exists» for a share that is only a link under /mnt/user is folded beside the fetch",
            str_contains($o['kback.e_exists'], 'file exists') && str_contains($o['kback.e_exists'], '/mnt/user') && in_array('> ' . $o['kback.e_exists'], $s['new']['move'], true));
        $re = '/^' . str_replace(['\\{path\\}', '\\{shares\\}'], [preg_quote('/mnt/user', '/'), '(.+?)'], preg_quote($o['kback.b_whole'], '/')) . '$/u';
        $names = [];
        foreach ($s['whole']['move'] as $l) {
            if (preg_match($re, $l, $x)) {
                $names[] = explode(', ', $x[1]);
            }
        }
        same("tried ($lang): Kopia with /mnt/user as a whole - the shares of the list that are only links there named once at b), the backup place's first, never one not asked for; instead of the general «not as a whole», which stays without it",
            [1, 'UnraidSecretaryOffice', false, false, true, false],
            [count($names), $names[0][0] ?? null, in_array('notasked', $names[0] ?? [], true), in_array($o['kback.b_not_all'], $s['whole']['move'], true), in_array($o['kback.b_not_all'], $s['new']['move'], true),
             (bool) preg_grep($re, $s['new']['move'])]);
        check("tried ($lang): the placeholder for a folder is the one its sentence names", str_contains($w['ob.share_part'], $w['ob.ph_folder']) && substr_count($txt(preg_grep('/^\$/', $s['new']['shares']['one'])), $w['ob.ph_folder']) === 2);
    }
    $guide = (string) file_get_contents(OFFICE_DIR . '/docs/GUIDE.md');
    check('tried: the guide has the very command, with example values, and the user name', str_contains($guide, 'docker exec kopia kopia snapshot restore --mode=local --no-overwrite-directories --no-overwrite-files --no-overwrite-symlinks ' . newServerInside('root@kopia:/uso/UnraidSecretaryOffice', 'backup', 'UnraidSecretaryOffice/backup') . "\n") && str_contains($guide, 'Its user name is `kopia`')
        && str_contains($guide, langFile(OFFICE_WEB . '/lang/en.json')['kback.d_broken']) && str_contains($guide, langFile(OFFICE_WEB . '/desks/restore/lang/en.json')['move.s7_acl']));
    exec('rm -rf ' . escapeshellarg($tmp));
}

/** «Onto a new server» printed on a running one: step 3 shows only the ways there are, step 5 never promises settings that don't follow */
function testNewServerWays(): void
{
    $tmp = hardeningTmp('newways');
    $row = fn (string $n, string $prot = 'local'): array => ['name' => $n, 'path' => "/mnt/user/$n", 'exists' => true, 'protection' => $prot, 'protection_note' => null, 'at_partner' => [], 'places' => [], 'snaps' => 0];
    $place = fn (string $how, ?int $last = null): array => ['share' => 'UnraidSecretaryOffice', 'dir' => 'backup', 'how' => $how, 'last' => $last, 'split' => false, 'parts' => []];
    $share = fn (string $n, ?string $p): array => ['name' => $n, 'primary' => $p, 'secondary' => null, 'on' => []];
    $off = ['from' => 'here', 'enabled' => false, 'client' => null, 'root' => null, 'repo' => null, 'container' => null, 'running' => false, 'maps' => [], 'place' => $place('off'), 'shares' => [$share('isos', 'array'), $share('media', null)], 'flash' => 'tar'];
    $base = newServerState(['host' => 'Tower', 'engine' => ['found' => true, 'settings' => true, 'kopia' => false, 'flash' => 'tar'], 'place' => ['share' => 'UnraidSecretaryOffice', 'base' => '/mnt/user/UnraidSecretaryOffice/backup', 'asleep' => false, 'found' => true, 'from' => 'settings'],
        'shares' => [['name' => 'appdata', 'mode' => 'snapshot'], ['name' => 'isos', 'mode' => 'off'], ['name' => 'media', 'mode' => 'snapshot'], ['name' => 'UnraidSecretaryOffice', 'mode' => 'snapshot']], 'shares_back' => [$row('appdata'), $row('isos', 'none'), $row('media')], 'offsite' => $off]);
    $pair = fn (array $more = [], array $unit = []): array => [array_replace(['id' => 'p', 'name' => 'Vault', 'kind' => 'pair', 'looked' => 5, 'why' => null, 'units' => [array_replace(['unit' => 'place', 'known' => true, 'snaps' => [['name' => 's', 'creation' => 1]]], $unit)]], $more)];
    $with = fn (array $o, array $more = []): array => $more + ['offsite' => array_replace($off, $o)] + $base;
    $older = $base;                                             // a look from before this version: no `offsite` yet
    unset($older['offsite']);
    $on = ['engine' => ['kopia' => true] + $base['engine']];
    $cases = ['alone' => $base, 'partner' => ['partners' => $pair()] + $base, 'asked' => ['partners' => $pair(['looked' => null], ['known' => false, 'snaps' => []])] + $base, 'empty' => ['partners' => $pair([], ['snaps' => []])] + $base,
        'older' => ['partners' => $pair()] + $older, 'kept' => $with(['place' => $place('off', 77)]), 'kept_partner' => $with(['place' => $place('off', 77)], ['partners' => $pair()]),
        'on' => $with(['enabled' => true, 'client' => 'root@kopia', 'root' => '/uso', 'place' => $place('ok', 77)], $on),
        'local' => $with(['enabled' => true, 'client' => 'root@kopia', 'root' => '/uso', 'place' => $place('local')], $on + ['apps' => [['id' => 'db', 'name' => 'db', 'folders' => [['share' => 'appdata', 'containers' => []] + $row('db', 'offsite')], 'shares' => [], 'containers' => [], 'dumps' => [], 'templates' => [], 'sqlite' => [], 'compose' => null, 'present' => true, 'needs' => [], 'nextcloud' => [], 'own_backups' => [], 'kopia' => [], 'at_partner' => [], 'time' => 5, 'type' => 'template', 'path' => '/x', 'result' => 'ok', 'stale' => false, 'immich' => false, 'db_only' => false]]]),
        'local_only' => $with(['enabled' => true, 'place' => $place('local')], $on), 'flash_off' => $with(['flash' => 'off']), 'flash_snap' => $with(['flash' => 'snapshot']), 'fresh' => newServerState(),
        'no_settings' => $with(['shares' => [$share('isos', null), $share('media', null)]]), 'all_settings' => $with(['shares' => [$share('isos', 'array'), $share('media', 'cache')]])];
    foreach (['en', 'de', 'it', 'fr', 'es'] as $lang) {
        $r = newServerNode($tmp, ['states' => $cases], $lang);
        if ($r === null) {
            return;
        }
        $w = array_map(fn ($x) => is_string($x) ? str_replace(['⟦', '⟧'], '', $x) : $x, langFile(OFFICE_WEB . "/desks/restore/lang/$lang.json"));
        $all = array_merge(...array_map(fn ($s) => $s['move'], array_values($r['states'])));
        same("ways ($lang): every word is there, no placeholder of ours left", [[], []], [$r['missing'], array_values(array_unique(preg_grep('/\{\w+\}|\bundefined\b|\bnull\b|\bNaN\b/', $all)))]);
        // per case: are the parts a) to e) open, folded or not there; which sentences stand there
        $part = fn (string $s, string $p): string => (bool) preg_grep("/^$p\\) /", $r['states'][$s]['move']) ? 'open' : ((bool) preg_grep("/^> $p\\) /", $r['states'][$s]['move']) ? 'folded' : '-');
        $says = fn (string $s, string $key): bool => (bool) array_filter($r['states'][$s]['move'], fn ($l) => str_starts_with(preg_replace('/^> /', '', $l), explode('{', (string) $w[$key])[0]));
        $open = fn (string $s, string $key): bool => in_array($w[$key], $r['states'][$s]['move'], true);
        same("ways ($lang): step 3 - Kopia off here: only a question to unfold; an old copy that is the only one, a copy, nothing known: open; the place only local: a) to c) for what is in Kopia, else nothing",
            ['alone' => ['folded', 'folded'], 'partner' => ['folded', 'folded'], 'asked' => ['folded', 'folded'], 'empty' => ['folded', 'folded'], 'older' => ['folded', 'folded'], 'kept' => ['open', 'open'], 'kept_partner' => ['folded', 'folded'],
             'on' => ['open', 'open'], 'local' => ['folded', '-'], 'local_only' => ['-', '-'], 'fresh' => ['open', 'open']],
            array_combine($k = ['alone', 'partner', 'asked', 'empty', 'older', 'kept', 'kept_partner', 'on', 'local', 'local_only', 'fresh'], array_map(fn ($s) => [$part($s, 'a'), $part($s, 'e')], $k)));
        same("ways ($lang): … «From Kopia you fetch it … before you install the office» only where its parts are open", ['alone' => false, 'partner' => false, 'older' => false, 'kept' => true, 'on' => true, 'local' => false, 'fresh' => true],
            array_combine($k = ['alone', 'partner', 'older', 'kept', 'on', 'local', 'fresh'], array_map(fn ($s) => $open($s, 'move.s3_kopia'), $k)));
        same("ways ($lang): … neither partner nor Kopia: he can't bring it back onto a new one; a partner that wasn't asked: not known, no alarm; one without the place: the alarm",
            ['alone' => [true, false], 'partner' => [false, false], 'asked' => [false, true], 'empty' => [true, false], 'older' => [false, false], 'kept' => [false, false], 'on' => [false, false], 'fresh' => [false, false]],
            array_combine($k = ['alone', 'partner', 'asked', 'empty', 'older', 'kept', 'on', 'fresh'], array_map(fn ($s) => [$says($s, 'move.s3_only_here'), (bool) array_filter($r['states'][$s]['move'], fn ($l) => $l === str_replace('{names}', 'Vault', (string) $w['move.s3_partner_unsure']))], $k)));
        same("ways ($lang): steps 5 and 6 speak of Kopia's paths, step 7 of what Kopia doesn't keep, only where something comes out of it", ['alone' => [false, false, false], 'partner' => [false, false, false], 'on' => [true, true, true], 'local' => [true, true, true], 'local_only' => [false, false, false]],
            array_combine($k = ['alone', 'partner', 'on', 'local', 'local_only'], array_map(fn ($s) => [$open($s, 'move.s5_path'), $says($s, 'move.s6_path'), $open($s, 'move.s7_acl')], $k)));
        check("ways ($lang): … a look from before this version: the flash archive is known from the settings", $says('older', 'move.s1_flash_tar') && !$says('older', 'move.s1_flash_unknown'));
        same("ways ($lang): … no copy of the backup place outside: step 1 doesn't promise the flash archive out of it", [false, false, true, true], array_map(fn ($s) => $says($s, 'move.s1_flash_tar'), ['alone', 'local_only', 'partner', 'on']));
        // step 5: the sentence and what follows it
        $row5 = fn (string $s, string $n): string => (string) (array_values(array_filter(preg_grep('/^- ' . $n . '\b/', $r['states'][$s]['move'])))[0] ?? '');
        same("ways ($lang): step 5 - «this is how they were set before» only where a setting follows; none known: that", [[true, false], [true, false], [false, true], [false, true]],
            array_map(fn ($s) => [$open($s, 'move.s5_shares'), $open($s, 'move.s5_shares_none')], ['alone', 'all_settings', 'no_settings', 'older']));
        $unknown = '- ' . str_replace('{name}', 'media', (string) $w['move.was_unknown']);
        check("ways ($lang): … a share without one among others says so itself, never a bare name", $row5('alone', 'media') === $unknown && $row5('alone', 'isos') !== '- isos' && $row5('all_settings', 'media') !== $unknown && $row5('no_settings', 'media') === '- media', $row5('alone', 'media'));
        // review 3, F8 - every desk its own work: what he can't bring back, and where more is said; never what is backed up, switched off or how to set it
        same("ways ($lang): … the place only local, no partner: the same sentence, once", [1, 1], array_map(fn ($s) => count(array_keys($r['states'][$s]['move'], $w['move.s3_only_here'], true)), ['local', 'local_only']));
        same("ways ($lang): … no flash outside (off, or only the boot pool's snapshots): that he can't bring it back", [true, true, false], array_map(fn ($s) => $open($s, 'move.s1_flash_off'), ['flash_off', 'flash_snap', 'on']));
        $bk = (array) langFile(OFFICE_WEB . "/desks/backup/lang/$lang.json");
        $own = array_filter(['setup.kopia_on'], fn ($k) => is_string($bk[$k] ?? null));
        $lane = [];
        foreach (['s1_flash_off', 's3_local_partner', 's3_never', 's3_off', 's3_only_here'] as $k) {
            foreach ($own as $o) {
                if (str_contains((string) $w["move.$k"], (string) $bk[$o])) { $lane[] = "$k: $o"; }
            }
            if ($k !== 's3_local_partner' && !preg_match('/Backups[iy]/', (string) $w["move.$k"])) { $lane[] = "$k: names no desk"; }
            if ($lang === 'en' && preg_match('/switched off|offsite|back(ed|s)? up\b|set up a|«/', (string) $w["move.$k"])) { $lane[] = "$k: Mr. Backupsy's work"; }
        }
        same("ways ($lang): … nothing of Mr. Backupsy's work in his sentences, only where his desk is", [], $lane);
    }
    $demo = (array) readJson(OFFICE_DIR . '/tests/ui/demo/restore.json');
    same('ways: the demo server has every share\'s setting (the pictures show the normal case)', [], array_values(array_diff(array_column($demo['shares'], 'name'), array_column(array_filter($demo['offsite']['shares'] ?? [], fn ($x) => $x['primary'] !== null), 'name'))));
    exec('rm -rf ' . escapeshellarg($tmp));
}

/**
 * The setup after a move (the restore tester, 2026-12-09, and the review of the same day): «local + offsite» at an app keeps
 * the «… mitsichern» box it showed ticked and takes its config folder into its own source, never the whole share (round 3's
 * open point, 2026-12-12); a server set up with one or two apps gets no proposal of mine on opening, a saved folder line
 * included; an old source the draft sends offsite again is never «old»; copies older than this server's first run are said
 * plainly.
 */
function testNewServerSetup(): void
{
    $tmp = hardeningTmp('nsetup');
    // this server's first run: while history.jsonl still holds every line
    $line = fn (string $run, int $started, string $result = 'ok') => json_encode(['run' => $run, 'started' => $started, 'finished' => $started + 60, 'result' => $result]);
    file_put_contents("$tmp/h.jsonl", implode("\n", [$line('20261209-0517', 300), $line('20261209-0505', 200), json_encode(['result' => 'skipped', 'time' => 100]), $line('20261210-0300', 900)]) . "\n");
    file_put_contents("$tmp/full.jsonl", str_repeat($line('20261209-0517', 300) . "\n", 200));
    // the second review (N2): a full history still names its oldest run (only «all» says it may not be the first); no run
    // yet is null — the page counts every copy older then, never as this server's own
    $first = function (string $f): array { $all = true; return [backupFirstRun($f, $all), $all]; };
    same('first run: the oldest run of the history, a skipped attempt never counts; a full history its oldest kept (not all); none: null',
        [[200, true], [300, false], [null, true]], [$first("$tmp/h.jsonl"), $first("$tmp/full.jsonl"), $first("$tmp/none.jsonl")]);
    // review 3: not the whole history on every look, only when the file changed (same time, size and inode: not read again)
    $was = (int) filemtime("$tmp/h.jsonl");
    $read = [$first("$tmp/h.jsonl")];
    file_put_contents("$tmp/h.jsonl", str_replace('"started":200', '"started":250', (string) file_get_contents("$tmp/h.jsonl")));
    touch("$tmp/h.jsonl", $was);
    $read[] = $first("$tmp/h.jsonl");
    touch("$tmp/h.jsonl", $was + 60);
    $read[] = $first("$tmp/h.jsonl");
    same('first run: an unchanged history isn\'t read again, a changed one is', [[200, true], [200, true], [250, true]], $read);
    check('first run: the lines the engine keeps are the agent\'s (UB_HISTORY_MAX)', str_contains((string) file_get_contents(OFFICE_DIR . '/backup/lib/common.sh'), 'UB_HISTORY_MAX=' . BACKUP_HISTORY_KEPT . "\n"));
    $node = testsNode();
    if ($node === '') {
        check('setup after a move: node is missing here - skipped', true);
        exec('rm -rf ' . escapeshellarg($tmp));
        return;
    }
    $sh = fn (string $name, array $more = []) => $more + ['name' => $name, 'exists' => true, 'why' => 'previous', 'method' => 'snap', 'gb' => 1, 'folders' => [], 'waiting' => [], 'notes' => [], 'children' => []];
    $ct = fn (string $name, array $binds, string $why = 'writes') => ['name' => $name, 'image' => "some/$name", 'why' => $why, 'previous' => true, 'running' => true, 'media' => '', 'kopia' => false, 'volumes' => [],
        'binds' => array_map(fn ($b) => ['share' => explode('/', $b, 2)[0], 'path' => explode('/', $b, 2)[1] ?? '', 'rw' => true], $binds)];
    $src = fn (string $kind, string $name, string $path, string $newest = '2026-12-08T02:14:07.512839104Z') => ['state' => 'orphan', 'source' => "root@kopia:/uso/$path", 'path' => "/uso/$path",
        'kind' => $kind, 'name' => $name, 'why' => 'not_offsite', 'snapshots' => 3, 'bytes' => 10, 'newest' => $newest];
    // a server set up with two apps in appdata (no home by three apps): one with a source of its package alone, one local;
    // Unraid names appdata the place for app configs (app_share) — what the reverted change 2 made a home
    $saved = ['kopia|enabled' => 'yes', 'kopia|container' => 'kopia', 'general|dumps_share' => 'UnraidSecretaryOffice', 'flash|mode' => 'tar', 'zfs|retention' => '7 4 3',
        'docker|known' => ['db', 'web'], 'docker|no_stop' => [], 'docker|skip' => [], 'share|appdata|mode' => 'snapshot', 'share|appdata|kopia_ignore' => [],
        'share|Media|mode' => 'snapshot', 'share|Media|kopia_ignore' => [], 'share|UnraidSecretaryOffice|mode' => 'kopia', 'share|UnraidSecretaryOffice|kopia_ignore' => [], 'app|db|kopia' => 'yes'];
    $plan = ['time' => 1000, 'have_settings' => true, 'mount_root' => '/mnt/addons/UnraidSecretaryOffice/snapshots', 'P' => $saved, 'O' => $saved,
        'shares' => [$sh('appdata', ['app_share' => ['docker'], 'folders' => [['dir' => 'db', 'container' => 'db'], ['dir' => 'web', 'container' => 'web']]]), $sh('Media'), $sh('UnraidSecretaryOffice')],
        'containers' => [$ct('db', ['appdata/db', 'Media/movies']), $ct('web', ['appdata/web', 'Media/movies'])], 'vms' => [],
        'databases' => [], 'nextcloud' => [], 'missing_databases' => [], 'bases' => [['name' => 'cache', 'fs' => 'zfs', 'kind' => 'pool']], 'flash' => ['dataset' => '', 'fs' => 'vfat'],
        'kopia' => ['container' => 'kopia', 'candidates' => ['kopia'], 'problem' => null, 'identity' => 'root@kopia', 'mappings' => [],
                    'sources' => [$src('app', 'web', '.apps/web'), $src('share', 'appdata', 'appdata', '2026-12-10T03:00:00.512839104Z')]]];
    // a new server, the tester's: nothing set up, both apps back, Kopia connected to the old repository
    $fresh = $plan;
    $fresh['have_settings'] = false;
    $fresh['O'] = [];
    $fresh['P'] = array_diff_key($saved, ['app|db|kopia' => 1, 'docker|known' => 1]);
    // the same server whose app db already keeps its config folder in its own source (a folder line saved here)
    $lined = $plan;
    $lined['P']['app|db|folder'] = $lined['O']['app|db|folder'] = ['appdata/db'];
    file_put_contents("$tmp/lined.json", json_encode($lined));
    file_put_contents("$tmp/set.json", json_encode($plan));
    file_put_contents("$tmp/fresh.json", json_encode($fresh));
    file_put_contents("$tmp/t.js", <<<'JS'
const fs = require('fs');
globalThis.OFFICE_DESK_TESTS = {};
const T = (k, p) => k + (p ? ' ' + JSON.stringify(p) : '');
const el = (tag, cls, text) => ({ tag, className: cls || '', textContent: text == null ? '' : String(text), children: [], dataset: {}, style: {},
  appendChild(c) { this.children.push(c); return c; }, append(...c) { this.children.push(...c); }, setAttribute() {}, focus() {} });
let dialog = null;
globalThis.Office = { scope: () => T, t: T, el, fmt: { size: (b) => b + ' B', relative: () => 'now', date: (t) => 'D' + t, duration: (s) => s + ' s' },
  desk: () => {}, places: () => {}, placesFrom: () => {}, placesTook: () => {}, selbar: () => {}, has: () => false, store: () => null, storeJson: () => null, agent: { running: true },
  keepInPlace: () => {}, dialog: (o) => { dialog = { ...o, buttons: (o.buttons || []).map((x) => ({ ...x, textContent: x.text, focus() {} })) }; return dialog; } };
(0, eval)(fs.readFileSync(process.argv[2], 'utf8'));
const b = OFFICE_DESK_TESTS.backup;
const S = b.setup;
const read = (i) => JSON.parse(fs.readFileSync(process.argv[i], 'utf8'));
const out = {};
const db = () => S.model.apps.find((a) => a.name === 'db');
// a set-up server, opened: the proposal is what is saved
S.plan = read(3);
b.setupDraftFromPlan();
out.mine = b.setupSplit().mine;
out.setFolder = S.draft['app|db|folder'] ?? [];
out.setShare = S.draft['share|appdata|mode'];
// … «local + offsite» at its local app: appdata's box (Unraid's place for app configs) held, Media's not (N1: never offsite unasked)
const web = () => S.model.apps.find((a) => a.name === 'web');
b.levelPick('app:ct:web', null, null, 'appdata').children.find((x) => x.textContent === 'setup.level.2').onclick();
out.setRaised = [b.depTicked(web(), 'appdata', S.plan), b.depTicked(web(), 'Media', S.plan), S.draft['share|appdata|mode'], S.draft['share|Media|mode'],
  S.draft['app|web|folder'] ?? [], S.draft['share|appdata|kopia_ignore'] ?? []];
// a folder line saved here: opened, no proposal (the folder stays in its own source); lowered to «local», the line goes
S.plan = read(5);
b.setupDraftFromPlan();
out.lined = [b.setupSplit().mine, S.draft['app|db|folder'] ?? [], S.draft['share|appdata|mode'], b.depTicked(db(), 'appdata', S.plan)];
b.levelPick('app:ct:db', null, null, 'appdata').children.find((x) => x.textContent === 'setup.level.1').onclick();
out.linedLow = [S.draft['app|db|folder'] ?? [], S.draft['app|db|kopia'] ?? null, S.draft['share|appdata|mode']];
// the tester's new server: the app at «local», its box «also back up appdata» shown ticked (appdata goes as far)
S.plan = read(4);
b.setupDraftFromPlan();
out.before = [S.levels['app:ct:db'], b.depTicked(db(), 'appdata', S.plan), b.depTicked(db(), 'Media', S.plan)];
const pick = b.levelPick('app:ct:db', null, null, 'appdata');
pick.children.find((x) => x.textContent === 'setup.level.2').onclick();
out.after = [S.levels['app:ct:db'], b.depTicked(db(), 'appdata', S.plan), S.draft['share|appdata|mode'], S.draft['app|db|kopia'] ?? null,
  b.depTicked(db(), 'Media', S.plan), S.draft['share|Media|mode'], S.draft['app|db|folder'] ?? []];
// its box unticked by hand: the folder leaves its source again, appdata stays; ticked again at «offsite»: the folder, not appdata
const appdataDep = (a) => a.deps.find((d) => d.share === 'appdata');
const row = { tag: 'div' };
b.depClick(db(), 'appdata', false, null, S.plan, row);
out.unticked = [b.depTicked(db(), 'appdata', S.plan), S.draft['app|db|folder'] ?? [], S.draft['share|appdata|mode']];
b.depClick(db(), 'appdata', true, null, S.plan, row);
out.reticked = [b.depTicked(db(), 'appdata', S.plan), S.draft['app|db|folder'] ?? [], S.draft['share|appdata|mode'], !!appdataDep(db())];
// a source the draft sends offsite again is never old, nor offered for deleting; set back, it is
out.old = b.oldSources(S.plan).map((o) => o.name);
out.offered = b.orphansOffered(b.oldSources(S.plan));
// appdata chosen offsite by hand (step 3): it goes on under its old source, so it is never old, nor in the dialog below
S.draft['share|appdata|mode'] = 'kopia';
out.oldTaken = b.oldSources(S.plan).map((o) => o.name);
// the delete dialog after the first Apply: copies older than this server's first run apart, said plainly
S.plan.have_settings = true;
// Kopia's times carry nanoseconds: a browser that parses only milliseconds (as kopiaWhen() expects) must still sort them
const parse = Date.parse;
Date.parse = (x) => (/\.\d{4,}/.test(String(x)) ? NaN : parse(x));
const first = Date.parse('2026-12-09T05:05:00Z') / 1000;
const gone = { state: 'orphan', source: 'root@kopia:/uso/old', path: '/uso/old', kind: 'share', name: 'old', why: 'gone', snapshots: 1, bytes: 1, newest: '2026-12-10T03:00:00.123456789Z' };
const lines = () => dialog.body.children.map((n) => (n.className === 'bk-orphans-list' ? 'list:' + n.children.map((l) => l.title).join(',') : n.className + ':' + n.textContent.split(' ')[0]));
const pickWith = (st, n) => { b.setState(st); b.orphansPick({ started: n, sources: [...S.plan.kopia.sources.map((o) => ({ ...o })), { ...gone }] }); return lines(); };
out.dialog = pickWith({ first_run: first, first_run_all: true }, 1);
// no run of this server yet (the first Apply made, the first run not ended): every copy older, warned
out.dialogNone = pickWith({ first_run: null, first_run_all: true }, 2);
// a history longer than the engine keeps: older than its oldest run kept, said so; a newer one as before
out.dialogKept = pickWith({ first_run: first, first_run_all: false }, 3);
Date.parse = parse;
// a new server's rows (round 2 of the move page): the old source going on, with its last copy and the size here, «not back
// yet?» under half; one left local «Offsite on <server> …» with «As before», never chosen unasked
S.plan = read(4);
S.plan.have_settings = false;
b.setupDraftFromPlan();
const text = (n) => (n ? [n.textContent, ...(n.children || []).filter((c) => typeof c === 'object').map(text)].join(' ') : '');
const kids = (n) => (n ? n.children.filter((c) => typeof c === 'object').map((c) => c.className + ':' + c.textContent.split(' ')[0]) : null);
b.setState({ packages: { found: true, from: 'packages', apps: [{}], vms: [], host: 'Tower' } });
out.rows = [text(b.oldLine('app', 'db', null, () => {})), kids(b.oldLine('share', 'Media', 1, () => {}))];
const webSrc = S.plan.kopia.sources.find((o) => o.name === 'web');
webSrc.bytes = 4000;
out.rowWeb = kids(b.oldLine('app', 'web', 1000, () => {}));
out.rowWebBack = kids(b.oldLine('app', 'web', 3000, () => {}));
webSrc.bytes = undefined;
const appSrc = S.plan.kopia.sources.find((o) => o.name === 'appdata');
out.rowShare = kids(b.oldLine('share', 'appdata', 5, () => {}));
b.oldRaise('app:ct:web');
b.setupDerive();
out.asBefore = [S.levels['app:ct:web'], S.draft['app|web|kopia'] ?? null, S.draft['app|web|folder'] ?? [], S.draft['share|appdata|mode'], b.sourceTakenOver(webSrc)];
out.rowWebOn = text(b.oldLine('app', 'web', null, () => {}));
webSrc.bytes = 4000;
out.notBack = [kids(b.oldLine('app', 'web', 1000, () => {})), kids(b.oldLine('app', 'web', 3000, () => {})), kids(b.oldLine('app', 'web', null, () => {}))];
webSrc.bytes = undefined;
out.noSettings = [b.oldSourceOf('share', 'appdata') === appSrc];
// after the first Apply (review 3, F2): said as long as the source's newest copy is older than this server's first run
S.plan.have_settings = true;
const said = (st) => { b.setState(st); return [!!b.oldSourceOf('app', 'web'), !!b.oldSourceOf('share', 'appdata')]; };
out.applied = [said({ first_run: null }), said({ first_run: first, first_run_all: true }), said({ first_run: Date.parse('2026-12-01T00:00:00Z') / 1000, first_run_all: true }), said(null), said({ first_run: first, first_run_all: false })];
b.setState({ first_run: null });
webSrc.bytes = 4000;
out.appliedRow = [text(b.oldLine('app', 'web', null, () => {})), kids(b.oldLine('app', 'web', 1000, () => {}))];
webSrc.bytes = undefined;
// an «active» one (the engine's proposal for a new server already has the share at offsite): said the same
appSrc.state = 'active';
out.active = [b.oldSourceOf('share', 'appdata') === appSrc, kids(b.oldLine('share', 'appdata', 5, () => {}))];
// the flash (F3): nothing set up here and an old _flash - the draft starts at the archive, «As before» takes the snapshot
const fl = read(4);
fl.P['flash|mode'] = 'snapshot';
fl.flash = { dataset: 'boot/flash', fs: 'zfs' };
const flashAt = (state, more) => {
  S.plan = JSON.parse(JSON.stringify({ ...fl, ...more }));
  if (state) S.plan.kopia.sources.push({ state, source: 'root@kopia:/uso/_flash', kind: 'flash', name: '_flash', newest: '2026-12-08T02:14:07Z', bytes: 9 });
  b.setupDraftFromPlan();
  return [S.draft['flash|mode'], kids(b.oldLine('flash', '_flash', undefined, () => {}))];
};
out.flash = [flashAt('active'), flashAt('orphan'), flashAt(null), flashAt('active', { have_settings: true })];
S.draft['flash|mode'] = 'snapshot';
out.flashOn = text(b.oldLine('flash', '_flash', undefined, () => {}));
S.plan = read(4);
// Kopia's container path on a new server (the tester of 1.99.8): the old sources' one proposed, never mount_root → mount_root
const kp = JSON.parse(JSON.stringify(read(4)));
kp.kopia.sources.push({ state: 'foreign', source: 'anna@laptop:/home/anna/Bilder' }, { state: 'gone', source: 'root@kopia:/uso/.vms/Win 11' });
const main = (target) => [{ source: '/mnt/addons/UnraidSecretaryOffice/snapshots', target, rw: false, propagation: 'rslave', main: true }];
kp.kopia.mappings = main('/mnt/addons/UnraidSecretaryOffice/snapshots');
out.kroot = [b.kopiaOldRoot(kp), b.kopiaProblemText('no_mapping', 'kopia', kp), b.kopiaRootMismatch(kp)];
kp.kopia.mappings = main('/uso/');
out.kroot.push(b.kopiaRootMismatch(kp));
kp.kopia.mappings = main('/mnt/addons/UnraidSecretaryOffice/snapshots');
kp.have_settings = true;
out.kroot.push(b.kopiaRootMismatch(kp), b.kopiaProblemText('propagation', 'kopia', kp));
// the user's own sources say nothing about it (review 3, F1), however many
kp.kopia.sources.push(...['photos', 'docs', 'music', 'x'].map((n) => ({ state: 'orphan', source: 'root@kopia:/source/' + n })));
out.kroot3 = [b.kopiaOldRoot(kp)];
kp.kopia.sources = kp.kopia.sources.filter((o) => o.source.includes(':/source/'));
out.kroot3.push(b.kopiaOldRoot(kp), b.kopiaProblemText('no_mapping', 'kopia', kp));
kp.kopia.sources = [{ state: 'foreign', source: 'anna@laptop:/home/anna/Bilder' }];
out.kroot.push(b.kopiaOldRoot(kp), b.kopiaProblemText('no_mapping', 'kopia', kp));
// engine 2.87.4: the plan says the old sources' path itself - a missing mapping lists no sources (the engine asks Kopia anyway)
kp.have_settings = false;
kp.kopia.sources = [];
kp.kopia.old_root = '/old root';
out.kroot2 = [b.kopiaOldRoot(kp), b.kopiaProblemText('no_mapping', 'kopia', kp), b.kopiaRootMismatch(kp)];
kp.kopia.old_root = 'not/a path';
out.kroot2.push(b.kopiaOldRoot(kp));
// the engine looked and found none that is the office's: final, whatever the list shows
kp.kopia.old_root = null;
kp.kopia.sources = [{ state: 'orphan', source: 'root@kopia:/uso/.apps/web' }];
out.kroot2.push(b.kopiaOldRoot(kp));
// an app's own source without a folder: its package goes offsite, never «offsite» as if its data did
out.chips = [b.itemChip({ kind: 'app', name: 'db', folders: [], last: { ok: true, time: 5 } }), b.itemChip({ kind: 'app', name: 'db', folders: ['appdata/db'], last: { ok: true, time: 5 } }),
  b.itemChip({ kind: 'app', name: 'db', folders: [], last: null }), b.itemChip({ kind: 'vm', name: 'v', folders: [], last: { ok: true, time: 5 } })].map((c) => [c.textContent, c.title]);
console.log(JSON.stringify(out));
JS);
    $raw = (string) shell_exec(escapeshellarg($node) . ' ' . escapeshellarg("$tmp/t.js") . ' ' . escapeshellarg(OFFICE_WEB . '/desks/backup/desk.js') . ' '
        . escapeshellarg("$tmp/set.json") . ' ' . escapeshellarg("$tmp/fresh.json") . ' ' . escapeshellarg("$tmp/lined.json") . ' 2>&1');
    $r = json_decode($raw, true);
    check('setup after a move: ran under node', is_array($r), $raw);
    if (!is_array($r)) {
        exec('rm -rf ' . escapeshellarg($tmp));
        return;
    }
    same('set up with two apps in appdata: opened, no proposal of mine - no folder line for the app, appdata as it was', [[], [], 'snapshot'], [$r['mine'], $r['setFolder'], $r['setShare']]);
    same('«local + offsite» at an app: the box «also back up appdata» it showed ticked stays ticked, its folder goes into its own source and appdata stays local (never the whole share); Media\'s box (ticked at «local») does not, Media stays local',
        [[1, true, true], [2, true, 'snapshot', 'yes', false, 'snapshot', ['appdata/db']]], [$r['before'], $r['after']]);
    same('its box unticked by hand: the folder leaves its source, appdata stays; ticked again at «offsite»: the folder again, never appdata',
        [[false, [], 'snapshot'], [true, ['appdata/db'], 'snapshot', true]], [$r['unticked'], $r['reticked']]);
    same('set up: «local + offsite» at its local app takes only its folder from appdata (Unraid\'s place for app configs), never Media\'s box: appdata and Media stay local, no ignore rule',
        [true, false, 'snapshot', 'snapshot', ['appdata/web'], []], $r['setRaised']);
    same('set up with a folder line saved: opened, no proposal of mine - the folder stays in its own source, appdata as it was; lowered to «local», the line goes',
        [[[], ['appdata/db'], 'snapshot', true], [[], null, 'snapshot']], [$r['lined'], $r['linedLow']]);
    same('new server rows: an app with no old source - no line; a share without one - none; the app web left local: «Offsite on Tower», its source and last copy, «As before»',
        ['', null], $r['rows']);
    same('new server rows: … its old copy far bigger than what is here: still only «Offsite on …» while it stays local (the warning is for one going on)',
        [':setup.old.was', 'btn small plain:setup.old.as_before'], [$r['rowWeb'][0] ?? null, $r['rowWeb'][1] ?? null]);
    same('new server rows: the share appdata left local - «Offsite on Tower» with «As before»', [':setup.old.was', 'btn small plain:setup.old.as_before'], [$r['rowShare'][0] ?? null, $r['rowShare'][1] ?? null]);
    same('new server rows: «As before» at the app web - offsite, its own source with its folder (never appdata whole), going on under the old source',
        [2, 'yes', ['appdata/web'], 'snapshot', true], $r['asBefore']);
    check('new server rows: … then the row says it continues the old source, with its last copy', str_starts_with($r['rowWebOn'], ' setup.old.goes_on {"source":"root@kopia:/uso/.apps/web","when":"D'), $r['rowWebOn']);
    same('new server rows: going on with far less here than in its last copy - «not back yet?»; half or more, or the size here unknown - none',
        [[':setup.old.goes_on_size', 'chip warn:setup.old.not_back'], [':setup.old.goes_on_size'], [':setup.old.goes_on_size']], $r['notBack']);
    check('new server rows: … the app\'s size here is not known: said', str_ends_with(trim($r['rowWebOn']), 'setup.old.here_unknown'), $r['rowWebOn']);
    same('new server rows: no settings here - every old source', [true], $r['noSettings']);
    same('new server rows: after the first Apply (F2) - as long as the newest copy is older than this server\'s first run: no run yet both, then the app\'s alone (the share has a copy of this server), a server older than both none; in doubt none, by the rule of fromOldServer() (review 4, finding 6) - an agent that doesn\'t say, a history that dropped its oldest runs',
        [[true, true], [true, false], [false, false], [false, false], [false, false]], $r['applied'] ?? null);
    same('new server rows: … in the same words, «not back yet?» too', [true, [':setup.old.goes_on_size', 'chip warn:setup.old.not_back']],
        [str_starts_with(trim($r['appliedRow'][0] ?? ''), 'setup.old.goes_on_size {"source":"root@kopia:/uso/.apps/web"'), $r['appliedRow'][1] ?? null], json_encode($r['appliedRow'] ?? null));
    same('new server rows: a source the engine\'s proposal already continues («active», a fresh plan\'s offsite share) - said the same', [true, [':setup.old.was_unknown', 'btn small plain:setup.old.as_before']], $r['active'] ?? null);
    same('new server rows: the flash with an old _flash (F3) - nothing set up: the draft starts at the archive, «As before» offered; without one the snapshot as proposed; set up: as saved',
        [['tar', [':setup.old.was_unknown', 'btn small plain:setup.old.as_before']], ['tar', [':setup.old.was_unknown', 'btn small plain:setup.old.as_before']], ['snapshot', null], ['snapshot', [':setup.old.goes_on_size']]], $r['flash'] ?? null);
    check('new server rows: … taken, it says what goes on (no word of a size here)', str_starts_with(trim($r['flashOn'] ?? ''), 'setup.old.goes_on_size') && !str_contains($r['flashOn'] ?? '', 'setup.old.here'), $r['flashOn'] ?? '');
    $mr = '/mnt/addons/UnraidSecretaryOffice/snapshots';
    same('new server: Kopia\'s container path (F1) - the user\'s own sources (four under /source) never count, alone: no advice',
        ['/uso', null, 'setup.k_problem.no_mapping {"name":"kopia","root":"' . $mr . '"}'], $r['kroot3'] ?? null);
    same('Kopia\'s container path: the old sources\' (/uso) proposed for a missing mapping; a mapping under another one said on a server never set up, '
        . 'not under the same (a trailing slash is the same) nor once set up here; another identity\'s sources never count',
        ['/uso', 'setup.k_problem.no_mapping_old {"name":"kopia","root":"' . $mr . '","old":"/uso"}', ['now' => $mr, 'old' => '/uso', 'host' => $mr], null, null,
         'setup.k_problem.propagation {"name":"kopia","root":"' . $mr . '"}', null, 'setup.k_problem.no_mapping {"name":"kopia","root":"' . $mr . '"}'], $r['kroot']);
    same('Kopia\'s container path (engine 2.87.4): the plan\'s old_root counts without any source listed - proposed for a missing mapping, said against another; one that is no path is none',
        ['/old root', 'setup.k_problem.no_mapping_old {"name":"kopia","root":"' . $mr . '","old":"/old root"}', ['now' => $mr, 'old' => '/old root', 'host' => $mr], null, null], $r['kroot2'] ?? null);
    same('old sources: the old appdata source is no longer continued by one app (old, apart, never offered before the first Apply); the app web left local is old too',
        [['web', 'appdata'], false], [$r['old'], $r['offered']]);
    same('old sources: appdata chosen offsite by hand goes on under its old source - never old', ['web'], $r['oldTaken']);
    same('delete dialog: a copy older than this server\'s first run apart, said plainly first; a newer one as before; appdata offsite again (by hand) not at all',
        ['p:setup.orphans.intro', 'bk-orphans-head:setup.orphans.before_head', 'callout warn:setup.orphans.before_warn', 'list:root@kopia:/uso/.apps/web',
         'bk-orphans-head:setup.orphans.gone_head', 'list:root@kopia:/uso/old', 'callout warn:setup.orphans.warn'],
        array_values(array_map(fn ($x) => str_starts_with($x, ':') ? 'p' . $x : $x, $r['dialog'])));
    $p = fn (array $l) => array_values(array_map(fn ($x) => str_starts_with($x, ':') ? 'p' . $x : $x, $l));
    same('delete dialog: no run of this server yet - every copy older, apart and warned (never as this server\'s own)',
        ['p:setup.orphans.intro', 'bk-orphans-head:setup.orphans.before_head', 'callout warn:setup.orphans.before_warn', 'list:root@kopia:/uso/.apps/web,root@kopia:/uso/old',
         'callout warn:setup.orphans.warn'], $p($r['dialogNone']));
    same('delete dialog: a history longer than kept - older than its oldest run kept, apart and said so; a newer one as before',
        ['p:setup.orphans.intro', 'bk-orphans-head:setup.orphans.before_head_kept', 'callout warn:setup.orphans.before_warn', 'list:root@kopia:/uso/.apps/web',
         'bk-orphans-head:setup.orphans.gone_head', 'list:root@kopia:/uso/old', 'callout warn:setup.orphans.warn'], $p($r['dialogKept']));
    same('item chip: an app\'s own source without a folder is «package offsite»; with one, or a VM, «offsite»',
        [['item.chip_pkg {"when":"now"}', 'item.chip_hint_pkg {"path":".apps/db"}'], ['item.chip {"when":"now"}', 'item.chip_hint {"path":".apps/db"}'],
         ['item.chip_never_pkg', 'item.chip_hint_pkg {"path":".apps/db"}'], ['item.chip {"when":"now"}', 'item.chip_hint {"path":".vms/v"}']], $r['chips']);
    exec('rm -rf ' . escapeshellarg($tmp));
}

/** Mr. Restori after the first backups on a new server: what an own source holds, his look after a run, he comes alone */
function testNewServerAfterRun(): void
{
    $f = fn (string $p) => ['path' => "/mnt/user/$p"];
    same('own source: the folders its folder lines don\'t hold - none; one below a line; a line naming another; no lines at all',
        [[], [], [$f('appdata/db')], [$f('appdata/db'), $f('data/x')]],
        [rsOwnLeftOut([$f('appdata/db')], ['appdata/db']), rsOwnLeftOut([$f('appdata/db/sub')], ['/appdata/db/']), rsOwnLeftOut([$f('appdata/db')], ['appdata/dbx']),
         rsOwnLeftOut([$f('appdata/db'), $f('data/x')], [])]);
    $src = (string) file_get_contents(OFFICE_DIR . '/agent/desks/restore.php');
    // Plex: its appdata folder in its own source, the media it binds not (the review of 2026-12-09, H2)
    $cov = fn (array $folders, array $lines): array => array_intersect_key(rsOwnCovers($folders, $lines), ['covers' => 1, 'holds' => 1]);
    same('own source: all its folders, some of them (Plex: appdata, not the media), only its package (no line holds one)',
        [['covers' => 'all', 'holds' => ['appdata/plex']], ['covers' => 'some', 'holds' => ['appdata/plex']], ['covers' => 'package', 'holds' => []]],
        [$cov([$f('appdata/plex')], ['appdata/plex']), $cov([$f('appdata/plex'), $f('Media/Movies')], ['appdata/plex']), $cov([$f('appdata/plex')], [])]);
    check('own source: Restori\'s look says it so (its folders left out go by their shares)', str_contains($src, "= rsOwnCovers(\$folders, (array) (\$settings[\"\$kind|\$name\"]['folder'] ?? []));")
        && str_contains($src, "'own' => true, 'covers' => \$covers, 'holds' => \$holds,"));
    $paths = (string) file_get_contents(OFFICE_DIR . '/agent/desks/restore-paths.php');
    check('own source: its package\'s versions come from it whatever it holds', str_contains($paths, "['all', 'some', 'package']"));
    $rdesk = (string) file_get_contents(OFFICE_WEB . '/desks/restore/desk.js');
    check('own source: «Restore…» for it whatever it holds (4051377a); its folders named where it holds some',
        str_contains($rdesk, "if (kopia().restore && (s.own || s.covers !== 'package')) {") && str_contains($rdesk, "x.covers === 'some' ? 'kg.own_note_some'")
        && str_contains($rdesk, "some ? 'some' :"));
    $bad = [];
    foreach (['en', 'de', 'it', 'fr', 'es'] as $lang) {
        $l = json_decode((string) file_get_contents(OFFICE_WEB . "/desks/restore/lang/$lang.json"), true);
        foreach (['kp.covers_own_package', 'chip.kopia_hint_own_package', 'kg.own_note_package'] as $k) {
            if (preg_match('/not all|nicht alle|non tutte|pas tous|no todas/u', (string) ($l[$k] ?? ''))) { $bad[] = "$lang $k"; }
        }
        foreach (['kp.covers_some', 'chip.kopia_hint_some', 'kg.own_note_some'] as $k) {
            if (!str_contains((string) ($l[$k] ?? ''), '{list}')) { $bad[] = "$lang $k"; }
        }
    }
    same('own source: only its package is never «not all its folders»; some of them are named ({list}), in every language', [], $bad);

    // his look after a run or an Apply: only marked outdated in the tick, the page's next look takes it anew
    $tmp = hardeningTmp('afterrun');
    @mkdir("$tmp/ub/state", 0700, true);
    file_put_contents("$tmp/staff.json", '{"hired":["restore"]}');
    $fresh = function (int $t) use ($tmp) { $GLOBALS['rs']['state'] = ['time' => $t]; file_put_contents("$tmp/restore.json", json_encode(['time' => $t])); };
    $held = false;
    $hired = true;
    $asleep = false;
    $asked = 0;
    $h = ['data' => "$tmp/ub", 'state_file' => "$tmp/restore.json", 'staff' => "$tmp/staff.json", 'held' => function () use (&$held) { return $held; },
          'hired' => function () use (&$hired, &$asked) { $asked++; return $hired; }, 'asleep' => function () use (&$asleep) { return $asleep; }];
    $was = [$GLOBALS['rs']['run_memo'] ?? null, $GLOBALS['rs']['state'] ?? null];
    unset($GLOBALS['rs']['run_memo']);
    $fresh(1);
    $ticks = function (float $from, float $to) use ($h): int { $k = 0; for ($t = $from; $t <= $to; $t += 1.0) { $k += rsRunTick($t, $h) ? 1 : 0; } return $k; };
    $a = [$ticks(100, 160)];
    file_put_contents("$tmp/ub/state/last-run.json", '{"finished":1}');
    $a[] = $ticks(161, 200);
    $a[] = !empty(json_decode((string) file_get_contents("$tmp/restore.json"), true)['outdated']);
    file_put_contents("$tmp/ub/settings.ini", "[kopia]\n");
    $a[] = $ticks(201, 260);                                   // still outdated, the setup applied too: never marked twice
    $fresh(2);
    $held = true;
    file_put_contents("$tmp/ub/settings.ini", "[kopia]\nenabled = yes\n");
    $a[] = $ticks(261, 330);
    $held = false;
    $a[] = $ticks(331, 370);
    $fresh(3);
    $asleep = true;
    file_put_contents("$tmp/ub/state/last-run.json", '{"finished":22}');      // another size: the same second, the same inode
    $a[] = $ticks(371, 430);
    $asleep = false;
    $a[] = $ticks(431, 470);
    $fresh(4);
    $hired = false;
    file_put_contents("$tmp/staff.json", '{"hired":[]}');
    file_put_contents("$tmp/ub/state/last-run.json", '{"finished":333}');
    $a[] = $ticks(471, 530);
    same('after a run: nothing changes - none; a run ended - marked once within 30 s, outdated, never twice; the setup applying - none until its lock is free; '
        . 'the disk asleep - none, awake - marked; not hired - none',
        [0, 1, true, 0, 0, 1, 0, 1, 0], $a);
    check('after a run: hired read again only when staff.json changed (twice, not every tick)', $asked === 2, "asked $asked");
    [$GLOBALS['rs']['run_memo'], $GLOBALS['rs']['state']] = $was;
    $api = (string) file_get_contents(OFFICE_DIR . '/src/api.php');
    check('after a run: a state marked outdated is stale for the page - its next look takes it anew', str_contains($api, "|| !empty(\$s['outdated']) ||"));
    check('after a run: the tick never looks itself (no rsScan in rsRunTick)', preg_match('/function rsRunTick\(.*?\n\}/s', $src, $m) && !str_contains($m[0], 'rsScan('));
    $tickOf = preg_match("/'tick'\s*=> function \(\): void \{.*?\n    \}/s", $src, $m) ? $m[0] : '';
    check('after a run: in his tick', (bool) preg_match('/^\s+rsRunTick\(\);/m', $tickOf));
    exec('rm -rf ' . escapeshellarg($tmp));

    // he comes alone where the packages were fetched and Mr. Backupsy was never set up here
    $fit = fn (array $state, string $from) => rsFit($state, [], [], ['zfs' => ['cache'], 'btrfs' => []], ['share' => 'UnraidSecretaryOffice', 'from' => $from]);
    same('fit: packages fetched, never set up - his look not taken yet: «found», alone; taken: the packages, alone; set up: with Mr. Backupsy as before',
        [['found', ['alone' => true]], ['packages', ['n' => 1, 'alone' => true]], ['packages', ['n' => 1]]],
        array_map(fn ($x) => [$x['why'], $x['params']], [$fit(['apps' => []], 'packages'), $fit(['apps' => [['id' => 'a']]], 'packages'), $fit(['apps' => [['id' => 'a']]], 'settings')]));
    $node = testsNode();
    if ($node === '') {
        check('fit: node is missing here - skipped', true);
        return;
    }
    $tmp = hardeningTmp('alone');
    file_put_contents("$tmp/t.js", <<<'JS'
const fs = require('fs');
globalThis.OFFICE_DESK_TESTS = {};
const T = (k, p) => k + (p ? ' ' + JSON.stringify(p) : '');
const desks = new Map([['backup', { id: 'backup' }], ['restore', { id: 'restore', with: 'backup' }]]);
globalThis.document = { currentScript: null };
const any = new Proxy(function () {}, { get: (t, k) => (k === Symbol.toPrimitive ? () => '' : any), apply: () => any });
globalThis.Office = new Proxy({ scope: () => T, t: T, el: () => ({}), desks, has: () => false, agent: { running: true } }, { get: (t, k) => (k in t ? t[k] : any) });
(0, eval)(fs.readFileSync(process.argv[2], 'utf8'));
const c = OFFICE_DESK_TESTS.caretaker;
const of = (params) => {
  c.setState({ staff: { backup: { ok: true, why: 'yes' }, restore: { ok: true, why: 'found', params } } });
  const x = c.staff().find((s) => s.id === 'restore');
  const w = c.colleague(x);
  return w ? w.id : null;
};
console.log(JSON.stringify([of({ alone: true }), of({}), of(undefined)]));
JS);
    $raw = (string) shell_exec(escapeshellarg($node) . ' ' . escapeshellarg("$tmp/t.js") . ' ' . escapeshellarg(OFFICE_WEB . '/desks/caretaker/desk.js') . ' 2>&1');
    same('hire: Mr. Restori who comes alone is hired alone; otherwise with Mr. Backupsy as before', [null, 'backup', 'backup'], json_decode($raw, true), $raw);
    exec('rm -rf ' . escapeshellarg($tmp));
}

/**
 * Kopia's ⟦Container Path⟧ in the engine's and the Team Lead's words (engine 2.87.4; the tester of 1.99.8: «e.g. /uso» and
 * «map it as {path} → {path}» on a new server whose repository's sources were made under /uso): the mapping's own, else the
 * repository's old sources' (the plan's old_root), else /uso
 */
function testNewServerKopiaPath(): void
{
    $tmp = sys_get_temp_dir() . '/office-tests-nskp-' . getmypid();
    exec('rm -rf ' . escapeshellarg($tmp));
    @mkdir("$tmp/state", 0700, true);
    $none = backupKopiaContainerPath(null, $tmp);
    file_put_contents("$tmp/state/setup-plan.json", json_encode(['kopia' => ['old_root' => '/old root']]));
    $plan = [backupKopiaContainerPath(null, $tmp), backupKopiaContainerPath(['Destination' => '/uso/', 'Source' => '/x'], $tmp), backupKopiaContainerPath(['Destination' => ''], $tmp)];
    file_put_contents("$tmp/state/setup-plan.json", json_encode(['kopia' => ['old_root' => "bad\npath"]]));
    $bad = backupKopiaContainerPath(null, $tmp);
    same('Kopia path (check): none known - /uso; the plan\'s old sources\' path; the mapping\'s own first (its access mode is what\'s wrong); a path that is none never counts',
        ['/uso', ['/old root', '/uso', '/old root'], '/uso'], [$none, $plan, $bad]);
    $bad = [];
    foreach (['en', 'de', 'it', 'fr', 'es'] as $l) {
        $t = langFile(OFFICE_WEB . "/desks/backup/lang/$l.json");
        $how = (string) ($t['check.kopia_mapping_how'] ?? '');
        if (substr_count($how, '{container}') !== 2 || str_contains($how, '/uso') || !str_contains($how, '{path}')) {
            $bad[] = "$l check.kopia_mapping_how";
        }
        $d = (string) ($t['drift_code.kopia_no_mount_old'] ?? '');
        if (!str_contains($d, '{path} → {container}') || !str_contains($d, '⟦Container Path⟧')) {
            $bad[] = "$l drift_code.kopia_no_mount_old";
        }
    }
    same('Kopia path (words ×5): the check\'s «how» proposes the path it was given, never «e.g. /uso»; the drift without a mapping names the old sources\' path', [], $bad);
    exec('rm -rf ' . escapeshellarg($tmp));
}

/**
 * Setting up the next backups on a new server (2026-12-13, the tester who played the owner after the fire: a trusting Apply
 * ended every offsite copy without a word, and the clearest text about Kopia told how to delete the old server's only copies):
 * the box before the first Apply and «All as before», the Apply window, the old server's copies in words of their own, sizes
 * under 1 GB, the share whose own source stays empty, the tiles during the very first run — and a server that never moved
 * sees nothing of it
 */
function testNewServerNext(): void
{
    $langs = [];
    $bad = [];
    foreach (['en', 'de', 'it', 'fr', 'es'] as $code) {
        $l = $langs[$code] = json_decode((string) file_get_contents(OFFICE_WEB . "/desks/backup/lang/$code.json"), true) ?: [];
        $r = $langs["r$code"] = json_decode((string) file_get_contents(OFFICE_WEB . "/desks/restore/lang/$code.json"), true) ?: [];
        // a file's name only where the user wrote the line, or must mend the file himself
        foreach ($l as $k => $v) {
            if (str_contains(json_encode($v, JSON_UNESCAPED_UNICODE), 'settings.ini') && !in_array($k, ['setup.key_unknown_tip', 'drift_code.settings_error'], true)) { $bad[] = "$code $k: settings.ini"; }
        }
        // the old server's copies: no word of deleting, anywhere they are named
        foreach (['setup.msg.source_old_server', 'setup.msg.source_old_server_group', 'setup.sources.old_server', 'setup.sources.old_server_some', 'setup.sources.row_old_server', 'setup.oldbox.stops', 'setup.oldbox.waits', 'setup.oldbox.rule'] as $k) {
            if (!isset($l[$k]) || preg_match('/delet|lösch|elimin|supprim|borr|1\. /iu', $l[$k])) { $bad[] = "$code $k"; }
        }
        if (isset($l['setup.msg.source_old_server_why'])) { $bad[] = "$code a recipe"; }
        // Mr. Restori: where Kopia's path is added; the shares the apps and VMs need first; nothing of Mr. Backupsy's levels
        if (!str_contains((string) ($r['move.s6_path'] ?? ''), '⟦Docker⟧ → kopia → ⟦Edit⟧') || !str_contains($r['move.s6_path'], '⟦Add another Path, Port, Variable, Label or Device⟧')) { $bad[] = "$code s6_path"; }
        foreach (['move.s6_path', 'move.s6_root', 'move.s6_go', 'move.s6_go_only'] as $k) {
            if (preg_match('/retention|aufbewahr|conservaz|rétention|retenci|local \+|lokal \+|as before»/iu', (string) ($r[$k] ?? ''))) { $bad[] = "$code $k: not his"; }
        }
    }
    same('next backups: the words in five languages - no settings.ini, no recipe for deleting the old server\'s copies, Restori\'s step 6 says where', [], $bad);
    $de = $langs['de'];
    same('next backups: … German', ['Dein alter Server {server} sicherte {n} Sachen ausser Haus: {list}.', 'Sollen sie weiterlaufen?', 'Alle wie vorher', 'Nicht mehr ausser Haus: {list}. Die alten Kopien bleiben, wie sie sind.',
        'Das sind die Kopien deines alten Servers. Behalte sie, bis alles zurück ist.', 'läuft ausser Haus weiter', 'Noch nicht zurück, darum vorerst nicht dabei: {list}.',
        'Noch nicht zurück, darum noch nicht ausser Haus: {list}. Die alten Kopien bleiben, wie sie sind.', '(wird nicht gestoppt)'],
        [$de['setup.oldbox.had']['other'] ?? null, $de['setup.oldbox.ask']['other'] ?? null, $de['setup.oldbox.all'] ?? null, $de['setup.oldbox.stops'] ?? null, $de['setup.sources.old_server'] ?? null, $de['setup.oldbox.row'] ?? null,
            $de['setup.oldbox.away'] ?? null, $de['setup.oldbox.waits'] ?? null, $de['setup.sum_running'] ?? null]);
    check('next backups: Restori\'s step 5 - the shares the apps and VMs need first, the others later', str_contains((string) $langs['rde']['move.s5_shares'], 'die deine Apps und VMs brauchen')
        && str_contains((string) $langs['rde']['move.s5_shares'], 'später') && str_contains((string) $langs['ren']['move.s5_shares_none'], 'can also come later'));
    check('next backups: the handbook - the old-source hints stay until the first backup here', str_contains((string) file_get_contents(OFFICE_DIR . '/docs/GUIDE.md'), 'Until the first backup here, his setup shows'));
    $node = testsNode();
    if ($node === '') {
        check('next backups: node is missing here - skipped', true);
        return;
    }
    $tmp = hardeningTmp('nsnext');
    $gib = 1073741824;
    $sh = fn (string $name, array $top, ?int $bytes, array $more = []) => $more + ['name' => $name, 'exists' => true, 'why' => 'previous', 'method' => 'snap', 'gb' => $bytes === null ? null : intdiv($bytes, $gib), 'bytes' => $bytes,
        'logical' => $bytes, 'folders' => [], 'waiting' => [], 'notes' => [], 'children' => [], 'top' => $top, 'top_asleep' => [], 'top_many' => false];
    $ct = fn (string $name, array $binds) => ['name' => $name, 'image' => "some/$name", 'why' => 'writes', 'previous' => true, 'running' => true, 'media' => '', 'kopia' => false, 'volumes' => [],
        'binds' => array_map(fn ($b) => ['share' => explode('/', $b, 2)[0], 'path' => explode('/', $b, 2)[1] ?? '', 'rw' => true], $binds)];
    $vm = fn (string $name, int $size) => ['name' => $name, 'state' => 'running', 'agent' => 'yes', 'tpm' => false, 'hostdev' => 0, 'snap' => 'yes', 'own' => [], 'why' => 'previous', 'partner' => [],
        'disks' => [['share' => 'domains', 'source' => "/mnt/user/domains/$name/vdisk1.img", 'bytes' => 1000, 'apparent' => $size]], 'bytes' => 1000, 'apparent' => $size];
    $src = fn (string $kind, string $name, string $path, int $bytes, string $state = 'orphan') => ['state' => $state, 'source' => "root@kopia:/uso/$path", 'path' => "/uso/$path",
        'kind' => $kind, 'name' => $name, 'why' => 'not_offsite', 'snapshots' => 3, 'bytes' => $bytes, 'newest' => '2026-12-08T02:14:07.512839104Z'];
    $P = ['kopia|enabled' => 'yes', 'kopia|container' => 'kopia', 'general|dumps_share' => 'UnraidSecretaryOffice', 'flash|mode' => 'tar', 'zfs|retention' => '7 4 3', 'docker|no_stop' => [], 'docker|skip' => [],
        'share|appdata|mode' => 'snapshot', 'share|domains|mode' => 'snapshot', 'share|Media|mode' => 'snapshot', 'share|UnraidSecretaryOffice|mode' => 'snapshot'];
    $note = fn (string $level, string $code, array $items) => ['level' => $level, 'step' => 'kopia', 'code' => $code, 'items' => array_map(fn ($p) => ['text' => 'engine text', 'params' => $p], $items)];
    $sources = [$src('app', 'db', '.apps/db', 10), $src('vm', 'vm1', '.vms/vm1', 5000), $src('share', 'UnraidSecretaryOffice', 'UnraidSecretaryOffice', 900), $src('share', 'Media', 'Media', 8000 * $gib),
        $src('app', 'lost', '.apps/lost', 10), ['state' => 'foreign', 'source' => 'anna@laptop:/home']];
    $orph = fn (array $l) => array_map(fn ($s) => ['path' => $s['path'], 'source' => $s['source']], $l);
    $fresh = ['time' => 1000, 'have_settings' => false, 'mount_root' => '/mnt/addons/UnraidSecretaryOffice/snapshots', 'P' => $P, 'O' => [],
        'shares' => [$sh('appdata', ['db', 'web'], 600000, ['app_share' => ['docker'], 'folders' => [['dir' => 'db', 'container' => 'db'], ['dir' => 'web', 'container' => 'web']]]), $sh('domains', ['vm1'], 5000), $sh('Media', [], 0), $sh('UnraidSecretaryOffice', ['backup'], 700), $sh('Later', ['x'], null)],
        'containers' => [$ct('db', ['appdata/db']), $ct('web', ['appdata/web'])], 'vms' => [$vm('vm1', 5000)],
        'databases' => [], 'nextcloud' => [], 'missing_databases' => [], 'bases' => [['name' => 'cache', 'fs' => 'zfs', 'kind' => 'pool']], 'flash' => ['dataset' => '', 'fs' => 'vfat'],
        'kopia' => ['container' => 'kopia', 'candidates' => ['kopia'], 'problem' => null, 'identity' => 'root@kopia', 'mappings' => [], 'sources' => $sources],
        'notes' => [$note('warn', 'source_orphan', $orph(array_slice($sources, 0, 5))), $note('ok', 'source_active', [['path' => '/uso/UnraidSecretaryOffice'], ['path' => '/uso']]),
            $note('info', 'share_recorded', [['share' => 'appdata', 'n' => 2]]), $note('warn', 'source_gone', [['path' => '/old', 'source' => 'root@kopia:/old']])]];
    // a server set up and running for long: sources of units it had itself once; the same plan, saved
    $own = $fresh;
    $own['have_settings'] = true;
    $own['O'] = $own['P'] = $P + ['app|db|kopia' => 'yes', 'docker|known' => ['db', 'web']];
    file_put_contents("$tmp/fresh.json", json_encode($fresh));
    file_put_contents("$tmp/own.json", json_encode($own));
    file_put_contents("$tmp/t.js", <<<'JS'
const fs = require('fs');
globalThis.OFFICE_DESK_TESTS = {};
globalThis.document = { createTextNode: (x) => ({ textContent: x, children: [] }) };
const T = (k, p) => k + (p ? ' ' + JSON.stringify(p) : '');
const el = (tag, cls, text) => ({ tag, className: cls || '', textContent: text == null ? '' : String(text), children: [], dataset: {}, style: {}, title: '',
  get lastChild() { return this.children[this.children.length - 1]; }, get firstChild() { return this.children[0]; },
  appendChild(c) { this.children.push(c); return c; }, append(...c) { this.children.push(...c); }, setAttribute() {}, focus() {}, addEventListener() {} });
let dialog = null;
globalThis.Office = { scope: () => T, t: T, el, fmt: { size: (b) => b + ' B', relative: () => 'now', date: () => 'D', duration: (s) => s + ' s' }, config: {},
  desk: () => {}, places: () => {}, placesFrom: () => {}, placesTook: () => {}, selbar: () => {}, has: (k) => /source_(old_server|orphan)(_group|_item)?$/.test(k), store: () => null, storeJson: () => null, agent: { running: true },
  place: (a, n) => n, sectionHead: (t, sub) => el('head', '', t + ' | ' + sub), fits: () => true, filterBar: () => ({ read: () => ({ words: [], only: false }), reset() {}, done() {} }),
  keepInPlace: () => {}, dialog: (o) => { dialog = { ...o, buttons: (o.buttons || []).map((x) => ({ ...x, textContent: x.text, focus() {} })) }; return dialog; } };
(0, eval)(fs.readFileSync(process.argv[2], 'utf8'));
const b = OFFICE_DESK_TESTS.backup;
const S = b.setup;
const read = (i) => JSON.parse(fs.readFileSync(process.argv[i], 'utf8'));
const nodes = (n) => (n && n.children ? [n, ...n.children.filter((c) => typeof c === 'object').flatMap(nodes)] : []);
const said = (n) => nodes(n).filter((x) => x.textContent).map((x) => x.textContent);
const find = (n, t) => nodes(n).find((x) => x.textContent === t);
const out = {};
const open = (i, state, more) => { S.plan = { ...read(i), ...more }; S.retire = null; b.setState(state); b.setupDraftFromPlan(); };
const moved = { first_run: null, first_run_all: true, packages: { found: true, from: 'packages', apps: [{}], vms: [], host: 'Tower' }, partners: [] };
const items = (gs) => gs.map((g) => [g.level, g.code, g.items.map((i) => i.params.what || i.params.path || i.params.share)]);
const window_ = () => { b.setupApply(); return said(dialog.body).filter((x) => /oldbox|own_empty|apply_text|apply_sources_manual|goes_on|\|kopia|diff/.test(x)); };
const sources = () => { const s = b.setupSources(b.oldSources(S.plan)); return [said(s).filter((x) => !/orphans\.button/.test(x)), !!find(s, 'setup.sources_manual')]; };

// the new server, before the first Apply: nothing chosen yet
open(3, moved);
const before = JSON.stringify(S.draft);
out.box = said(b.oldServerBox());
out.boxChooses = before === JSON.stringify(S.draft);
out.window = window_();
const red = () => nodes(dialog.body).filter((x) => /warn/.test(x.className) && /oldbox/.test(x.textContent)).map((x) => x.textContent.split(' ')[0]);
out.red = [red()];
out.notes = items(b.pageNotes(S.plan));
out.sources = sources();
out.retire = b.retireOn(S.plan);
out.back = S.plan.kopia.sources.filter((o) => o.kind).map((o) => [o.name, b.oldState(o).back]);
// «All as before»
nodes(b.oldServerBox()).find((x) => x.tag === 'button' && /^setup\.oldbox\.(all|these)$/.test(x.textContent)).onclick();
out.raised = [S.levels['app:ct:db'], S.draft['app|db|kopia'], S.draft['app|db|folder'], S.levels['vm:vm1'], S.draft['vm|vm1|kopia'], S.draft['share|UnraidSecretaryOffice|mode'],
  S.draft['share|Media|mode'], S.draft['share|appdata|mode'], S.draft['app|web|kopia'] ?? null];
out.boxAfter = said(b.oldServerBox());
out.windowAfter = window_();
out.red.push(red());
out.notesAfter = items(b.pageNotes(S.plan));
out.empty = S.plan.shares.map((s) => [s.name, S.draft[`share|${s.name}|mode`], b.ownSourceEmpty(s)]);
// a file or another folder at the top of domains: its own source holds something; one that is there already: it goes on
const dom = S.plan.shares.find((s) => s.name === 'domains');
dom.top = ['vm1', 'iso.img'];
out.emptyNot = [b.ownSourceEmpty(dom)];
dom.top = ['vm1'];
S.plan.kopia.sources.push({ state: 'active', source: 'root@kopia:/uso/domains', kind: 'share', name: 'domains' });
out.emptyNot.push(b.ownSourceEmpty(dom));
// a share not back, its size not measured: by what lies in it; without a name of the old server
open(3, { ...moved, packages: null });
out.boxBare = said(b.oldServerBox())[0];
const media = S.plan.shares.find((s) => s.name === 'Media');
media.bytes = media.logical = media.gb = null;
const mediaSrc = S.plan.kopia.sources.find((o) => o.name === 'Media');
out.unmeasured = [b.oldState(mediaSrc).back];
media.top = ['Movies'];
out.unmeasured.push(b.oldState(mediaSrc).back);
// an older plan's whole GB: 0 is not «0 B»; what is in a compressed share counts uncompressed
out.here = [{ gb: 0 }, { gb: null }, { gb: -1 }, { gb: 3 }, { gb: 0, bytes: 7, logical: 20 }, { gb: 0, bytes: 0, logical: 0 }].map(b.shareHere);
out.bytes = [{ gb: 0, bytes: 600000 }, { gb: 2 }, { gb: null }, { gb: -1, bytes: -1 }].map(b.shareBytes);
media.gb = 0;
S.draft['share|Media|mode'] = 'kopia';
out.lineGb0 = said(b.oldLine('share', 'Media', b.shareHere(media), () => {}));

// after the first Apply, before the first run: what is added goes on in one line, what was left is said once more
open(4, moved);
b.oldRaise('vm:vm1');
b.setupDerive();
S.draft['vm|vm1|kopia'] = 'yes';
out.later = window_();
out.laterBox = b.oldServerBox();
// Media's data comes back only after the first Apply, or after the first backups: its row's «As before» still lets it go on
out.late = [null, Date.parse('2026-12-09T05:05:00Z') / 1000].map((first) => {
  open(4, { ...moved, first_run: first });
  const m = S.plan.shares.find((s) => s.name === 'Media');
  m.bytes = m.logical = 8000 * 1073741824;
  m.top = ['Movies'];
  const row = () => b.oldLine('share', 'Media', b.shareHere(m), () => { S.draft['share|Media|mode'] = 'kopia'; });
  const was = row();
  const at = find(was, 'setup.old.as_before');
  const offered = [said(was)[0].split(' ')[0], !!at && !at.disabled];
  at.onclick();
  const l = said(row());
  return [...offered, l.length, l[0].split(' ')[0], window_().includes('setup.oldbox.row')];
});
open(4, moved);
b.oldRaise('vm:vm1');
b.setupDerive();
S.draft['vm|vm1|kopia'] = 'yes';
out.card = said(b.appliedCard({ ...read(3), result: 'ok', written: true })).filter((x) => /source_/.test(x));
// after it: the old server's still named as such, this server's own leftover as ever
const t = (s) => Date.parse(s) / 1000;
open(4, { ...moved, first_run: t('2026-12-09T05:05:00Z') });
S.plan.kopia.sources.find((o) => o.name === 'lost').newest = '2026-12-11T02:00:00Z';
out.afterRun = [items(b.pageNotes(S.plan)), sources(), b.retireOn(S.plan), window_().filter((x) => /oldbox|own_empty/.test(x))];

// a server that never moved: a first run long before every copy; an agent that says nothing of it; runs dropped from its history
const plain = (st) => { open(4, st); const old = b.oldSources(S.plan);
  return [b.oldServerBox(), JSON.stringify(b.pageNotes(S.plan)) === JSON.stringify(S.plan.notes), b.oldApplyLines().length, sources()[0].some((x) => /old_server/.test(x)), sources()[1], old.some(b.fromOldServer),
    S.plan.shares.some(b.ownSourceEmpty), b.setupChangeItems().items.some((x) => x.kind === 'goes_on')]; };
out.never = [plain({ first_run: t('2026-01-01T00:00:00Z'), first_run_all: true }), plain({}), plain({ first_run: t('2026-12-10T00:00:00Z'), first_run_all: false })];
// … and one never set up whose Kopia holds nothing of the office's: no box either
open(3, { first_run: null, first_run_all: true });
S.plan.kopia.sources = [{ state: 'foreign', source: 'anna@laptop:/home' }, { state: 'gone', source: 'root@kopia:/data' }, { state: 'own', source: 'root@kopia:/mine' }];
out.newUser = [b.oldServerBox(), b.oldApplyLines().length, b.retireOn(S.plan)];
console.log(JSON.stringify(out));
JS);
    $raw = (string) shell_exec(escapeshellarg($node) . ' ' . escapeshellarg("$tmp/t.js") . ' ' . escapeshellarg(OFFICE_WEB . '/desks/backup/desk.js') . ' '
        . escapeshellarg("$tmp/fresh.json") . ' ' . escapeshellarg("$tmp/own.json") . ' 2>&1');
    $r = json_decode($raw, true);
    exec('rm -rf ' . escapeshellarg($tmp));
    check('next backups: ran under node', is_array($r), substr($raw, 0, 1500));
    if (!is_array($r)) {
        return;
    }
    $app = 'setup.orphans.kind_app {"name":"db"}';
    $lost = 'setup.orphans.kind_app {"name":"lost"}';
    $vm1 = 'setup.orphans.kind_vm {"name":"vm1"}';
    $med = 'setup.orphans.kind_share {"name":"Media"}';
    $place = 'setup.oldbox.place';
    $j = fn (array $l) => json_encode(['list' => implode(', ', $l)]);
    $all = [$vm1, $place, $med, 'setup.oldbox.apps_list {"list":"db, lost"}'];       // two apps and more: together, at the end, by name
    $one = ['setup.oldbox.apps {"n":1,"list":"db"}', 'setup.oldbox.apps_go {"n":1}'];         // the app here whose size nobody knows: the owner's own button
    $had = fn (string $k, array $p) => "setup.oldbox.$k " . json_encode($p + ['n' => 5, 'list' => implode(', ', $all)]) . ' setup.oldbox.last {"when":"D"} setup.oldbox.ask {"n":5}';
    same('the box: what the old server Tower backed up offsite, the last copy, the question, what the button continues, what isn\'t back yet, what nobody knows the size of, «All as before», one sentence on the old copies - and nothing chosen by it',
        [[$had('had', ['server' => 'Tower']), 'setup.oldbox.takes ' . $j([$vm1, $place]), 'setup.oldbox.these', ...$one, 'setup.oldbox.away ' . $j([$lost, $med]), 'setup.oldbox.rule'], true], [$r['box'], $r['boxChooses']]);
    same('the box: surely back here - the VM and a share by their size; an app\'s size nobody knows; one that isn\'t here, a share with far less', [['db', 'unknown'], ['vm1', 'yes'], ['UnraidSecretaryOffice', 'yes'], ['Media', 'no'], ['lost', 'no']], $r['back']);
    same('the box: … the server\'s name not known', $had('had_unknown', ['server' => '']), $r['boxBare']);
    same('«All as before»: the VM and the backup place offsite; the app db (its size not known) not, Media (not back) and the app web (never offsite) not, appdata never whole',
        [1, null, null, 2, 'yes', 'kopia', 'snapshot', 'snapshot', null], $r['raised']);
    same('the box after it: what goes on, what isn\'t back, the app\'s own question and button left',
        ['setup.oldbox.had ' . json_encode(['server' => 'Tower', 'n' => 5, 'list' => implode(', ', $all)]) . ' setup.oldbox.last {"when":"D"} setup.oldbox.ask {"n":5}', 'setup.oldbox.goes ' . $j([$vm1, $place]), ...$one, 'setup.oldbox.away ' . $j([$lost, $med]), 'setup.oldbox.rule'], $r['boxAfter']);
    same('the Apply window: nothing chosen - «no longer offsite» in red names what is back here or may be, what isn\'t only waits; after «All as before» what goes on, what was left out and what waits',
        [['setup.oldbox.stops ' . $j([$app, $vm1, $place]), 'setup.oldbox.waits ' . $j([$lost, $med])], ['setup.oldbox.goes ' . $j([$vm1, $place]), 'setup.oldbox.stops ' . $j([$app]), 'setup.oldbox.waits ' . $j([$lost, $med]), 'setup.old.own_empty {"share":"domains"}']], [$r['window'], $r['windowAfter']]);
    same('the Apply window: red only for what is left out though it is back or may be', [['setup.oldbox.stops'], ['setup.oldbox.stops']], $r['red']);
    same('the Apply window after the first Apply: the VM goes on in one line, never «own Kopia source none → yes»; what doesn\'t is said once more',
        [true, false, true, true], [in_array('setup.oldbox.row', $r['later'], true), (bool) preg_grep('/kopia(_own)?$|\|kopia|no_value/', $r['later']), (bool) preg_grep('/^setup\.oldbox\.waits .*lost/', $r['later']), $r['laterBox'] === null], json_encode($r['later']));
    $late = fn (bool $row) => ['setup.old.was', true, 1, 'setup.old.goes_on_size', $row];       // $row: «goes on offsite» in the window; after the first run the share's level changes as any other
    same('a share whose data comes back after the first Apply, or after the first backups here: «As before» in its row, then it goes on, no «not back yet?»', [$late(true), $late(false)], $r['late']);
    same('the checks: the old server\'s copies in words of their own, as a hint; nothing «in use» and no folder «goes offsite» that the rows keep local; the user\'s own lost source as ever',
        [['hint', 'source_old_server', [$app, $vm1, $place, $med, $lost]], ['ok', 'source_active', ['/uso']], ['warn', 'source_gone', ['/old']]], $r['notes']);
    same('the checks after «All as before»: only what doesn\'t go on', [['hint', 'source_old_server', [$app, $med, $lost]], ['ok', 'source_active', ['/uso/UnraidSecretaryOffice', '/uso']], ['warn', 'source_gone', ['/old']]], $r['notesAfter']);
    same('«Old Kopia sources»: the old server\'s copies, a VM called a VM; no «Set them to manual» where there are only those', [true, 5, false, false],
        [str_ends_with($r['sources'][0][0], '| setup.sources.old_server'), count(preg_grep('/^setup\.sources\.row_old_server /', $r['sources'][0])), $r['sources'][1], $r['retire']], json_encode($r['sources']));
    check('the card after Apply: the old server\'s copies are to keep, no recipe', (bool) preg_grep('/source_old_server/', $r['card']) && !preg_grep('/source_orphan/', $r['card']), json_encode($r['card']));
    same('after the first run here: an older copy stays the old server\'s, a newer one is this server\'s own leftover as ever (said, its steps, «Set them to manual» unticked)',
        [[['hint', 'source_old_server', [$vm1, $place, $med]], ['warn', 'source_orphan', ['/uso/.apps/lost']], ['ok', 'source_active', ['/uso/UnraidSecretaryOffice', '/uso']], ['info', 'share_recorded', ['appdata']], ['warn', 'source_gone', ['/old']]], true, false, []],
        [$r['afterRun'][0], $r['afterRun'][1][1], $r['afterRun'][2], $r['afterRun'][3]]);
    check('after the first run here: the list says whose copies some of them are', in_array('setup.sources.old_server_some', $r['afterRun'][1][0], true) && (bool) preg_grep('/^setup\.sources\.row_not_offsite/', $r['afterRun'][1][0]), json_encode($r['afterRun'][1]));
    same('the share domains: raised offsite by its VM, everything in it in the VM\'s own source - its own would stay empty, said; not with something else in it, nor where its source is there already',
        [['appdata', 'snapshot', false], ['domains', 'kopia', true], ['Media', 'snapshot', false], ['UnraidSecretaryOffice', 'kopia', false]], array_values(array_filter($r['empty'], fn ($x) => $x[0] !== 'Later')));
    same('… ', [false, false], $r['emptyNot']);
    same('sizes: a share under 1 GB has its bytes; whole GB of an older engine - 0 is not known, never «0 B»; not measured says nothing; compressed data counts uncompressed',
        [[null, null, null, 3 * $gib, 20, 0], [600000, 2 * $gib, null, -1]], [$r['here'], $r['bytes']]);
    same('sizes: not measured - no «not back yet?», the size here not known; never «back» by what lies in the share', ['unknown', 'unknown', false, true],
        [...$r['unmeasured'], (bool) preg_grep('/not_back/', $r['lineGb0']), (bool) preg_grep('/here_unknown/', $r['lineGb0'])], json_encode($r['lineGb0']));
    $nothing = [null, true, 0, false, true, false, false, false];
    same('a server that never moved: no box, the checks and the window as ever, its own sources as ever - whatever the agent says of its first run', [$nothing, $nothing, $nothing], $r['never']);
    same('a server never set up whose Kopia holds nothing of the office\'s: no box, nothing in the window, «Set them to manual» as before', [null, 0, false], $r['newUser']);
    // Mr. Restori's word on packages found here: no alarm, and the guide one click away
    $rjs = (string) file_get_contents(OFFICE_WEB . '/desks/restore/desk.js');
    check('next backups: Mr. Restori\'s banner about found packages is no alarm and opens the guide',
        (bool) preg_match("/state\\.place\\.from === 'packages'\\) \\{\\n    const p = el\\('p', 'callout', T\\('notice\\.found_new'.*\\n    p\\.append\\(' ', button\\(T\\('move\\.title'\\)/", $rjs));
    $bjs = (string) file_get_contents(OFFICE_WEB . '/desks/backup/desk.js');
    check('next backups: the schedule saved - the setup is drawn anew («no backup is scheduled» goes)', str_contains($bjs, "if (view && page === 'main') render();\n        else if (view && page === 'setup') renderSetup();"));
}

/**
 * «All as before» never takes along what isn't surely back (review 4, round 5): ONE answer (oldPlan()) for the box, its
 * button and the window, worked out on a copy of the draft with setupDerive(). With plans as servers have them: four
 * containers in appdata, a large share on array disks, a share half copied, «Windows 11», the whole appdata offsite, half a
 * backup place.
 */
function testNewServerSurelyBack(): void
{
    // the safe name is the engine's: the page's helper against pkg_folder()'s own sed line
    $common = (string) file_get_contents(OFFICE_DIR . '/backup/lib/common.sh');
    $sed = preg_match('/^pkg_folder\(\) \{\n    local f\n    f="\$\(printf \'%s\' "\$1" \| (LC_ALL=C sed \'[^\n]+\')\)"\n/m', $common, $m) ? $m[1] : '';
    check('surely back: pkg_folder() as the test knows it', $sed !== '', 'backup/lib/common.sh');
    $names = ['Windows 11', 'Bücher VM', '.hidden', 'plain-1.2_x', 'a/b c', 'Ünïcode', '日本'];
    $engine = array_map(fn ($n) => $sed === '' ? null : (string) shell_exec('printf %s ' . escapeshellarg($n) . ' | ' . $sed), $names);
    $node = testsNode();
    if ($node === '') {
        check('surely back: node is missing here - skipped', true);
        return;
    }
    $tmp = hardeningTmp('nssure');
    $gib = 1073741824;
    $sh = fn (string $name, array $top, ?int $bytes, array $more = []) => $more + ['name' => $name, 'exists' => true, 'why' => 'previous', 'method' => 'snap', 'gb' => $bytes === null ? null : intdiv($bytes, $gib), 'bytes' => $bytes,
        'logical' => $bytes, 'folders' => [], 'waiting' => [], 'notes' => [], 'children' => [], 'top' => $top, 'top_asleep' => [], 'top_many' => false];
    $ct = fn (string $name, array $binds) => ['name' => $name, 'image' => "some/$name", 'why' => 'writes', 'previous' => true, 'running' => true, 'media' => '', 'kopia' => false, 'volumes' => [],
        'binds' => array_map(fn ($b) => ['share' => explode('/', $b, 2)[0], 'path' => explode('/', $b, 2)[1] ?? '', 'rw' => true], $binds)];
    $vm = fn (string $name, int $size) => ['name' => $name, 'state' => 'running', 'agent' => 'yes', 'tpm' => false, 'hostdev' => 0, 'snap' => 'yes', 'own' => [], 'why' => 'previous', 'partner' => [],
        'disks' => [['share' => 'domains', 'source' => "/mnt/user/domains/$name/vdisk1.img", 'bytes' => 1000, 'apparent' => $size]], 'bytes' => 1000, 'apparent' => $size];
    $src = fn (string $kind, string $name, string $path, ?int $bytes) => ['state' => 'orphan', 'source' => "root@kopia:/uso/$path", 'path' => "/uso/$path",
        'kind' => $kind, 'name' => $name, 'why' => 'not_offsite', 'snapshots' => 3, 'bytes' => $bytes, 'newest' => '2026-12-08T02:14:07.512839104Z'];
    $P = ['kopia|enabled' => 'yes', 'kopia|container' => 'kopia', 'general|dumps_share' => 'UnraidSecretaryOffice', 'flash|mode' => 'tar', 'zfs|retention' => '7 4 3', 'docker|no_stop' => [], 'docker|skip' => [],
        'share|appdata|mode' => 'snapshot', 'share|domains|mode' => 'snapshot', 'share|data|mode' => 'off', 'share|Photos|mode' => 'off', 'share|UnraidSecretaryOffice|mode' => 'snapshot'];
    $apps = ['sonarr', 'radarr', 'qbit', 'plex'];
    // the server after the fire: the apps are installed again, appdata and data are still copying; Photos lies on array disks
    $plan = ['time' => 1000, 'have_settings' => false, 'mount_root' => '/mnt/addons/UnraidSecretaryOffice/snapshots', 'P' => $P, 'O' => [],
        'shares' => [
            $sh('appdata', [...$apps, 'scripts'], 1 * $gib, ['app_share' => ['docker'], 'folders' => array_map(fn ($a) => ['dir' => $a, 'container' => $a], $apps)]),
            $sh('domains', ['Windows 11', 'isos'], 60 * $gib, ['app_share' => ['vm']]),
            $sh('data', ['tv'], 40 * $gib),
            $sh('Photos', ['2025'], null, ['method' => 'live']),
            $sh('UnraidSecretaryOffice', ['backup'], 2 * $gib)],
        'containers' => [$ct('sonarr', ['appdata/sonarr', 'data/tv']), $ct('radarr', ['appdata/radarr', 'data/movies']), $ct('qbit', ['appdata/qbit', 'data/dl']), $ct('plex', ['appdata/plex'])],
        'vms' => [$vm('Windows 11', 60 * $gib)],
        'databases' => [], 'nextcloud' => [], 'missing_databases' => [], 'bases' => [['name' => 'cache', 'fs' => 'zfs', 'kind' => 'pool']], 'flash' => ['dataset' => '', 'fs' => 'vfat'],
        'kopia' => ['container' => 'kopia', 'candidates' => ['kopia'], 'problem' => null, 'identity' => 'root@kopia', 'mappings' => [], 'sources' => [
            $src('app', 'sonarr', '.apps/sonarr', 2 * $gib), $src('app', 'radarr', '.apps/radarr', 2 * $gib), $src('app', 'qbit', '.apps/qbit', $gib), $src('app', 'plex', '.apps/plex', 90 * $gib),
            $src('vm', 'Windows_11', '.vms/Windows_11', 60 * $gib),
            $src('share', 'appdata', 'appdata', 200 * $gib), $src('share', 'data', 'data', 8000 * $gib), $src('share', 'Photos', 'Photos', 500 * $gib),
            $src('share', 'UnraidSecretaryOffice', 'UnraidSecretaryOffice', 2 * $gib)]],
        'notes' => []];
    file_put_contents("$tmp/plan.json", json_encode($plan));
    file_put_contents("$tmp/names.json", json_encode($names));
    file_put_contents("$tmp/t.js", <<<'JS'
const fs = require('fs');
globalThis.OFFICE_DESK_TESTS = {};
globalThis.document = { createTextNode: (x) => ({ textContent: x, children: [] }) };
const T = (k, p) => k + (p ? ' ' + JSON.stringify(p) : '');
const el = (tag, cls, text) => ({ tag, className: cls || '', textContent: text == null ? '' : String(text), children: [], dataset: {}, style: {}, title: '',
  get lastChild() { return this.children[this.children.length - 1]; }, get firstChild() { return this.children[0]; },
  appendChild(c) { this.children.push(c); return c; }, append(...c) { this.children.push(...c); }, setAttribute() {}, focus() {}, addEventListener() {} });
let dialog = null;
let bars = 0;
const G = 1073741824;
const size = (b) => (b >= G ? b / G + ' GB' : b + ' B');
globalThis.Office = { scope: () => T, t: T, el, fmt: { size, relative: () => 'now', date: () => 'D', duration: (s) => s + ' s' }, config: {},
  desk: () => {}, places: () => {}, placesFrom: () => {}, placesTook: () => {}, selbar: () => { bars++; }, has: () => false, store: () => null, storeJson: () => null, agent: { running: true },
  place: (a, n) => n, sectionHead: (t, sub) => el('head', '', t + ' | ' + sub), fits: () => true, filterBar: () => ({ read: () => ({ words: [], only: false }), reset() {}, done() {} }),
  keepInPlace: (n, f) => { if (f) f(); }, toast: () => {}, api: { post: async () => ({ ok: true }) },
  dialog: (o) => { dialog = { ...o, buttons: (o.buttons || []).map((x) => ({ ...x, textContent: x.text, focus() {} })) }; return dialog; } };
(0, eval)(fs.readFileSync(process.argv[2], 'utf8'));
const b = OFFICE_DESK_TESTS.backup;
const S = b.setup;
const plan0 = fs.readFileSync(process.argv[3], 'utf8');
const nodes = (n) => (n && n.children ? [n, ...n.children.filter((c) => typeof c === 'object').flatMap(nodes)] : []);
const said = (n) => nodes(n).filter((x) => x.textContent).map((x) => x.textContent);
const find = (n, t) => nodes(n).find((x) => x.textContent === t);
// names as the box says them: «setup.orphans.kind_app {"name":"db"}» → «app db»
const short = (s) => String(s).replace(/setup\.orphans\.kind_(\w+) \{\\*"name\\*":\\*"([^"\\]*)\\*"\}/g, '$1 $2').replace(/setup\.oldbox\.place/g, 'place').replace(/setup\.oldbox\./g, '').replace(/\\"/g, '"');
const moved = { found: true, compatible: true, first_run: null, first_run_all: true, packages: { found: true, from: 'packages', apps: [{}], vms: [], host: 'Tower' }, partners: [] };
/** a fresh page on the plan, changed by `edit(plan, byName)`; byName: shares and sources by name */
const open = (edit, state = moved) => {
  const plan = JSON.parse(plan0);
  const by = { share: (n) => plan.shares.find((s) => s.name === n), src: (n) => plan.kopia.sources.find((o) => o.name === n) };
  if (edit) edit(plan, by);
  S.plan = plan; S.retire = null; dialog = null;
  b.setState(state); b.setupDraftFromPlan();
  return by;
};
const box = () => said(b.oldServerBox()).map(short);
const btn = (re) => nodes(b.oldServerBox()).find((x) => x.tag === 'button' && re.test(x.textContent));
const click = () => { const all = btn(/^setup\.oldbox\.(all|these)$/); if (!all) return false; all.onclick(); return true; };
const clickApps = () => { const a = btn(/^setup\.oldbox\.apps_go /); if (!a) return false; a.onclick(); return true; };
const modes = () => Object.fromEntries(S.plan.shares.map((s) => [s.name, S.draft[`share|${s.name}|mode`]]));
const on = () => S.plan.kopia.sources.filter(b.sourceTakenOver).map((o) => o.name);
const names = (l) => l.map((o) => o.name);
const planOf = () => { const p = b.oldPlan(); return { goes: names(p.goes), on: names(p.on), whole: p.whole, apps: names(p.apps), appsWith: names(p.appsWith), appsFirst: p.appsFirst, first: p.first, away: names(p.away), unknown: names(p.unknown), measure: p.measure,
  waits: p.waits.map((w) => `${w.o.name}>${w.on.name}`), held: names(p.held), recent: p.recent }; };
const window_ = () => { b.setupApply(); return nodes(dialog.body).filter((x) => /oldbox/.test(x.textContent) && x.tag === 'p').map((x) => [/warn/.test(x.className) ? 'red' : '', short(x.textContent)]); };
const out = {};
out.safe = JSON.parse(fs.readFileSync(process.argv[4], 'utf8')).map(b.safeName);

// 1. the usual move: the apps are here again, appdata (1 of 200 GB) and data (40 GB of 8 TB) still copy; the VM is back
open();
const draft0 = JSON.stringify(S.draft);
const levels0 = JSON.stringify(S.levels);
bars = 0;
out.fire = { state: S.plan.kopia.sources.map((o) => [o.name, b.oldState(o).back]), plan: planOf(), box: box() };
out.fire.untouched = [draft0 === JSON.stringify(S.draft), levels0 === JSON.stringify(S.levels), bars];
out.fire.clicked = click();
out.fire.on = on();
out.fire.modes = modes();
out.fire.levels = Object.entries(S.levels).filter(([, l]) => l === 2).map(([k]) => k);
out.fire.after = box();
out.fire.window = window_();

// 3. the VM's share: domains has an old source and is half back - the VM waits for it; the backup place half back -
//    everything that would take it along waits
open((p, by) => { p.kopia.sources.push({ ...by.src('data'), name: 'domains', source: 'root@kopia:/uso/domains', path: '/uso/domains', bytes: 500 * G }); });
out.vmWaits = { plan: planOf(), box: box(), clicked: click(), on: on(), modes: modes() };
open((p, by) => { by.share('UnraidSecretaryOffice').bytes = by.share('UnraidSecretaryOffice').logical = 20000; by.share('data').bytes = by.share('data').logical = 8000 * G; });
out.placeHalf = { plan: planOf(), box: box(), clicked: click(), on: on(), modes: modes() };

// 4. sizes not known: Photos on array disks, never measured - its own line and «Measure sizes»; measured: it goes;
//    measuring ran out of time: not known, no button again. An app freshly installed against a 90 GB copy: not known
const by4 = open((p, by) => { by.share('data').bytes = by.share('data').logical = 8000 * G; });
out.unknown = { state: ['Photos', 'plex', 'data'].map((n) => { const s = b.oldState(by4.src(n)); return [n, s.back, s.measure]; }), plan: planOf(), box: box() };
const mb = find(b.oldServerBox(), 'setup.measure');
out.unknown.button = [!!mb, mb && mb.title, mb && mb.disabled];
click();
out.unknown.on = on();
open((p, by) => { by.share('data').bytes = by.share('data').logical = 8000 * G; by.share('Photos').bytes = by.share('Photos').logical = 480 * G; });
out.measured = { plan: planOf(), clicked: click(), on: on() };
const by4c = open((p, by) => { by.share('Photos').bytes = by.share('Photos').logical = -1; by.share('Photos').gb = -1; });
out.timeout = [b.oldState(by4c.src('Photos')).back, b.oldState(by4c.src('Photos')).measure, b.shareHere(by4c.share('Photos')), !!find(b.oldServerBox(), 'setup.measure')];
const by4d = open((p, by) => { by.src('Photos').bytes = null; by.share('Photos').bytes = by.share('Photos').logical = 480 * G; });
out.wasUnknown = [b.oldState(by4d.src('Photos')).back, short(b.oldSizes(by4d.src('Photos'))), short(b.oldSizes(by4d.src('data'))), short(b.oldSizes(by4d.src('plex')))];

// 6. a row's «As before»: the app sonarr takes appdata along (1 of 200 GB) - asked first; cancel changes nothing;
//    with appdata back there is no question. A share's own row: it takes the half backup place along
const row = (kind, name, raise) => find(b.oldLine(kind, name, null, raise), 'setup.old.as_before');
open();
const before6 = JSON.stringify(S.draft);
row('app', 'sonarr', () => b.oldRaise('app:ct:sonarr')).onclick();
out.rowAsk = { asked: !!dialog, title: dialog && dialog.title, text: dialog && short(said(dialog.body)[0]), buttons: dialog && dialog.buttons.map((x) => x.text), unchanged: before6 === JSON.stringify(S.draft) };
if (dialog) dialog.buttons[1].act();
out.rowAsk.on = on();
out.rowAsk.window = window_();
open((p, by) => { by.share('appdata').bytes = by.share('appdata').logical = 190 * G; });
row('app', 'sonarr', () => b.oldRaise('app:ct:sonarr')).onclick();
out.rowPlain = { asked: !!dialog, on: on() };
open((p, by) => { by.share('UnraidSecretaryOffice').bytes = by.share('UnraidSecretaryOffice').logical = 20000; by.share('data').bytes = by.share('data').logical = 8000 * G; });
row('share', 'data', () => { S.draft['share|data|mode'] = 'kopia'; }).onclick();
out.rowShare = { asked: !!dialog, text: dialog && short(said(dialog.body)[0]), on: on() };

// 7. raised by the ordinary level switch before the first Apply: the window names in red what goes on though it isn't
//    surely back, with the sizes - and applies all the same (no block)
open();
S.levels['app:ct:sonarr'] = 2;
b.setupDerive();
out.level = { on: on(), window: window_(), go: dialog.buttons.map((x) => x.text) };
// … and nothing red about sizes where everything that goes on is surely back
open((p, by) => { by.share('data').bytes = by.share('data').logical = 8000 * G; });
click();
out.levelFine = window_();

// finding 2: «Windows 11» is Windows_11 in Kopia - back, raised, said by its real name, its row knows its source
open();
const winSrc = () => S.plan.kopia.sources.find((o) => o.kind === 'vm');
out.win = [b.oldState(winSrc()).back, !!b.oldSourceOf('vm', 'Windows 11'), !!b.oldSourceOf('vm', 'Windows11'), short(said(b.oldLine('vm', 'Windows 11', 5, () => {}))[0]).split(' ')[0]];
click();
out.win.push(S.draft['vm|Windows 11|kopia'], S.draft['vm|Windows_11|kopia'] ?? null, b.sourceTakenOver(winSrc()), short(said(b.oldLine('vm', 'Windows 11', 60 * G, () => {}))[0]).split(' ')[0]);
// … after the first Apply, before the first run: raised by hand, the window's list says «goes on offsite» for it by its real name
open((p) => { p.have_settings = true; p.O = { ...p.P }; });
b.oldRaise('vm:Windows 11');
b.setupDerive();
S.draft['vm|Windows 11|kopia'] = 'yes';
out.winLater = b.setupChangeItems().items.filter((x) => x.kind === 'goes_on').map((x) => short(x.what)).filter((x) => /^vm /.test(x));
// the same with the share domains half back: red in that window too, for what this Apply turns on
open((p, by) => { p.have_settings = true; p.O = { ...p.P }; p.kopia.sources.push({ ...by.src('data'), name: 'domains', source: 'root@kopia:/uso/domains', path: '/uso/domains', bytes: 500 * G }); });
b.oldRaise('vm:Windows 11');
b.setupDerive();
S.draft['vm|Windows 11|kopia'] = 'yes';
S.draft['share|domains|mode'] = 'kopia';
out.laterRed = window_().filter((x) => x[0] === 'red' && /risk/.test(x[1])).map((x) => x[1]);

// finding 4: the old server sent the whole appdata offsite, no app of its own: appdata goes with its apps - said
open((p, by) => { p.kopia.sources = p.kopia.sources.filter((o) => o.kind !== 'app'); by.share('appdata').bytes = by.share('appdata').logical = 190 * G; });
out.held = { plan: planOf(), box: box(), clicked: click(), on: on(), after: box() };
// … and where it is the only one: no button, but the line
open((p, by) => { p.kopia.sources = [by.src('appdata')]; by.share('appdata').bytes = by.share('appdata').logical = 190 * G; });
out.heldOnly = box();

// finding 5: the newest copy is an hour old and this server was never set up: no button for all, one sentence
open((p) => { p.kopia.sources[4].newest = new Date(Date.now() - 3600000).toISOString(); });
out.recent = { plan: planOf().recent, box: box(), clicked: click(), rows: !!row('vm', 'Windows 11', () => b.oldRaise('vm:Windows 11')) };
open((p) => { p.kopia.sources.forEach((o) => { o.newest = new Date(Date.now() - 3 * 86400000).toISOString(); }); });
out.notRecent = [planOf().recent, !!btn(/^setup\.oldbox\.these$/)];

// finding 7: no other server's name known - neutral words in the box, the list and the checks
open((p) => { p.notes = [{ level: 'warn', step: 'kopia', code: 'source_orphan', items: p.kopia.sources.slice(0, 2).map((o) => ({ text: 'x', params: { path: o.path, source: o.source } })) }]; }, { ...moved, packages: null });
out.neutral = [box()[0].split(' ')[0], said(b.setupSources(b.oldSources(S.plan)))[0].split(' | ')[1], said(b.setupSources(b.oldSources(S.plan)))[1].split(' ')[0], b.pageNotes(S.plan).map((g) => g.code)];
open((p) => { p.notes = [{ level: 'warn', step: 'kopia', code: 'source_orphan', items: p.kopia.sources.slice(0, 2).map((o) => ({ text: 'x', params: { path: o.path, source: o.source } })) }]; });
out.named = [box()[0].split(' ')[0], said(b.setupSources(b.oldSources(S.plan)))[0].split(' | ')[1], said(b.setupSources(b.oldSources(S.plan)))[1].split(' ')[0], b.pageNotes(S.plan).map((g) => g.code)];

// round 6: twenty apps. Seventeen in appdata (back), three more also in the share stacks (half back: they wait for it), one
// of the old server's not installed here; data back, Photos measured
const twenty = (edit) => open((p, by) => {
  const more = ['bazarr', 'prowlarr', 'jellyfin', 'immich', 'paperless', 'vaultwarden', 'grafana', 'influx', 'mosquitto', 'zigbee2mqtt', 'nodered', 'gitea', 'pihole'];
  const st = ['stack-a', 'stack-b', 'stack-c'];
  const ct = (n, binds) => ({ ...p.containers[3], name: n, image: 'some/' + n, binds: binds.map((x) => ({ share: x.split('/')[0], path: x.split('/')[1], rw: true })) });
  const src = (n) => ({ ...by.src('qbit'), name: n, source: 'root@kopia:/uso/.apps/' + n, path: '/uso/.apps/' + n });
  more.forEach((n) => { p.containers.push(ct(n, ['appdata/' + n])); p.kopia.sources.unshift(src(n)); by.share('appdata').folders.push({ dir: n, container: n }); by.share('appdata').top.push(n); });
  p.shares.push({ ...by.share('data'), name: 'stacks', top: st, folders: st.map((n) => ({ dir: n, container: n })), bytes: 2 * G, logical: 2 * G, gb: 2 });
  p.P['share|stacks|mode'] = 'snapshot';
  st.forEach((n) => { p.containers.push(ct(n, ['appdata/' + n, 'stacks/' + n])); p.kopia.sources.unshift(src(n)); by.share('appdata').folders.push({ dir: n, container: n }); });
  p.kopia.sources.push({ ...by.src('data'), name: 'stacks', source: 'root@kopia:/uso/stacks', path: '/uso/stacks', bytes: 30 * G });
  p.kopia.sources.unshift(src('ghost'));
  by.share('appdata').bytes = by.share('appdata').logical = 190 * G;
  by.share('data').bytes = by.share('data').logical = 8000 * G;
  by.share('Photos').bytes = by.share('Photos').logical = 480 * G;
  if (edit) edit(p, by);
});
const sorted = () => on().sort();
twenty();
out.twenty = { plan: planOf(), box: box(), buttons: nodes(b.oldServerBox()).filter((x) => x.tag === 'button').map((x) => short(x.textContent)) };
const d20 = JSON.stringify(S.draft);
out.twenty.untouched = d20 === JSON.stringify(S.draft);
// the apps button first, then the other
out.twenty.appsClicked = clickApps();
out.twenty.afterApps = { on: sorted(), plan: planOf(), box: box(), window: window_(), buttons: nodes(b.oldServerBox()).filter((x) => x.tag === 'button').map((x) => short(x.textContent)) };
out.twenty.thenMain = click();
const order1 = sorted();
out.twenty.afterBoth = { on: order1, box: box(), window: window_(), modes: modes() };
// the other order: the same end
twenty();
click();
out.twenty.afterMain = { on: sorted(), plan: planOf(), buttons: nodes(b.oldServerBox()).filter((x) => x.tag === 'button').map((x) => short(x.textContent)) };
clickApps();
out.twenty.sameEnd = JSON.stringify(sorted()) === JSON.stringify(order1);
// appdata itself half back: every app would take it along - none is offered, each waits for it
twenty((p, by) => { by.share('appdata').bytes = by.share('appdata').logical = 1 * G; });
out.twentyHalf = { apps: planOf().apps, waits: [...new Set(planOf().waits.map((w) => w.split('>')[1]))], offered: !!btn(/apps_go/), line: box().find((x) => /^waits_for .*appdata/.test(x)) || null };
// the newest copy fresh: no button at all
twenty((p) => { p.kopia.sources[0].newest = new Date(Date.now() - 3600000).toISOString(); });
out.twentyRecent = nodes(b.oldServerBox()).filter((x) => x.tag === 'button').map((x) => short(x.textContent));
// everything back and no app in it: the one button says «All»
open((p, by) => { p.kopia.sources = p.kopia.sources.filter((o) => ['Windows_11', 'UnraidSecretaryOffice'].includes(o.name)); });
out.wholeLabel = [planOf().whole, nodes(b.oldServerBox()).filter((x) => x.tag === 'button').map((x) => short(x.textContent))];

// existing servers: set up and running for long (whatever the agent says of its first run) - no box, no line in the
// window, no row about an old source, and working the answer out changes nothing
const t = (s) => Date.parse(s) / 1000;
out.existing = [{ first_run: t('2026-01-01T00:00:00Z'), first_run_all: true }, {}, { first_run: t('2026-12-10T00:00:00Z'), first_run_all: false }].map((st) => {
  open((p) => { p.have_settings = true; p.O = p.P = { ...p.P, 'share|data|mode': 'snapshot' }; }, { found: true, compatible: true, ...st });
  const d = JSON.stringify(S.draft);
  const rows = [b.oldLine('share', 'data', 5, () => {}), b.oldLine('vm', 'Windows 11', 5, () => {}), b.oldLine('app', 'sonarr', null, () => {})];
  return [b.oldServerBox(), b.oldApplyLines().length, rows.every((r) => r === null), b.oldSources(S.plan).length, d === JSON.stringify(S.draft)];
});

// a share's old source left out what has a source of its own: the apps' and VMs' folders here don't prove the rest back
const bare = (p, by) => { by.share('appdata').top = ['sonarr', 'radarr', 'qbit', 'plex']; by.share('appdata').bytes = by.share('appdata').logical = 50 * G; by.src('appdata').bytes = 3 * G; };
const seen = (name) => { const s = b.oldState(S.plan.kopia.sources.find((o) => o.name === name && o.kind === 'share')); return [s.back, s.here === null ? null : s.here / G]; };
out.own = {};
open(bare);
out.own.apps = [seen('appdata'), planOf().apps, planOf().away.includes('appdata'), clickApps()];
open((p, by) => { bare(p, by); by.share('appdata').top.push('scripts'); });
out.own.loose = [seen('appdata'), planOf().appsWith.includes('appdata')];
open((p, by) => { bare(p, by); by.share('appdata').bytes = by.share('appdata').logical = by.share('appdata').gb = null; });
out.own.unmeasured = seen('appdata');
open((p, by) => { bare(p, by); p.kopia.sources = p.kopia.sources.filter((o) => o.kind !== 'app'); });
out.own.noSources = seen('appdata');
const dom = (top, bytes) => (p, by) => { by.share('domains').top = top; by.share('domains').bytes = by.share('domains').logical = bytes * G;
  p.kopia.sources.push({ ...by.src('data'), name: 'domains', source: 'root@kopia:/uso/domains', path: '/uso/domains', bytes: 30 * G }); };
open(dom(['Windows 11'], 80));
out.own.vm = [seen('domains'), planOf().on.includes('domains'), planOf().on.includes('Windows_11')];
open(dom(['Windows 11', 'isos'], 70));
out.own.vmLess = seen('domains');
open(dom(['Windows 11', 'isos'], 90));
open((p, by) => { dom(['Windows 11', 'isos'], 90)(p, by); by.share('domains').filling = true; });
out.own.filling = [seen('domains'), planOf().on.includes('domains'), planOf().away.includes('domains')];
open(dom(['Windows 11', 'isos'], 90));
out.own.vmBack = [seen('domains'), planOf().on.includes('domains'), planOf().on.includes('Windows_11')];
console.log(JSON.stringify(out));
JS);
    $raw = (string) shell_exec(escapeshellarg($node) . ' ' . escapeshellarg("$tmp/t.js") . ' ' . escapeshellarg(OFFICE_WEB . '/desks/backup/desk.js') . ' '
        . escapeshellarg("$tmp/plan.json") . ' ' . escapeshellarg("$tmp/names.json") . ' 2>&1');
    $r = json_decode($raw, true);
    exec('rm -rf ' . escapeshellarg($tmp));
    check('surely back: ran under node', is_array($r), substr($raw, 0, 1500));
    if (!is_array($r)) {
        return;
    }
    same('surely back: an app\'s or VM\'s name as the engine writes it (pkg_folder()) - a space, an umlaut (two bytes), a dot in front', [$engine, ['Windows_11', 'B__cher_VM', '_hidden']], [$r['safe'], array_slice($r['safe'], 0, 3)]);
    $apps4 = 'apps_list {"list":"sonarr, radarr, qbit, plex"}';
    $all = "vm Windows 11, share appdata, share data, share Photos, place, $apps4";
    $j = fn (array $p) => str_replace('\\"', '"', (string) json_encode($p, JSON_UNESCAPED_SLASHES));
    $had = fn (int $n, string $list, bool $ask) => 'had ' . $j(['server' => 'Tower', 'n' => $n, 'list' => $list]) . ' last {"when":"D"}' . ($ask ? ' ask ' . $j(['n' => $n]) : '');
    // rules 1 and 2: the usual move
    $f = $r['fire'];
    same('the fire: back is only what is surely back - both sizes known and enough here; an app (no size in the plan) and a share never measured are not known',
        [['sonarr', 'unknown'], ['radarr', 'unknown'], ['qbit', 'unknown'], ['plex', 'unknown'], ['Windows_11', 'yes'], ['appdata', 'no'], ['data', 'no'], ['Photos', 'unknown'], ['UnraidSecretaryOffice', 'yes']], $f['state']);
    same('the fire: the one answer - the VM and the backup place go on, domains comes along new; appdata and data aren\'t back, so the apps (they would take appdata along) wait for it; Photos not known',
        ['goes' => [], 'on' => ['Windows_11', 'UnraidSecretaryOffice'], 'whole' => false, 'apps' => [], 'appsWith' => [], 'appsFirst' => [], 'first' => ['domains'], 'away' => ['appdata', 'data'], 'unknown' => ['Photos'], 'measure' => true,
            'waits' => ['sonarr>appdata', 'radarr>appdata', 'qbit>appdata', 'plex>appdata'], 'held' => [], 'recent' => false], $f['plan']);
    same('the fire: the box says exactly that before the click - what the button continues, what goes offsite for the first time, what stays out and why, the last copy\'s date',
        [$had(9, $all, true), 'takes {"list":"vm Windows 11, place"}', 'these', 'first {"list":"share domains"}', 'away {"list":"share appdata, share data"}', 'waits_for ' . $j(['n' => 4, 'list' => $apps4, 'what' => 'share appdata']), 'unknown {"list":"share Photos"}', 'setup.measure', 'rule'], $f['box']);
    same('the fire: working it out touches neither the draft nor the levels nor the bar', [true, true, 0], $f['untouched']);
    same('the fire: the click does what the box said - no app, so appdata (1 of 200 GB) and data stay as they are',
        [true, ['Windows_11', 'UnraidSecretaryOffice'], ['appdata' => 'snapshot', 'domains' => 'kopia', 'data' => 'off', 'Photos' => 'off', 'UnraidSecretaryOffice' => 'kopia'], ['vm:Windows 11']],
        [$f['clicked'], $f['on'], $f['modes'], $f['levels']]);
    same('the fire: the box after the click - what goes on, what stays out, no button and no question',
        [$had(9, $all, false), 'goes {"list":"vm Windows 11, place"}', 'away {"list":"share appdata, share data"}', 'waits_for ' . $j(['n' => 4, 'list' => $apps4, 'what' => 'share appdata']), 'unknown {"list":"share Photos"}', 'setup.measure', 'rule'], $f['after']);
    same('the fire: the window after the click - nothing red about sizes; what was left out though it may be back is said, what isn\'t back waits',
        [['', 'goes {"list":"vm Windows 11, place"}'], ['red', 'stops ' . $j(['list' => "share Photos, $apps4"])], ['', 'waits {"list":"share appdata, share data"}']], $f['window']);
    // rule 3
    $v = $r['vmWaits'];
    same('a VM whose share domains is half back: it would take domains along, so it stays out, named with the reason - the click leaves both',
        [['Windows_11>domains'], ['UnraidSecretaryOffice'], 'waits_for {"n":1,"list":"vm Windows 11","what":"share domains"}', true, ['UnraidSecretaryOffice'], 'snapshot'],
        [array_values(preg_grep('/>domains$/', $v['plan']['waits'])), $v['plan']['on'], array_values(preg_grep('/^waits_for .*domains/', $v['box']))[0] ?? null, $v['clicked'], $v['on'], $v['modes']['domains']], json_encode($v['box']));
    $h = $r['placeHalf'];
    same('half a backup place (20 kB of 2 GB): whatever would take it along waits for it - the VM, the share data; nothing left for the button, so none',
        [['Windows_11>UnraidSecretaryOffice', 'data>UnraidSecretaryOffice'], [], [$had(9, $all, false), 'away {"list":"share appdata, place"}', 'waits_for {"n":2,"list":"vm Windows 11, share data","what":"place"}',
            'waits_for ' . $j(['n' => 4, 'list' => $apps4, 'what' => 'share appdata']), 'unknown {"list":"share Photos"}', 'setup.measure', 'rule'], false, [], 'snapshot'],
        [array_values(preg_grep('/>UnraidSecretaryOffice$/', $h['plan']['waits'])), $h['plan']['on'], $h['box'], $h['clicked'], $h['on'], $h['modes']['UnraidSecretaryOffice']]);
    // rule 4
    $u = $r['unknown'];
    same('size not known: Photos on array disks (never measured, one year back here) and plex freshly installed against 90 GB are not «back» - their own line, «Measure sizes» for the share; the click leaves them',
        [[['Photos', 'unknown', true], ['plex', 'unknown', false], ['data', 'yes', false]], 'unknown {"list":"share Photos"}', [true, 'setup.measure_hint', false], ['Windows_11', 'data', 'UnraidSecretaryOffice']],
        [$u['state'], array_values(preg_grep('/^unknown /', $u['box']))[0] ?? null, $u['button'], $u['on']], json_encode($u['box']));
    same('size not known: measured (480 of 500 GB) - worked out again, Photos goes on, nothing unknown left',
        [['Windows_11', 'data', 'Photos', 'UnraidSecretaryOffice'], [], false, true, ['Windows_11', 'data', 'Photos', 'UnraidSecretaryOffice']],
        [$r['measured']['plan']['on'], $r['measured']['plan']['unknown'], $r['measured']['plan']['measure'], $r['measured']['clicked'], $r['measured']['on']]);
    same('size not known: measuring ran out of time (-1) - still not known, never «-1 B», no button again; an old copy without a size - not known either',
        [['unknown', false, null, false], 'unknown'], [$r['timeout'], $r['wasUnknown'][0]]);
    same('the sizes in words: both, only here, only the old copy', ['sizes_was_unknown {"what":"share Photos","here":"480 GB","was":"0 B"}', 'sizes {"what":"share data","here":"40 GB","was":"8000 GB"}',
        'sizes_here_unknown {"what":"app plex","here":"0 B","was":"90 GB"}'], array_slice($r['wasUnknown'], 1));
    // rule 6
    $a = $r['rowAsk'];
    same('a row\'s «As before» at the app sonarr: it takes appdata (1 of 200 GB) along - asked first in one sentence with the sizes, nothing changed yet; then it is the owner\'s',
        [true, 'setup.old.pull_title', 'setup.old.pull {"what":"app sonarr","items":"sizes {"what":"share appdata","here":"1 GB","was":"200 GB"}"}', ['common.cancel', 'setup.old.as_before'], true, ['sonarr', 'appdata', 'UnraidSecretaryOffice']],
        [$a['asked'], $a['title'], $a['text'], $a['buttons'], $a['unchanged'], $a['on']]);
    same('a row\'s «As before»: no question where appdata is back; a share\'s own row asks when it takes the half backup place along',
        [false, ['sonarr', 'appdata', 'UnraidSecretaryOffice'], true, 'setup.old.pull {"what":"share data","items":"sizes {"what":"place","here":"20000 B","was":"2 GB"}"}', []],
        [$r['rowPlain']['asked'], $r['rowPlain']['on'], $r['rowShare']['asked'], $r['rowShare']['text'], $r['rowShare']['on']]);
    // rule 7
    $red = 'sizes {"what":"share appdata","here":"1 GB","was":"200 GB"}. risk {"n":1}';
    $win = [['', 'goes {"list":"app sonarr, share appdata, place"}'], ['red', $red], ['', 'unsure {"list":"app sonarr"}'], ['red', 'stops {"list":"vm Windows 11, share Photos, apps_list {"list":"radarr, qbit, plex"}"}'], ['', 'waits {"list":"share data"}']];
    same('raised by the level switch before the first Apply: «Apply the settings?» names in red, with sizes, what goes on though less is really here; the app whose size is only not known in calm words - and still applies',
        [['sonarr', 'appdata', 'UnraidSecretaryOffice'], $win, ['common.cancel', 'setup.apply_go']], [$r['level']['on'], $r['level']['window'], $r['level']['go']]);
    same('… the same window after the row\'s «As before»; and none of it where everything that goes on is surely back', [$win, []],
        [$a['window'], array_values(array_filter($r['levelFine'], fn ($x) => str_contains($x[1], 'sizes') || str_contains($x[1], 'risk')))]);
    same('… after the first Apply: red for what this Apply turns on', ['sizes {"what":"share domains","here":"0 B","was":"500 GB"}. risk {"n":1}'], $r['laterRed']);      // 60 GB there are the VM's own
    // finding 2
    same('«Windows 11» (Windows_11 in Kopia): back, its row knows its old source, «All as before» raises the VM itself, it goes on - and is called by its real name',
        ['yes', true, false, 'setup.old.was', 'yes', null, true, 'setup.old.goes_on_size', ['vm Windows 11']], [...$r['win'], $r['winLater']]);
    // finding 4
    $hd = $r['held'];
    same('the old server sent the whole appdata offsite: it goes with its apps - one line says what to do, before and after the click; alone: no button, but the line',
        [['appdata'], 'held {"n":1,"list":"share appdata"}', ['Windows_11', 'UnraidSecretaryOffice'], true, ['had {"server":"Tower","n":1,"list":"share appdata"} last {"when":"D"}', 'held {"n":1,"list":"share appdata"}', 'rule']],
        [$hd['plan']['held'], array_values(preg_grep('/^held /', $hd['box']))[0] ?? null, $hd['on'], in_array('held {"n":1,"list":"share appdata"}', $hd['after'], true), $r['heldOnly']], json_encode($hd['box']));
    // finding 5
    $rc = $r['recent'];
    same('the newest copy an hour old, this server never set up: a server still running may be writing there - said in one sentence, no button for all, the rows keep theirs; three days old: as ever',
        [true, 'had ' . $j(['server' => 'Tower', 'n' => 9, 'list' => $all]), 'recent {"when":"D"}', false, false, true, [false, true]],
        [$rc['plan'], $rc['box'][0], $rc['box'][1], in_array('all', $rc['box'], true), $rc['clicked'], $rc['rows'], $r['notRecent']]);
    // finding 7
    same('no other server\'s name known: neutral words in the box, the old sources and the checks; with a name as before',
        [['had_unknown', 'setup.sources.old_server_unknown', 'setup.sources.row_old_server_unknown', ['source_old_server_unknown']], ['had', 'setup.sources.old_server', 'setup.sources.row_old_server', ['source_old_server']]],
        [$r['neutral'], $r['named']]);
    // round 6: twenty apps
    $t = $r['twenty'];
    $a17 = 'pihole, gitea, nodered, zigbee2mqtt, mosquitto, influx, grafana, vaultwarden, paperless, immich, jellyfin, prowlarr, bazarr, sonarr, radarr, qbit, plex';
    $l17 = 'apps_list {"list":"' . $a17 . '"}';
    $st3 = 'waits_for {"n":3,"list":"apps_list {"list":"stack-c, stack-b, stack-a"}","what":"share stacks"}';
    $had27 = fn (bool $ask) => 'had {"server":"Tower","n":27,"list":"vm Windows 11, share appdata, share data, share Photos, place, share stacks, apps_n {"n":21}"} last {"when":"D"}' . ($ask ? ' ask {"n":27}' : '');
    same('twenty apps: the answer - the apps here whose size nobody knows are the second button\'s (17), with what they take along (appdata, the backup place, both surely back); three would take the half share stacks along and wait for it; one isn\'t installed here: not back',
        [explode(', ', $a17), ['appdata', 'UnraidSecretaryOffice'], [], ['stack-c>stacks', 'stack-b>stacks', 'stack-a>stacks'], ['ghost', 'stacks'], [], false, ['Windows_11', 'data', 'Photos', 'UnraidSecretaryOffice']],
        [$t['plan']['apps'], $t['plan']['appsWith'], $t['plan']['appsFirst'], $t['plan']['waits'], $t['plan']['away'], $t['plan']['unknown'], $t['plan']['whole'], $t['plan']['on']]);
    same('twenty apps: the box - a number in the first sentence, «These as before» beside what it continues (it doesn\'t take all), the apps in one line with their own question and button, what goes on with them, nothing chosen',
        [[$had27(true), 'takes {"list":"vm Windows 11, share data, share Photos, place"}', 'these', 'first {"list":"share domains"}', 'apps {"n":17,"list":"' . $a17 . '"}', 'apps_go {"n":17}', 'apps_with {"n":17,"list":"share appdata, place"}',
            'away {"list":"app ghost, share stacks"}', $st3, 'rule'], ['these', 'apps_go {"n":17}'], true], [$t['box'], $t['buttons'], $t['untouched']]);
    $aa = $t['afterApps'];
    same('twenty apps: «These apps as before» - the 17 with appdata and the backup place, not the three, not stacks; the other button counts from what is left',
        [true, 19, false, false, 'takes {"list":"vm Windows 11, share data, share Photos"}', ['these'], []],
        [$t['appsClicked'], count($aa['on']), in_array('stacks', $aa['on'], true), (bool) array_intersect(['stack-a', 'stack-b', 'stack-c', 'ghost'], $aa['on']), $aa['box'][2] ?? null, $aa['buttons'], $aa['plan']['apps']], json_encode($aa['box']));
    same('twenty apps: the window after it - nothing red about sizes; that nobody knows the apps\' size is said once, calmly, all names in one line (what goes on only counts them, the list above names them); «no longer offsite» in red as ever',
        [['', 'goes {"list":"share appdata, place, apps_n {"n":17}"}'], ['', 'unsure {"list":"' . $l17 . '"}'], ['red', 'stops {"list":"vm Windows 11, share data, share Photos, apps_list {"list":"stack-c, stack-b, stack-a"}"}'], ['', 'waits {"list":"app ghost, share stacks"}']], $aa['window']);
    $ab = $t['afterBoth'];
    same('twenty apps: both buttons, in either order, end the same - and take along nothing neither named (stacks stays, the three and the one not here stay)',
        [true, 22, 'snapshot', true, ['apps_go {"n":17}'], [$had27(false), 'goes {"list":"vm Windows 11, share appdata, share data, share Photos, place, ' . $l17 . '"}', 'away {"list":"app ghost, share stacks"}', $st3, 'rule']],
        [$t['thenMain'], count($ab['on']), $ab['modes']['stacks'], $t['sameEnd'], $t['afterMain']['buttons'], $ab['box']]);
    same('only the apps\' folders are back in appdata (50 GB), the 3 GB beside them in its old source are not: not back, whether measured or not - the apps wait for it; another folder there, or apps without a source of their own: the size counts',
        [[['no', 0], [], true, false], [['yes', 50], true], ['no', 0], ['yes', 50]], [$r['own']['apps'], $r['own']['loose'], $r['own']['unmeasured'], $r['own']['noSources']]);
    same('only the VM is back in domains (80 GB), the 30 GB beside it are not: neither goes on; beside another folder the VM\'s disks come off the size (70 - 60 of 30 GB: no, 90 - 60: yes, both go on)',
        [[['no', 0], false, false], ['no', 10], [['yes', 30], true, true]], [$r['own']['vm'], $r['own']['vmLess'], $r['own']['vmBack']]);
    same('surely back: a share Mr. Restori is still filling, or whose copy broke off, is never back - whatever its size says', [['no', 30], false, true], $r['own']['filling'] ?? null);
    same('twenty apps, appdata itself half back: every app would take it along - no apps button, they wait for it in one line; the newest copy fresh: no button at all; everything taken: the button says «All as before»',
        [[], ['appdata'], false, true, [], [true, ['all']]],
        [$r['twentyHalf']['apps'], $r['twentyHalf']['waits'], $r['twentyHalf']['offered'], str_starts_with((string) $r['twentyHalf']['line'], 'waits_for {"n":20,'), $r['twentyRecent'], $r['wholeLabel']]);
    // existing servers
    $none = [null, 0, true, 9, true];
    same('a server set up and running for long, whatever its agent says of its first run (a history that dropped runs too - finding 6): no box, no line in the window, no row about an old source, nothing changed', [$none, $none, $none], $r['existing']);
    // the words
    $bad = [];
    foreach (['en', 'de', 'it', 'fr', 'es'] as $code) {
        $l = json_decode((string) file_get_contents(OFFICE_WEB . "/desks/backup/lang/$code.json"), true) ?: [];
        foreach (['setup.oldbox.these', 'setup.oldbox.apps', 'setup.oldbox.apps_go', 'setup.oldbox.apps_with', 'setup.oldbox.apps_list', 'setup.oldbox.apps_n', 'setup.oldbox.unsure', 'setup.oldbox.takes', 'setup.oldbox.first', 'setup.oldbox.waits_for', 'setup.oldbox.unknown', 'setup.oldbox.held', 'setup.oldbox.risk', 'setup.oldbox.recent', 'setup.oldbox.last', 'setup.old.pull', 'setup.oldbox.had_unknown',
            'setup.sources.old_server_unknown', 'setup.sources.old_server_some_unknown', 'setup.sources.row_old_server_unknown', 'setup.msg.source_old_server_unknown', 'setup.msg.source_old_server_unknown_group'] as $k) {
            $text = json_encode($l[$k] ?? null, JSON_UNESCAPED_UNICODE);
            if (!isset($l[$k]) || preg_match('/delet|lösch|elimin|supprim|borr|ß|1\. /iu', $text)) { $bad[] = "$code $k"; }
            if (str_ends_with($k, '_unknown') || str_contains($k, '_unknown_')) { if (preg_match('/old server|alter Server|alten Server|vecchio server|ancien serveur|servidor antiguo/iu', $text)) { $bad[] = "$code $k: names an old server"; } }
        }
    }
    same('the words in five languages: there, no word of deleting, no ß, neutral where no server is known', [], $bad);
    $de = json_decode((string) file_get_contents(OFFICE_WEB . '/desks/backup/lang/de.json'), true) ?: [];
    same('… German, round 6', ['Diese wie vorher', 'Diese Apps wie vorher', 'Apps: {list}. Wie gross ihre Daten hier sind, weiss ich nicht. Laufen sie hier wieder mit ihren alten Daten?',
        'Grösse nicht bekannt: {list}. Fehlt hier etwas, verfallen die vollständigen alten Kopien mit der Zeit.'],
        [$de['setup.oldbox.these'] ?? null, $de['setup.oldbox.apps_go']['other'] ?? null, $de['setup.oldbox.apps']['other'] ?? null, $de['setup.oldbox.unsure'] ?? null]);
    same('… German', ['{list} wartet auf {what}.', '{what}: hier {here}, alte Kopie {was}', 'Läuft sie weiter, verfallen die vollständigen alten Kopien mit der Zeit.', 'Letzte Kopie {when}.'],
        [$de['setup.oldbox.waits_for']['one'] ?? null, $de['setup.oldbox.sizes'] ?? null, $de['setup.oldbox.risk']['one'] ?? null, $de['setup.oldbox.last'] ?? null]);
}

/**
 * Round 6 (review 5 M1, the restore tester's N6): his look taken while Mr. Backupsy's plan held the engine's lock kept `holder`
 * «setup» for refresh_after (300 s), the browse dialog's button grey beside a reason long gone. The tick now marks it `outdated`
 * within RS_HELD_EVERY once the lock is free; the dialog asks for his kept look and takes it anew when it is stale.
 */
function testRestoreHeldOver(): void
{
    $tmp = hardeningTmp('heldover');
    @mkdir("$tmp/ub/state", 0700, true);
    file_put_contents("$tmp/staff.json", '{"hired":["restore"]}');
    $look = function (int $t, array $engine) use ($tmp) { $s = ['time' => $t, 'engine' => $engine]; $GLOBALS['rs']['state'] = $s; file_put_contents("$tmp/restore.json", json_encode($s)); };
    $outdated = fn () => !empty(json_decode((string) file_get_contents("$tmp/restore.json"), true)['outdated']);
    $held = false;
    $asleep = false;
    $hired = true;
    $h = ['data' => "$tmp/ub", 'state_file' => "$tmp/restore.json", 'staff' => "$tmp/staff.json", 'held' => function () use (&$held) { return $held; },
          'hired' => function () use (&$hired) { return $hired; }, 'asleep' => function () use (&$asleep) { return $asleep; }];
    $was = [$GLOBALS['rs']['run_memo'] ?? null, $GLOBALS['rs']['state'] ?? null];
    unset($GLOBALS['rs']['run_memo']);
    $first = null;
    $ticks = function (float $from, float $to) use ($h, &$first): int {
        $k = 0;
        for ($t = $from; $t <= $to; $t += 1.0) {
            if (rsRunTick($t, $h)) { $k++; $first ??= $t; }
        }
        return $k;
    };
    // Tower 2026-12-18: the run ends, its mark; the plan takes the lock, the page's look in that moment; the plan made, the lock free
    $look(1, ['busy' => false, 'holder' => null]);
    $a = [$ticks(100, 160)];
    file_put_contents("$tmp/ub/state/last-run.json", '{"finished":1}');
    $a[] = $ticks(161, 200);
    $held = true;
    $look(2, ['busy' => true, 'holder' => ['holder' => 'setup']]);
    $a[] = $ticks(201, 260);                                    // held all the while: never
    $held = false;
    file_put_contents("$tmp/ub/state/setup-plan.json", '{}');
    $first = null;
    $a[] = $ticks(261, 561);                                    // the next 300 s: once, within RS_HELD_EVERY
    $a[] = $first !== null && $first - 261 <= RS_HELD_EVERY;
    $a[] = $outdated();
    // the data folder asleep: no look at the lock; awake again: marked
    $look(3, ['busy' => true, 'holder' => ['holder' => 'check']]);
    $asleep = true;
    $a[] = $ticks(562, 600);
    $asleep = false;
    $a[] = $ticks(601, 610);
    // round 7 (review 6 K3): a look taken between the two asks of the lock - `busy` false, a `holder` named (the page greys by it): marked
    // within RS_HELD_EVERY once the lock is free
    $look(5, ['busy' => false, 'holder' => ['holder' => 'setup']]);
    $first = null;
    $a[] = $ticks(611, 640);
    $a[] = $first !== null && $first - 611 <= RS_HELD_EVERY;
    // not hired: never
    $look(4, ['busy' => true, 'holder' => ['holder' => 'setup']]);
    $hired = false;
    file_put_contents("$tmp/staff.json", '{"hired":[]}');
    $a[] = $ticks(641, 700);
    same('held over: none before the run, the run\'s mark, none while the plan holds the lock, once after it within RS_HELD_EVERY, outdated; '
        . 'asleep none, awake marked; only a holder named (round 7) marked within RS_HELD_EVERY; not hired none', [0, 1, 0, 1, true, true, 0, 1, 1, true, 0], $a);
    [$GLOBALS['rs']['run_memo'], $GLOBALS['rs']['state']] = $was;
    exec('rm -rf ' . escapeshellarg($tmp));

    // the browse dialog: asks for his kept look while the button waits and the agent runs, takes it anew when stale; never freshState
    // there (its red message at every turn while the agent is away); the agent away is the reason said, before a holder he saw
    $js = (string) file_get_contents(OFFICE_WEB . '/desks/restore/desk.js');
    $watch = preg_match('/const watch = setInterval\(async \(\) => \{.*?\n  \}, 2000\);/s', $js, $m) ? $m[0] : '';
    $anew = preg_match('/async function heldAnew\(\) \{.*?\n\}/s', $js, $m) ? $m[0] : '';
    check('held over: the dialog asks one at a time, never freshState',
        str_contains($watch, '!asking') && str_contains($watch, 'heldAnew()') && !str_contains($watch, 'freshState'), $watch);
    // round 7 (review 6 K1): the dialog's own beat in node, with stand-ins for what it calls - his kept look asked brings the agent's
    // state (core.js setAgent()); the agent away a few seconds, back, the lock free: the button free again without a new pick
    $node = trim((string) shell_exec('command -v node 2>/dev/null')) ?: (is_executable('/usr/local/bin/node') ? '/usr/local/bin/node' : '');
    $beat = preg_match('/setInterval\((async \(\) => \{.*\n  \}), 2000\);$/s', $watch, $m) ? $m[1] : '';
    if ($node === '') {
        check('held over: node is missing here - the dialog\'s beat skipped', true);
    } elseif ($beat === '') {
        check('held over: the dialog\'s beat found', false, $watch);
    } else {
        $tmp = hardeningTmp('heldover-js');
        file_put_contents("$tmp/t.js", <<<JS
let now = 0;
Date.now = () => now;
const HELD_ASK = 4000;
const Office = { agent: { running: true }, dialogOpen: () => true };
const document = { body: { contains: () => true } };
const goBtn = { disabled: true };
const picked = new Map([['a.jpg', { kind: 'file' }]]);
let server = { running: true, holder: 'setup' };    // what the server answers now
let holder = 'setup';                               // who held the lock at his kept look
let asks = 0;
let asking = false;
let askedAt = 0;
const canRestore = () => !!(Office.agent.running && !holder);
const update = () => { goBtn.disabled = !picked.size || !canRestore(); };
const heldAnew = async () => { asks++; Office.agent.running = server.running; if (server.running) holder = server.holder; };
const clearInterval = () => {};
let watch;
const beat = $beat;
(async () => {
  const out = [];
  const run = async (s) => { for (let i = 0; i < s; i += 2) { now += 2000; await beat(); } };
  await run(4);
  out.push([goBtn.disabled, asks]);                 // held: grey, asked
  server = { running: false, holder: 'setup' };
  await run(6);
  out.push([goBtn.disabled, Office.agent.running]); // the agent away: grey, «away»
  server = { running: true, holder: null };
  await run(10);
  out.push([goBtn.disabled, Office.agent.running]); // back, the lock free: free
  console.log(JSON.stringify(out));
})();
JS);
        [, $out, $err] = run([$node, "$tmp/t.js"], 30);
        hardeningRm($tmp);
        same('held over (round 7, review 6 K1): held - grey, asked; the agent away - grey; back and the lock free - the button free, without a new pick',
            [[true, 1], [true, false], [false, true]], json_decode(trim((string) $out), true), $err);
    }
    check('held over: his kept look asked as kept (stored), taken anew only when the server calls it stale',
        str_contains($anew, '{ stored: true }') && str_contains($anew, 'j.stale') && str_contains($anew, 'load(true)'), $anew);
    check('held over: the agent away is said before the holder of an old look',
        (bool) preg_match("/!Office\.agent\.running \? Office\.t\('agent\.away'\)\s*: otherHolder\(\)/", $js));
}
