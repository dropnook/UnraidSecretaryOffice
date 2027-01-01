<?php
declare(strict_types=1);

/*
 * J1 (2.1.2): Kopia's own keys on their way off this server unencrypted (agent/lib/kopiakeys.php) - where they lie, whom they go to, what the
 * setup, Mr. Backupsy's page and the Night Watchman say of it. All made up: no key file is read, here or there.
 */

/** settings.ini with appdata at one partner, as the tests below need it */
function kopiaKeysTestIni(string $file, string $more = ''): array
{
    file_put_contents($file, "[general]\ndumps_share = Ablage\n[kopia]\ncontainer = kopia\n[partner \"a1b2c3d4\"]\nname = Vault\naddress = 10.0.0.9\n[partner \"b1b2c3d4\"]\nname = Attic\naddress = 10.0.0.8\n"
        . "[share \"appdata\"]\nmode = kopia\npartner = a1b2c3d4\n[share \"Ablage\"]\nmode = snapshot\npartner = b1b2c3d4\n$more");
    return backupReadSettings($file);
}

/** A server made up in $tmp: a pool `cache` with the shares appdata and Ablage as datasets, its memory, templates and Compose stacks there too. Returns the job's look and what the pages make of it: fn (array $h): ?array; `read`: only the latter */
function kopiaKeysTestServer(string $tmp, array $settings): Closure
{
    foreach (['cache/appdata/kopia', 'cache/Ablage', 'tpl'] as $d) {
        @mkdir("$tmp/$d", 0755, true);
    }
    @symlink("$tmp/cache", "$tmp/user");
    $GLOBALS['kopiaKeysFile'] = "$tmp/memory.json";
    $row = fn (string $m): array => ['mount' => "$tmp/$m", 'fs' => 'zfs', 'source' => $m, 'dev' => '', 'root' => '/', 'options' => '', 'tags' => ''];
    return function (array $h) use ($tmp, $settings, $row): ?array {
        $kids = $h['children'] ?? [];
        $conf = ['Config' => ['Env' => $h['env'] ?? ['KOPIA_CONFIG_PATH=/config/repository.config']], 'Mounts' => [['Source' => '/mnt/user/' . ($h['at'] ?? 'appdata/kopia'), 'Destination' => '/config']]];
        $h += ['docker' => ['kopia' => ['name' => 'kopia', 'image' => 'kopia/kopia', 'running' => true]], 'look' => fn () => $conf, 'there' => fn () => true, 'asleep' => [],
            'mounts' => array_map($row, ['cache', 'cache/appdata', 'cache/Ablage', ...array_map(fn ($c) => "cache/$c", $kids)]), 'locations' => ['appdata' => ['cache'], 'Ablage' => ['cache']],
            'templates' => "$tmp/tpl", 'stacks' => "$tmp/stacks", 'mnt' => $tmp, 'targets' => [], 'truth' => ['arrived' => []], 'children' => $kids, 'ended' => [], 'app_shares' => ['appdata' => 1], 'binds' => [], 'stopping' => fn () => false];
        if (empty($h['read'])) {
            kopiaKeysLook($settings, $h);
        }
        return kopiaKeysKept($settings, null, $h);
    };
}

/** What of Kopia's template opens the repository: names only, its arguments too, and never a value */
function testKopiaKeysNames(): void
{
    same('kopia keys names: variables with a value, arguments in both forms; the KopiaUI\'s own login is none', ['--password', '--secret-access-key', 'KOPIA_PASSWORD'],
        kopiaKeysNames(['KOPIA_PASSWORD' => 'made-up', 'B2_KEY' => '', 'TZ' => 'x'], ['kopia', 'server', '--server-password=ui', '--password=made-up', '--secret-access-key', 'made-up']));
    same('kopia keys names: -p is Kopia\'s password, in a shell it is not; an argument without its value is nothing', [['--password'], [], []],
        [kopiaKeysNames([], ['kopia', 'server', '-p', 'made-up']), kopiaKeysNames([], ['/bin/sh', '-c', 'mkdir -p /x && kopia server']), kopiaKeysNames([], ['kopia', '--password', '--ui'])]);
    $tmp = hardeningTmp('kopia-tpl');
    $xml = fn (string $repo, string $in): string => "<?xml version=\"1.0\"?><Container version=\"2\"><Name>x</Name><Repository>$repo</Repository>$in</Container>";
    file_put_contents("$tmp/my-kopia.xml", $xml('kopia/kopia:latest', '<PostArgs>server start --password=made-up-1</PostArgs><ExtraParams>--restart=always -e AWS_SECRET_ACCESS_KEY=made-up-2</ExtraParams><Config Name="P" Target="KOPIA_PASSWORD" Type="Variable">made-up-3</Config><Config Name="B" Target="B2_KEY" Type="Variable"></Config>'));
    file_put_contents("$tmp/my-other.xml", $xml('example/web', '<Config Name="P" Target="KOPIA_WEBDAV_PASSWORD" Type="Variable">made-up kopia</Config>'));
    $got = kopiaKeysTemplates($tmp);
    same('kopia keys names: Unraid\'s templates of Kopia, also without a container', ['--password', 'AWS_SECRET_ACCESS_KEY', 'KOPIA_PASSWORD'], $got);
    check('kopia keys names: … never a value', !str_contains((string) json_encode($got), 'made-up'));
    $s = kopiaKeysTestIni("$tmp/s.ini");
    same('kopia keys names: the container\'s arguments', ['--password'], kopiaKeysFind('kopia', $s, fn () => ['Config' => ['Env' => []], 'Path' => 'kopia', 'Args' => ['server', '--password=made-up'], 'Mounts' => []], fn () => true, [])['env'] ?? null);
    same('kopia keys names: renamed since the setup - the one with Kopia\'s image; a second one is looked at too; Docker off: nobody is asked for more', [['Kopia2', 'kopia-b'], ['kopia', 'kopia-b'], ['kopia']],
        [kopiaKeysContainers($s, [['name' => 'Kopia2', 'image' => 'kopia/kopia'], ['name' => 'web', 'image' => 'nginx'], ['name' => 'kopia-b', 'image' => 'kopia/kopia']]),
         kopiaKeysContainers($s, [['name' => 'kopia-b', 'image' => 'kopia/kopia'], ['name' => 'kopia', 'image' => 'mine/backup']]), kopiaKeysContainers($s, null)]);
    hardeningRm($tmp);
}

/** Where the container's own folder lies */
function testKopiaKeysLook(): void
{
    $tmp = hardeningTmp('kopia-keys');
    $s = kopiaKeysTestIni("$tmp/settings.ini");
    $box = fn (array $env, string $src = '/mnt/user/appdata/kopia', string $dst = '/config'): array => ['Config' => ['Env' => $env], 'Mounts' => [['Source' => $src, 'Destination' => $dst], ['Source' => '/mnt/user', 'Destination' => '/data']]];
    $find = fn (?array $i, bool $there = true): ?array => kopiaKeysFind('kopia', $s, fn () => $i, fn () => $there, []);
    $conf = 'KOPIA_CONFIG_PATH=/config/repository.config';
    $f = $find($box([$conf, 'KOPIA_PASSWORD=made-up-secret', 'B2_KEY=', 'TZ=Europe/Zurich']));
    same('kopia keys: the config folder by the container\'s own path; of its variables the names that hold a value',
        ['container' => 'kopia', 'share' => 'appdata', 'rel' => 'kopia', 'path' => 'appdata/kopia', 'env' => ['KOPIA_PASSWORD']], $f);
    check('kopia keys: … never the value', !str_contains((string) json_encode($f), 'made-up'));
    same('kopia keys: no path named - Kopia\'s own below its home, through the mapping', 'appdata/kopia/kopia', $find($box(['HOME=/app'], '/mnt/cache/appdata/kopia', '/app/.config'))['path'] ?? null);
    $args = fn (array $a): array => ['Path' => 'kopia', 'Args' => $a] + $box([$conf]);
    same('kopia keys: a path given as an argument goes before the variable, in both forms; one outside every mapping is none', ['appdata/kopia/a', 'appdata/kopia/b/c', null],
        array_map(fn ($a) => $find($args($a))['path'] ?? null, [['server', '--config-file=/config/a/my.config'], ['server', '--config-file', '/config/b/c/my.config'], ['--config-file=/inside/my.config']]));
    // «Back into a plain folder…» in Kopia's own row: the folder its container uses, and no other
    $owner = fn (string $path, string $src, bool $there = true): ?string => mfKopiaOwner($path, [['name' => 'web', 'image' => 'nginx'], ['name' => 'Kopia', 'image' => 'kopia/kopia']], fn (string $n) => $n === 'Kopia' ? $box([$conf], $src) : null, fn () => $there)['name'] ?? null;
    same('kopia keys: whose folder it is, for the way back - Kopia\'s own, also deeper in it, by its pool too; another\'s, one that only begins like it, no connection in it: nobody\'s', ['Kopia', 'Kopia', 'Kopia', null, null, null],
        [$owner('/mnt/user/appdata/kopia', '/mnt/user/appdata/kopia'), $owner('/mnt/user/appdata/kopia', '/mnt/user/appdata/kopia/config'), $owner('/mnt/user/appdata/kopia', '/mnt/cache/appdata/kopia'),
         $owner('/mnt/user/appdata/web', '/mnt/user/appdata/kopia'), $owner('/mnt/user/appdata/kop', '/mnt/user/appdata/kopia'), $owner('/mnt/user/appdata/kopia', '/mnt/user/appdata/kopia', false)]);
    same('kopia keys: no file there; Docker silent; the folder in the image, but a key in the template', [[null, []], null, [null, ['B2_KEY']]],
        [(fn ($x) => [$x['path'], $x['env']])($find($box([$conf]), false)), $find(null), (fn ($x) => [$x['path'], $x['env']])($find($box(['KOPIA_CONFIG_PATH=/other/repository.config', 'B2_KEY=x'])))]);
    same('kopia keys: a sleeping disk is not woken - they count as there', 'appdata/kopia',
        kopiaKeysFind('kopia', $s, fn () => $box([$conf], '/mnt/disk7/appdata/kopia'), function () { throw new RuntimeException('looked'); }, ['disk7' => true])['path'] ?? null);

    // a USB disk with plain files: by the share's own rules, folder by folder
    $files = ['ab12cd34' => ['mode' => 'files', 'name' => 'Stick'], 'ef12cd34' => ['mode' => 'kopia', 'name' => 'Box']];
    $fold = [['share' => 'appdata', 'rel' => 'kopia', 'path' => 'appdata/kopia', 'kind' => 'now', 'own' => false, 'since' => 0], ['share' => 'appdata', 'rel' => 'kopia.before-dataset-20270101-010203', 'path' => 'appdata/kopia.before-dataset-20270101-010203', 'kind' => 'old', 'own' => false, 'since' => 0]];
    $usb = function (string $more, array $env, array $t, array $whole = ['appdata' => true, 'Ablage' => true]) use ($tmp, $fold): ?array {
        $u = kopiaKeysUsb(kopiaKeysTestIni("$tmp/usb.ini", $more), $fold, ['names' => $env, 'since' => 0, 'sure' => true], $whole, $t, ['appdata' => 1]);
        return $u === null ? null : [$u['names'], array_column($u['folders'], 'path'), $u['env'], $u['sure']];
    };
    $rule = "[share \"appdata\"]\nmode = kopia\nkopia_ignore = /kopia/\n";
    same('kopia keys: a USB disk of plain files - the rule for /kopia/ leaves out that folder alone, the copy beside it goes; the template in any case; a Kopia target: encrypted', [
        [['Stick'], ['appdata/kopia', 'appdata/kopia.before-dataset-20270101-010203'], true, true], [['Stick'], ['appdata/kopia.before-dataset-20270101-010203'], false, true], null],
        [$usb('', ['KOPIA_PASSWORD'], $files), $usb($rule, [], $files), $usb('', ['KOPIA_PASSWORD'], ['ef12cd34' => $files['ef12cd34']])]);
    same('kopia keys: a USB disk - every folder left out: nothing; not all looked at: not known', [null, [['Stick'], [], false, false]],
        [$usb("[share \"appdata\"]\nmode = kopia\nkopia_ignore = /kopia*/\n", [], $files), $usb("[share \"appdata\"]\nmode = kopia\nkopia_ignore = /kopia*/\n", [], $files, ['appdata' => false, 'Ablage' => true])]);
    // a second Kopia kept as an app, with a source of its own in a share that stays local: by that source and its rules
    $apart = fn (string $rules = ''): ?array => $usb("[share \"appdata\"]\nmode = snapshot\n[app \"kopia-b\"]\nkopia = yes\nfolder = appdata/kopia\n$rules", [], $files);
    same('kopia keys: a USB disk - a second Kopia kept as an app goes by its own source, unless its own rule leaves it out', [[['Stick'], ['appdata/kopia'], false, true], null],
        [$apart(), $apart("kopia_ignore = /appdata/kopia/\n")]);
    same('kopia keys: … and its share is one to look through', ['Ablage', 'appdata'], kopiaKeysShares(kopiaKeysTestIni("$tmp/usb.ini", "[share \"appdata\"]\nmode = snapshot\npartner =\n[app \"kopia-b\"]\nkopia = yes\nfolder = appdata/kopia\n"), true));
    hardeningRm($tmp);
}

/** The review's first point: found by what lies there - after a move, a failed storing away, with Kopia removed or doubled, with Docker off */
function testKopiaKeysFound(): void
{
    $tmp = hardeningTmp('kopia-found');
    $was = $GLOBALS['kopiaKeysFile'] ?? null;
    try {
        $s = kopiaKeysTestIni("$tmp/settings.ini");
        $look = kopiaKeysTestServer($tmp, $s);
        $put = function (string $rel, string $file = 'repository.config') use ($tmp): void { @mkdir("$tmp/cache/appdata/$rel", 0755, true); touch("$tmp/cache/appdata/$rel/$file"); };
        $ways = fn (?array $k, string $id = 'a1b2c3d4'): array => array_map(fn ($w) => [$w['path'] ?? implode(',', $k['env']), $w['kind']], array_column($k['partners'] ?? [], 'ways', 'id')[$id] ?? []);
        $put('kopia');
        $k = $look([]);
        same('kopia found: the container\'s folder goes with its share', [[['appdata/kopia', 'now']], ['appdata', 'Ablage'], true], [$ways($k), $k['looked'], $k['env_sure']]);
        $k = $look(['children' => ['appdata/kopia']]);
        same('kopia found: a dataset of its own stays here - and nothing else goes', [[], true, null], [$ways($k), $k['own'], $k['stored']]);
        // the copy the job leaves beside it when it can't be stored away, or that was put back out of the storeroom
        $put('kopia.before-dataset-20270101-010203');
        $put(OFFICE_STOREROOM . '/run1/restore/abcd/kopia.before-dataset-20270102-010203/sub', 'repository.config.kopia-password');
        $k = $look(['children' => ['appdata/kopia']]);
        same('kopia found: the old folder beside it and the one in the storeroom go', [['appdata/' . OFFICE_STOREROOM . '/run1/restore/abcd/kopia.before-dataset-20270102-010203/sub', 'stored'], ['appdata/kopia.before-dataset-20270101-010203', 'old']], $ways($k));
        hardeningRm("$tmp/cache/appdata/kopia.before-dataset-20270101-010203");
        hardeningRm("$tmp/cache/appdata/" . OFFICE_STOREROOM);
        same('kopia found: both gone - nothing goes, seen at the next look', [], $ways($look(['children' => ['appdata/kopia']])));
        // Kopia moved into another share: its folder from before lies on
        $k = $look(['at' => 'system/kopia', 'children' => []]);
        same('kopia found: Kopia moved - the folder it had goes on travelling', [['appdata/kopia', 'old']], $ways($k));
        same('kopia found: Kopia removed - the same, and no container', [null, [['appdata/kopia', 'old']]], [($k = $look(['docker' => []]))['container'], $ways($k)]);
        $put('kopia-two/config');
        same('kopia found: a second Kopia\'s folder', [['appdata/kopia', 'now'], ['appdata/kopia-two/config', 'old']], $ways($look([])));
        hardeningRm("$tmp/memory.json");
        same('kopia found: Docker off, nothing known from before - the files speak', [[['appdata/kopia', 'old'], ['appdata/kopia-two/config', 'old']], false], [$ways($k = $look(['docker' => null])), $k['env_sure']]);
        // too deep or a file of another name: not Kopia's
        hardeningRm("$tmp/cache/appdata/kopia-two");
        $put('plex/a/b/c/d/e');
        $put('web', 'repository.config.txt');
        same('kopia found: looked at flat, by these two names alone', [['appdata/kopia', 'now']], $ways($look([])));
        // deeper than the search goes: by the mounts of Kopia's containers, then until the files are gone
        $far = 'apps/tools/backup/kopia/config';
        $put($far);
        $put("$far-two");
        $conf = fn (string $rel): array => ['Config' => ['Env' => ['KOPIA_CONFIG_PATH=/config/repository.config']], 'Mounts' => [['Source' => "/mnt/user/appdata/$rel", 'Destination' => '/config']]];
        $two = ['docker' => [['name' => 'kopia', 'image' => 'kopia/kopia'], ['name' => 'kopia-b', 'image' => 'kopia/kopia']], 'look' => fn (string $n) => $conf($n === 'kopia' ? $far : "$far-two")];
        $deep = [["appdata/$far", 'now'], ['appdata/apps/tools/backup/kopia/config-two', 'old'], ['appdata/kopia', 'old']];
        same('kopia found: however deep - the folder each container of Kopia\'s uses', $deep, $ways($look($two)));
        same('kopia found: … Docker off - still known', $deep, $ways($look(['docker' => null])));
        $k = $look(['at' => 'system/kopia']);
        same('kopia found: … Kopia moved - the deep ones go on travelling, nothing is over', [[["appdata/$far", 'old'], ["appdata/$far-two", 'old'], ['appdata/kopia', 'old']], []], [$ways($k), $k['past']]);
        unlink("$tmp/cache/appdata/$far/repository.config");
        same('kopia found: … its file deleted, the folder still there - gone', [["appdata/$far-two", 'old'], ['appdata/kopia', 'old']], $ways($look(['at' => 'system/kopia'])));
        same('kopia found: … the pool asleep - what was known stands', [["appdata/$far-two", 'old'], ['appdata/kopia', 'old']], $ways($look(['at' => 'system/kopia', 'asleep' => ['cache' => true]])));
        hardeningRm("$tmp/cache/appdata/apps");
        same('kopia found: … deleted - over', [['appdata/kopia', 'now']], $ways($look([])));
        // the template with the backup place
        file_put_contents("$tmp/tpl/my-old.xml", '<?xml version="1.0"?><Container><Repository>kopia/kopia</Repository><Config Target="KOPIA_PASSWORD" Type="Variable">made-up</Config></Container>');
        same('kopia found: the template of a Kopia that was removed goes with the backup place', [['KOPIA_PASSWORD', 'env']], $ways($look(['docker' => []]), 'b1b2c3d4'));
        same('kopia found: no Kopia anywhere - nothing to say', null, (function () use ($tmp, $s) {
            $GLOBALS['kopiaKeysFile'] = "$tmp/other.json";
            $x = kopiaKeysTestServer("$tmp/empty", $s);
            return $x(['docker' => []]);
        })());
    } finally {
        if ($was === null) { unset($GLOBALS['kopiaKeysFile']); } else { $GLOBALS['kopiaKeysFile'] = $was; }
        hardeningRm($tmp);
    }
}

/** The second point: asleep, Docker off, a fresh start or a search out of time - what was found stands, nothing is called safe or over */
function testKopiaKeysAsleep(): void
{
    $tmp = hardeningTmp('kopia-asleep');
    $was = $GLOBALS['kopiaKeysFile'] ?? null;
    try {
        $s = kopiaKeysTestIni("$tmp/settings.ini");
        $look = kopiaKeysTestServer($tmp, $s);
        $old = 'kopia.before-dataset-20270101-010203';
        mkdir("$tmp/cache/appdata/$old");
        touch("$tmp/cache/appdata/$old/repository.config");
        $at = ['children' => ['appdata/kopia'], 'truth' => ['arrived' => ['a1b2c3d4' => ['share:appdata' => 500]]], 'now' => 1000];
        $of = fn (?array $k): array => [array_column(array_column($k['partners'] ?? [], 'ways', 'id')['a1b2c3d4'] ?? [], 'path'), array_column($k['partners'] ?? [], 'sure', 'id')['a1b2c3d4'] ?? true, array_column($k['past'] ?? [], 'name'), $k['looked'] ?? null];
        same('kopia asleep: the first look ever, the pool asleep - not known, nothing claimed', [[], false, [], []], $of($look(['asleep' => ['cache' => true]] + $at)));
        $up = $of($k = $look($at));
        same('kopia asleep: … what the first look couldn\'t see is not new at the next one: a transfer before it may have brought it', true, $k['partners'][0]['ways'][0]['got'] ?? null);
        same('kopia asleep: awake - found', [["appdata/$old"], true, [], ['appdata', 'Ablage']], $up);
        same('kopia asleep: the pool asleep - what was found stands, not called over', [["appdata/$old"], false, [], []], $of($look(['asleep' => ['cache' => true]] + $at)));
        $tip = fn (?array $k): array => array_map(fn ($p) => array_column($p['ways'], 'key'), $k['partners'] ?? []);
        same('kopia asleep: Docker off - the same ways, for the Night Watchman too', $tip($look($at)), $tip($look(['docker' => null] + $at)));
        same('kopia asleep: a pool that isn\'t there is no empty share', [["appdata/$old"], false, [], ['Ablage']], $of($look(['mounts' => [['mount' => "$tmp/cache/Ablage", 'fs' => 'zfs', 'source' => 'x']] + [1 => ['mount' => "$tmp/cache", 'fs' => 'zfs', 'source' => 'x']], 'locations' => ['appdata' => ['gone'], 'Ablage' => ['cache']]] + $at)));
        // … and what is new at a later one is: nothing that arrived before the last look that saw all
        $look(['now' => 1100] + $at);
        @mkdir("$tmp/cache/appdata/kopia-neu");
        touch("$tmp/cache/appdata/kopia-neu/repository.config");
        $k = $look(['now' => 1200] + $at);
        same('kopia asleep: a folder made since - nothing brought it yet', ['appdata/kopia-neu' => false, "appdata/$old" => true], array_column($k['partners'][0]['ways'] ?? [], 'got', 'path'));
        hardeningRm("$tmp/cache/appdata/kopia-neu");
        $look($at);
        // deleted, and only then it is over
        hardeningRm("$tmp/cache/appdata/$old");
        same('kopia asleep: deleted while the pool is awake - over, once looked at', [[], true, ['Vault'], ['appdata', 'Ablage']], $of($look(['now' => 2000] + $at)));
        same('kopia asleep: … asleep again: nobody claims it', [[], false, [], []], $of($look(['asleep' => ['cache' => true], 'now' => 2100] + $at)));
        $never = fn (): bool => false;
        $e = false;
        $one = function (array $at, int $time = KOPIA_KEYS_TIME) use ($tmp, $never, &$e): array { return kopiaKeysSearch('appdata', [['mount' => "$tmp/cache", 'fs' => 'zfs']], [], $at, $tmp, $time, $e, $never); };
        same('kopia asleep: a disk the share lies on is not there - not all of it', [true, false], [$one(['cache'])['whole'], $one(['cache', 'disk4'])['whole']]);
        $zfs = fn (array $asleep): bool => kopiaKeysSearch('appdata', [['mount' => "$tmp/cache", 'fs' => 'zfs'], ['mount' => "$tmp/cache/appdata", 'fs' => 'zfs'], ['mount' => "$tmp/disk1", 'fs' => 'xfs']], $asleep, ['disk1'], $tmp, KOPIA_KEYS_TIME, $e, $never)['whole'];
        same('kopia asleep: the share\'s dataset lies on the sleeping pool, whatever the last look says - not all of it', [true, false], [$zfs([]), $zfs(['cache' => true])]);
        // a share too big: a find that takes longer than it may
        mkdir("$tmp/bin");
        file_put_contents("$tmp/bin/find", "#!/bin/sh\nexec sleep 20\n");
        chmod("$tmp/bin/find", 0755);
        $GLOBALS['kopiaKeysFind'] = "$tmp/bin/find";
        try {
            $late = $one(['cache'], 1);
        } finally {
            unset($GLOBALS['kopiaKeysFind']);
        }
        same('kopia asleep: a search out of time is not all of it', ['found' => [], 'whole' => false, 'late' => true, 'asleep' => []], $late);
        // ZFS snapshots shown in the share (snapdir=visible): never looked into
        foreach (['.zfs/snapshot/a/kopia', 'sub/.zfs/snapshot'] as $d) {
            @mkdir("$tmp/cache/appdata/$d", 0755, true);
            touch("$tmp/cache/appdata/$d/repository.config");
        }
        same('kopia asleep: a snapshot folder in the share is none of it', ['found' => [], 'whole' => true, 'late' => false, 'asleep' => []], $one(['cache']));
    } finally {
        if ($was === null) { unset($GLOBALS['kopiaKeysFile']); } else { $GLOBALS['kopiaKeysFile'] = $was; }
        hardeningRm($tmp);
    }
}

/** «Change the keys, let the old copies be deleted»: only where they really arrived, once they go there no more - and once a copy without them is there */
function testKopiaKeysPast(): void
{
    $tmp = hardeningTmp('kopia-keys-past');
    $s = kopiaKeysTestIni("$tmp/settings.ini");
    hardeningRm($tmp);
    $fold = [['share' => 'appdata', 'rel' => 'kopia', 'path' => 'appdata/kopia', 'kind' => 'now', 'own' => false, 'since' => 0]];
    $env = ['names' => [], 'since' => 0, 'sure' => true];
    $all = ['appdata' => true, 'Ablage' => true];
    $truth = fn (?int $at): array => ['arrived' => $at === null ? [] : ['a1b2c3d4' => ['share:appdata' => $at]], 'children' => []];
    $go = fn (array $f, array $t, array $whole = ['appdata' => true, 'Ablage' => true]): array => kopiaKeysPartners($s, $f, $env, $whole, $t);
    $say = fn (array $sent, array $f, array $t): array => array_map(fn ($x) => [$x['name'], $x['shares'], $x['ready']], kopiaKeysPast($sent, $go($f, $t), $s, $t));
    same('kopia past: the folder with its share to one partner, the template with the backup place to another; what really arrived',
        [['Vault', ['folder|appdata/kopia' => true]], ['Attic', ['env' => false]]], array_map(fn ($p) => [$p['name'], array_column($p['ways'], 'got', 'key')], kopiaKeysPartners($s, $fold, ['names' => ['B2_KEY']] + $env, $all, $truth(100))));
    same('kopia past: a pair that ended gets nothing', [], kopiaKeysPartners($s, $fold, $env, $all, $truth(100), ['a1b2c3d4']));
    same('kopia past: there only since 200, the newest copy began at 100 - not there yet', false, $go([['since' => 200] + $fold[0]], $truth(100))[0]['ways'][0]['got']);
    $none = kopiaKeysSent([], $go($fold, $truth(null)), 50);
    same('kopia past: set to go there, nothing arrived - nothing noted', [], $none);
    $sent = kopiaKeysSent([], $go($fold, $truth(100)), 150);
    same('kopia past: arrived and still going - the way to keep them here comes first', [], $say($sent, $fold, $truth(100)));
    $over = kopiaKeysSent($sent, $go([], $truth(100)), 200);
    same('kopia past: they go there no more - first a backup', [['Vault', ['appdata'], false]], $say($over, [], $truth(100)));
    same('kopia past: a run that began before that arrived - still first a backup; one that began after it: now the old copies', [false, true], [$say($over, [], $truth(199))[0][2], $say($over, [], $truth(201))[0][2]]);
    same('kopia past: the share no longer goes there at all - there will be no such run', true, kopiaKeysPast($over, [], array_diff_key($s, ['share|appdata' => 1]), $truth(100))[0]['ready'] ?? null);
    same('kopia past: not all looked at - nothing ends', $sent, kopiaKeysSent($sent, $go([], $truth(100), ['appdata' => false, 'Ablage' => true]), 200));
    same('kopia past: … and nothing that had ended is said', [], kopiaKeysPast($over, $go([], $truth(100), ['appdata' => false, 'Ablage' => true]), $s, $truth(100)));
    // share by share: another share of the same partner that can't be looked at changes nothing for this one
    $two = ['share|Filme' => ['mode' => ['snapshot'], 'partner' => ['a1b2c3d4']]] + $s;
    $rows = kopiaKeysPartners($two, [], $env, $all, $truth(100));
    same('kopia past: another share of that partner not looked at - this one ends and is said all the same', [['Filme'], 200, ['Vault']],
        [$rows[0]['unsure'] ?? null, ($x = kopiaKeysSent($sent, $rows, 200))['a1b2c3d4']['ways']['folder|appdata/kopia']['ended'], array_column(kopiaKeysPast($x, $rows, $two, $truth(100)), 'name')]);
    $back = kopiaKeysSent($over, $go($fold, $truth(100)), 300);
    same('kopia past: back again - its end is taken back; stopped a second time: said anew, from then on', [null, 400], [$back['a1b2c3d4']['ways']['folder|appdata/kopia']['ended'], kopiaKeysPast(kopiaKeysSent($back, $go([], $truth(100)), 400), [], $s, $truth(100))[0]['ended']]);
    // the same partner paired anew: another id, the same name
    $new = ['d1b2c3d4' => ['name' => 'Vault'] + $sent['a1b2c3d4']];
    same('kopia past: paired anew and it gets the keys - only that is said', [], $say(kopiaKeysSent($new, $go($fold, $truth(100)), 200), $fold, $truth(100)));
    same('kopia past: paired anew, both ended - one entry with both', [['a1b2c3d4', 'd1b2c3d4']], array_column(kopiaKeysPast(kopiaKeysSent($new + $sent, [], 200), [], $s, $truth(300)), 'ids'));
    // two partners that are both paired and have the same name
    $twins = ['partner|d1b2c3d4' => $s['partner|a1b2c3d4'], 'share|appdata' => ['partner' => ['a1b2c3d4', 'd1b2c3d4']] + $s['share|appdata']] + $s;
    $both = kopiaKeysSent($new + $sent, [], 200);
    same('kopia past: two partners of one name, both paired - two entries; one of them still gets them: the other is said all the same', [[['a1b2c3d4'], ['d1b2c3d4']], [['a1b2c3d4']]],
        [array_column(kopiaKeysPast($both, [], $twins, $truth(300)), 'ids'), array_column(kopiaKeysPast($both, array_slice(kopiaKeysPartners($twins, $fold, $env, $all, $truth(300)), 0, 1), $twins, $truth(300)), 'ids')]);

    // what the history says: a unit that arrived once did, however the tries after it went
    $tmp = hardeningTmp('kopia-arrived');
    mkdir("$tmp/state");
    $run = fn (int $at, array $p): string => json_encode(['run' => "r$at", 'result' => 'ok', 'started' => $at, 'finished' => $at + 50, 'partner' => ['partners' => [['id' => 'a1b2c3d4', 'name' => 'Vault']]] + $p]) . "\n";
    file_put_contents("$tmp/state/history.jsonl", $run(1000, ['done' => [['id' => 'a1b2c3d4', 'unit' => 'share:appdata', 'bytes' => 1]]]) . $run(2000, ['failed' => [['id' => 'a1b2c3d4', 'unit' => 'share:appdata', 'why' => 'link_lost']]]));
    $t = backupTruth($tmp, "$tmp/none", "$tmp/none");
    same('kopia past: the newest try failed - what arrived before is not forgotten', [false, 1000], [$t['partner']['a1b2c3d4']['share:appdata']['ok'] ?? null, $t['arrived']['a1b2c3d4']['share:appdata'] ?? null]);
    hardeningRm($tmp);
}

/** Advised and done is no warning: Kopia's folder as a dataset stays here - missing in the partner's copy all the same, and every desk says so; only nobody is warned, and the engine is told it was said */
function testKopiaKeysStays(): void
{
    $tmp = hardeningTmp('kopia-stays');
    $was = $GLOBALS['kopiaKeysFile'] ?? null;
    try {
        $s = kopiaKeysTestIni("$tmp/settings.ini");
        $fold = [['share' => 'appdata', 'rel' => 'kopia/config', 'path' => 'appdata/kopia/config', 'kind' => 'now', 'own' => true, 'since' => 0]];
        $binds = fn (string $name, string $path): array => [['name' => 'kopia', 'binds' => [['share' => 'appdata', 'path' => 'kopia']]], ['name' => $name, 'binds' => [['share' => 'appdata', 'path' => $path]]]];
        same('kopia stays: its own dataset; one that looks at all of appdata is no other user; another app in it is: then it is missed', [['appdata/kopia'], ['appdata/kopia'], []],
            [kopiaKeysStays($fold, ['appdata/kopia'], [], ['kopia']), kopiaKeysStays($fold, ['appdata/kopia'], $binds('krusader', ''), ['kopia']), kopiaKeysStays($fold, ['appdata/kopia'], $binds('web', 'kopia/html'), ['kopia'])]);
        $in = fn (string $rel, array $kids, array $binds = []): array => kopiaKeysStays([['rel' => $rel, 'path' => "appdata/$rel"] + $fold[0]], $kids, $binds, ['kopia']);
        same('kopia stays: a dataset it only lies in beside other things is not its own - a folder itself, one its container names as a whole: is', [[], ['appdata/tools/conf'], ['appdata/sicherung']],
            [$in('tools/kopia/config', ['appdata/tools']), $in('tools/conf', ['appdata/tools', 'appdata/tools/conf']), $in('sicherung/config', ['appdata/sicherung'], [['name' => 'kopia', 'binds' => [['share' => 'appdata', 'path' => 'sicherung']]]])]);
        mkdir("$tmp/state");
        $GLOBALS['kopiaKeysFile'] = "$tmp/memory.json";
        $left = fn (string $f): array => ['id' => 'a1b2c3d4', 'unit' => 'share:appdata', 'dataset' => "cache/appdata/$f", 'folder' => $f];
        file_put_contents("$tmp/state/history.jsonl", json_encode(['run' => 'r1', 'result' => 'ok', 'started' => 1000, 'finished' => 1050,
            'partner' => ['partners' => [['id' => 'a1b2c3d4', 'name' => 'Vault']], 'done' => [['id' => 'a1b2c3d4', 'unit' => 'share:appdata', 'bytes' => 1]], 'left_out' => [$left('kopia'), $left('fotos')]]]) . "\n");
        $t = backupTruth($tmp, "$tmp/none", "$tmp/none");
        $lacks = fn (array $stays): array => array_merge(...array_column(backupPartnerLeft($s, $t, [], [], $stays)['partners'] ?? [], 'list'));
        same('kopia stays: before the advice a warning names both, after it only the other folder', [['appdata/kopia', 'appdata/fotos'], ['appdata/fotos']], [$lacks([]), $lacks(['appdata/kopia'])]);
        same('kopia stays: missing there is missing - in what every desk goes by, on purpose or not', [['appdata/kopia', 'appdata/fotos'], ['kopia', 'fotos']],
            [$t['partner']['a1b2c3d4']['share:appdata']['left'] ?? null, backupProtectionPartners($s, ['share' => 'appdata', 'rel' => ''], $t + ['children' => []])[0]['lacks'] ?? null]);
        // the engine's own note of what it said once
        file_put_contents("$tmp/state/partner-left.json", json_encode(['a1b2c3d4' => ['share:appdata' => ['cache/appdata/fotos']], 'zz' => 1]));
        $mounts = [['mount' => '/mnt/cache/appdata/kopia', 'fs' => 'zfs', 'source' => 'cache/appdata/kopia'], ['mount' => '/mnt/cache/appdata/web', 'fs' => 'zfs', 'source' => 'cache/appdata/web']];
        kopiaKeysEngine($s, ['appdata/kopia'], $mounts, "$tmp/state");
        same('kopia stays: the engine\'s note has it beside what it said before, and nothing else of it changes', ['a1b2c3d4' => ['share:appdata' => ['cache/appdata/fotos', 'cache/appdata/kopia']], 'zz' => 1], readJson("$tmp/state/partner-left.json"));
        // a run that ends between the reading and the writing: what it noted stays, and the next look adds to that
        $file = "$tmp/state/partner-left.json";
        $old = '{"a1b2c3d4":{"share:appdata":["cache/appdata/fotos"]}}';
        $run = '{"a1b2c3d4":{"share:appdata":["cache/appdata/neu"]}}';
        $race = function (array $answers, int $writes) use ($s, $mounts, $tmp, $file, $old, $run): array {
            file_put_contents($file, $old);
            $n = 0;
            kopiaKeysEngine($s, ['appdata/kopia'], $mounts, "$tmp/state", function () use (&$n, $answers, $writes, $file, $run): bool {
                if (++$n === $writes) {
                    file_put_contents($file, $run);
                }
                return $answers[$n - 1] ?? false;
            });
            return [$n, (string) file_get_contents($file)];
        };
        same('kopia stays: an engine running - not touched; one that started while he was at it - nothing written; one that ran and ended meanwhile - its note stays', [[1, $old], [2, $old], [2, $run]],
            [$race([true], 0), $race([false, true], 0), $race([false, false], 2)]);
        same('kopia stays: ended before he read - added to what it noted', [2, ['a1b2c3d4' => ['share:appdata' => ['cache/appdata/neu', 'cache/appdata/kopia']]]], (function () use ($race): array {
            [$n, $raw] = $race([false, false], 1);
            return [$n, json_decode($raw, true)];
        })());
        $src = (string) file_get_contents(OFFICE_DIR . '/backup/backup.sh');
        check('kopia stays: … in the shape the engine reads', str_contains($src, '.[$id][$u] // [] | if type == "array"') && str_contains($src, '"$UB_STATE/partner-left.json"') && str_contains($src, 'grep -Fxq -- "$ds" <<<"$told" && continue'));
        // the engine's own filter goes on from what he wrote: the partner it left empty itself ({"<id>":{}}), an empty file, none
        $src0 = (string) file_get_contents(OFFICE_DIR . '/backup/backup.sh');
        preg_match("/partner_state_set partner-left\\.json '([^']+)'/", $src0, $filter);
        $jq = function (string $v) use ($file, $filter): array {
            exec('jq -c --argjson v ' . escapeshellarg($v) . ' ' . escapeshellarg($filter[1] ?? 'error') . ' ' . escapeshellarg($file) . ' 2>&1', $out, $code);
            return [$code, implode("\n", $out)];
        };
        $says = '{"id":"c1b2c3d4","unit":"vm:v1","left":["cache/domains/v1/x"]}';
        $shape = function (string $was) use ($s, $mounts, $tmp, $file, $jq, $says): array {
            file_put_contents($file, $was);
            kopiaKeysEngine($s, ['appdata/kopia'], $mounts, "$tmp/state", fn () => false);
            return [trim((string) file_get_contents($file)), $jq($says)];
        };
        $own = '"a1b2c3d4":{"share:appdata":["cache/appdata/kopia"]}';
        $then = ',"c1b2c3d4":{"vm:v1":["cache/domains/v1/x"]}}';
        same('kopia stays: an empty partner stays an object, and the engine writes on', ['{"c1b2c3d4":{},' . $own . '}', [0, '{"c1b2c3d4":{"vm:v1":["cache/domains/v1/x"]},' . $own . '}']], $shape('{"c1b2c3d4":{}}'));
        same('kopia stays: … after an empty file, or one with an empty list in it', [['{' . $own . '}', [0, '{' . $own . $then]], ['{' . $own . '}', [0, '{' . $own . $then]]], [$shape(''), $shape('{"a1b2c3d4":[]}')]);
        file_put_contents("$tmp/state/partner-left.json", 'broken');
        kopiaKeysEngine($s, ['appdata/kopia'], $mounts, "$tmp/state");
        same('kopia stays: a file that can\'t be read is left alone', 'broken', file_get_contents("$tmp/state/partner-left.json"));
    } finally {
        if ($was === null) { unset($GLOBALS['kopiaKeysFile']); } else { $GLOBALS['kopiaKeysFile'] = $was; }
        hardeningRm($tmp);
    }
}

/** Kopia in Compose: its container away for a moment or for weeks, its stack still there - nothing is over; a password in its files is known as a fact, never as a value */
function testKopiaKeysStacks(): void
{
    $tmp = hardeningTmp('kopia-stacks');
    $was = $GLOBALS['kopiaKeysFile'] ?? null;
    try {
        $s = kopiaKeysTestIni("$tmp/settings.ini");
        $n = 0;
        $awake = fn (string $path): bool => false;
        $of = function (string $yaml, string $env = '', array $more = []) use ($tmp, &$n, $awake): array {
            $root = "$tmp/projects" . ++$n;
            mkdir("$root/backup", 0755, true);
            file_put_contents("$root/backup/compose.yaml", $yaml);
            $env === '' || file_put_contents("$root/backup/.env", $env);
            foreach ($more as $f => $text) {
                file_put_contents("$root/backup/$f", $text);
            }
            $x = kopiaKeysStacks($root, [], $awake);
            check('kopia stacks: never a value (' . $n . ')', !str_contains((string) json_encode($x), 'made-up'));
            return [$x['there'], $x['names'], $x['sure']];
        };
        $kopia = fn (string $in): string => "services:\n  web:\n    image: nginx\n    environment:\n      B2_KEY: made-up\n  kopia:\n    image: kopia/kopia:latest\n$in";
        same('kopia stacks: another service\'s key is none of Kopia\'s; no Kopia in it at all', [[true, [], true], [false, [], true]],
            [$of($kopia("    command: server start\n")), $of("services:\n  web:\n    image: nginx\n    environment:\n      KOPIA_PASSWORD: made-up\n")]);
        same('kopia stacks: written there - as a pair, in a list, among the arguments; commented out: not', [[true, ['KOPIA_PASSWORD'], true], [true, ['B2_KEY', 'KOPIA_PASSWORD'], true], [true, ['--password'], true], [true, ['--password'], true], [true, [], true]],
            [$of($kopia("    environment:\n      KOPIA_PASSWORD: 'made-up'\n      TZ: x\n")), $of($kopia("    environment:\n      - \"KOPIA_PASSWORD=made-up\"\n      - B2_KEY=made-up\n      - AWS_SECRET_ACCESS_KEY=\n")),
             $of($kopia("    command:\n      - server\n      - --password=made-up\n    ports:\n      - 51515:51515\n")), $of($kopia("    command: [\"server\", \"--password\", \"made-up\"]\n")), $of($kopia("    environment:\n#      KOPIA_PASSWORD: made-up\n      TZ: x\n"))]);
        $from = "    environment:\n      KOPIA_PASSWORD: \${KOPIA_PW}\n";
        same('kopia stacks: from the stack\'s variables - with a value, without one, a default; not in them: not known', [[true, ['KOPIA_PASSWORD'], true], [true, [], true], [true, ['KOPIA_PASSWORD'], true], [true, [], false]],
            [$of($kopia($from), "KOPIA_PW=made-up\n"), $of($kopia($from), "KOPIA_PW=\n"), $of($kopia(str_replace('KOPIA_PW}', 'KOPIA_PW:-made-up}', $from))), $of($kopia($from), "OTHER=1\n")]);
        same('kopia stacks: the name alone is the stack\'s own variable; an env file; one that isn\'t there: not known; an argument from a variable', [[true, ['KOPIA_PASSWORD'], true], [true, ['KOPIA_PASSWORD'], true], [true, [], false], [true, [], false], [true, ['--password'], true]],
            [$of($kopia("    environment:\n      - KOPIA_PASSWORD\n"), "KOPIA_PASSWORD=made-up\n"), $of($kopia("    env_file:\n      - kopia.env\n"), '', ['kopia.env' => "KOPIA_PASSWORD=made-up\n"]), $of($kopia("    env_file: kopia.env\n")),
             $of($kopia("    command: server --password=\${PW}\n")), $of($kopia("    command: server --password=\${PW}\n"), "PW=made-up\n")]);
        mkdir("$tmp/far");
        mkdir("$tmp/asleep/backup", 0755, true);
        file_put_contents("$tmp/asleep/backup/indirect", "$tmp/far\n");
        file_put_contents("$tmp/far/compose.yaml", $kopia($from));
        same('kopia stacks: its files on a share - read there; asleep: not woken, not known', [[true, false], [false, false]], array_map(function (callable $a) use ($tmp): array {
            $x = kopiaKeysStacks("$tmp/asleep", [], $a);
            return [$x['there'], $x['sure']];
        }, [$awake, fn (string $p): bool => str_starts_with($p, "$tmp/far")]));

        // the look: up, then «Compose Down»
        $look = kopiaKeysTestServer($tmp, $s);
        touch("$tmp/cache/appdata/kopia/repository.config");
        $at = ['truth' => ['arrived' => ['a1b2c3d4' => ['share:appdata' => 500], 'b1b2c3d4' => ['place' => 500, 'share:Ablage' => 500]]], 'env' => ['KOPIA_CONFIG_PATH=/config/repository.config', 'KOPIA_PASSWORD=made-up']];
        $says = fn (?array $k): array => [$k['container'] ?? null, $k['path'] ?? null, $k['env'] ?? null, $k['env_sure'] ?? null, array_column($k['past'] ?? [], 'name'), array_column($k['folders'] ?? [], 'kind')];
        mkdir("$tmp/stacks/backup", 0755, true);
        file_put_contents("$tmp/stacks/backup/compose.yaml", $kopia("    environment:\n      KOPIA_PASSWORD: made-up\n"));
        $up = $says($look(['now' => 1000] + $at));
        $down = ['docker' => [['name' => 'web', 'image' => 'nginx']]];
        same('kopia stacks: the container down, the stack there - still Kopia, its folder its own, its keys still going, nothing over', [$up, ['kopia', 'appdata/kopia', ['KOPIA_PASSWORD'], true, [], ['now']]], [$says($look(['now' => 2000] + $down + $at)), $up]);
        file_put_contents("$tmp/stacks/backup/compose.yaml", $kopia($from));
        same('kopia stacks: … its password from a variable nobody here knows: not known, and not over', ['kopia', 'appdata/kopia', ['KOPIA_PASSWORD'], false, [], ['now']], $says($look(['now' => 3000] + $down + $at)));
        hardeningRm("$tmp/stacks/backup");
        same('kopia stacks: the stack deleted too - over, for both', [null, null, [], true, ['Attic'], ['old']], $says($look(['now' => 4000] + $down + $at)));
        // another manager's stack: known from the container's own labels
        $label = ['Config' => ['Env' => $at['env'], 'Labels' => ['com.docker.compose.project.config_files' => "$tmp/dockge/compose.yaml"]], 'Mounts' => [['Source' => '/mnt/user/appdata/kopia', 'Destination' => '/config']]];
        mkdir("$tmp/dockge");
        file_put_contents("$tmp/dockge/compose.yaml", $kopia("    environment:\n      KOPIA_PASSWORD: made-up\n"));
        $look(['now' => 5000, 'look' => fn () => $label] + $at);
        same('kopia stacks: a stack of another manager, by the container\'s labels', [['kopia', 'appdata/kopia', ['KOPIA_PASSWORD'], true, [], ['now']], null],
            [$says($look(['now' => 6000] + $down + $at)), (function () use ($look, $down, $at, $tmp, $says) { unlink("$tmp/dockge/compose.yaml"); return $says($look(['now' => 7000] + $down + $at))[0]; })()]);
    } finally {
        if ($was === null) { unset($GLOBALS['kopiaKeysFile']); } else { $GLOBALS['kopiaKeysFile'] = $was; }
        hardeningRm($tmp);
    }
}

/** Looked for in the background, by a job of its own: when, how often, what it writes - and that a page never looks itself */
function testKopiaKeysBackground(): void
{
    $tmp = hardeningTmp('kopia-background');
    $keep = array_intersect_key($GLOBALS, array_flip(['kopiaKeysFile', 'kopiaKeysLaunch', 'kopiaKeysAsked', 'kopiaKeysFind', 'backupDeclineDir', 'cacheRunDir']));
    try {
        $s = kopiaKeysTestIni("$tmp/settings.ini");
        $look = kopiaKeysTestServer($tmp, $s);
        // a data folder without his own folder in it
        $GLOBALS['kopiaKeysFile'] = "$tmp/data/backup/kopia-keys.json";
        $asked = 0;
        $GLOBALS['kopiaKeysLaunch'] = function (string $job, array $args) use (&$asked): void { $asked += $job === 'backup-kopia-keys' && ($args[3] ?? null) === 'backup-kopia-keys' && count($args) === 5 ? 1 : 100; };
        unset($GLOBALS['kopiaKeysAsked']);
        $old = 'kopia.before-dataset-20270101-010203';
        mkdir("$tmp/cache/appdata/$old");
        touch("$tmp/cache/appdata/$old/repository.config");
        mkdir("$tmp/bin");
        file_put_contents("$tmp/bin/find", "#!/bin/sh\necho x >>$tmp/finds\nexec find \"\$@\"\n");
        chmod("$tmp/bin/find", 0755);
        $GLOBALS['kopiaKeysFind'] = "$tmp/bin/find";
        $finds = fn (): int => substr_count((string) @file_get_contents("$tmp/finds"), 'x');
        $h = ['targets' => [], 'truth' => ['arrived' => []], 'children' => [], 'ended' => [], 'binds' => [], 'held' => fn () => false, 'state' => "$tmp/state", 'purges' => [], 'docker' => []];
        $k = kopiaKeysKept($s, false, $h);
        same('kopia background: nobody looked yet - not known, his container by its name; the page looks at nothing itself and asks for the job, once', ['kopia', [], false, 0, [['Vault', false], ['Attic', false]], 1, 0],
            [$k['container'], $k['folders'], $k['env_sure'], $k['time'], array_map(fn ($p) => [$p['name'], $p['sure']], $k['partners']), (function () use ($s, $h, &$asked): int { kopiaKeysKept($s, false, $h); return $asked; })(), $finds()]);
        same('kopia background: … and the Night Watchman asks for nothing', 1, (function () use ($s, $h, &$asked): int { unset($GLOBALS['kopiaKeysAsked']); kopiaKeysKept($s, null, $h); return $asked; })());
        $look([]);
        $st = @stat("$tmp/data/backup");
        $file = "$tmp/data/backup/kopia-keys.json";
        same('kopia background: the job makes his folder, for root alone, and writes what it found', [0700, 0600, [$old => 0]], [($st['mode'] ?? 0) & 0777, (@stat($file)['mode'] ?? 0) & 0777, kopiaKeysMemory()['found']['appdata'] ?? null]);
        $n = $finds();
        check('kopia background: … by looking', $n > 0);
        $look(['read' => true]);
        same('kopia background: a page that reads it looks at nothing', $n, $finds());

        // when it is due
        $m = ['time' => 10000, 'stamp' => 'a', 'found' => ['appdata' => ['x' => 0]], 'looks' => ['appdata' => ['asleep' => ['disk4']]], 'env' => ['docker' => false]] + kopiaKeysMemory();
        mkdir("$tmp/state");
        $due = fn (array $more = [], bool $open = false, array $mem = [], string $stamp = 'a') => kopiaKeysDue($mem + $m, $stamp, $open, $more + ['now' => 10700, 'asleep' => ['disk4' => true], 'docker' => null] + $h);
        same('kopia background: a good look holds - until a day is over, what goes changed, or nobody looked yet', [null, null, 'day', 'new', 'new'], [$due(), $due(['now' => 10000 + 86399]), $due(['now' => 10000 + 86400]), $due([], false, [], 'b'), $due([], false, ['time' => 0])]);
        same('kopia background: somebody opens the setup - not twice in ten minutes', ['open', null], [$due([], true), $due(['now' => 10599], true)]);
        same('kopia background: Docker answers again, the disk it waited for is awake, Ms. Dustdevil emptied something since - before: no', ['docker', 'awake', 'purge', null],
            [$due(['docker' => []]), $due(['asleep' => ['disk4' => false]]), $due(['purges' => [['finished' => 10100]]]), $due(['purges' => [['finished' => 9000], ['finished' => null]]])]);
        touch("$tmp/state/last-run.json", 10300);
        same('kopia background: after a backup run - never while the engine is at it', ['run', null], [$due(), $due(['held' => fn () => true])]);
        $asked = 0;
        unset($GLOBALS['kopiaKeysAsked']);
        foreach ([['a', 'day', 0], ['a', 'day', 3599], ['a', 'open', 30], ['a', 'open', 90], ['b', 'new', 91], ['b', 'day', 3000], ['b', 'day', 3700]] as [$stamp, $why, $t]) {
            kopiaKeysAsk($stamp, $why, 1e6 + $t);
            $seen[] = $asked;
        }
        same('kopia background: handed over once an hour for the same thing, for somebody at the setup once a minute, at once when it changed', [1, 1, 1, 2, 3, 3, 4], $seen);

        // a share too big: remembered with its day, and left alone until that is over
        file_put_contents("$tmp/bin/slow", "#!/bin/sh\necho x >>$tmp/finds\nexec sleep 20\n");
        chmod("$tmp/bin/slow", 0755);
        $GLOBALS['kopiaKeysFind'] = "$tmp/bin/slow";
        $one = ['share|Ablage' => ['mode' => ['off']]] + array_diff_key($s, ['partner|b1b2c3d4' => 1]);
        $slow = kopiaKeysTestServer($tmp, $one);
        $GLOBALS['kopiaKeysFile'] = "$tmp/data/backup/kopia-keys.json";
        $slow(['now' => 20000, 'time' => 1]);
        $n = $finds();
        $late = kopiaKeysMemory()['looks']['appdata'] ?? null;
        $slow(['now' => 20000 + 86399, 'time' => 1]);
        $still = [$finds() - $n, kopiaKeysMemory()['looks']['appdata']['at'] ?? null, array_keys(kopiaKeysMemory()['found']['appdata'] ?? [])];
        $slow(['now' => 20000 + 86400, 'time' => 1]);
        same('kopia background: a share too big to be looked through in time - noted with its day, not tried again before the day is over, what was found before stands', [true, false, 20000, [0, 20000, [$old]], true],
            [$late['late'] ?? null, $late['whole'] ?? null, $late['at'] ?? null, $still, $finds() > $n]);

        // the array is being stopped: nothing written, and agent.sh knows the job
        $was = (string) file_get_contents($file);
        $GLOBALS['cacheRunDir'] = "$tmp/run";
        $t = microtime(true);
        $r = kopiaKeysLook($one, ['now' => 400000, 'docker' => [], 'asleep' => [], 'mounts' => [['mount' => "$tmp/cache", 'fs' => 'zfs', 'source' => 'cache']], 'locations' => ['appdata' => ['cache']], 'templates' => "$tmp/tpl", 'stacks' => "$tmp/stacks",
            'mnt' => $tmp, 'time' => 15, 'stopping' => fn () => is_file("$tmp/run/keys.open") && microtime(true) - $t > 0.3] + $h);
        same('kopia background: at the array stop the search ends at once, nothing is written, its marker is gone', [null, true, true, false], [$r, microtime(true) - $t < 4, $was === file_get_contents($file), is_file("$tmp/run/keys.open")]);
        $sh = (string) file_get_contents(OFFICE_DIR . '/plugin/scripts/agent.sh');
        check('kopia background: agent.sh ends the job its marker names, with TERM', str_contains($sh, '"$RUN/keys.open"') && str_contains($sh, '"$f" != */keys.open'));
        check('kopia background: marker and script have their line in the RAM folder\'s audit', !array_filter(['keys.open', 'backup-kopia-keys.sh'], fn ($n) => !array_filter(array_keys(RUNDIR_FILES), fn ($p) => preg_match('#^(?:' . $p . ')$#D', $n))));
        $src = (string) file_get_contents(OFFICE_DIR . '/agent/desks/backup.php');
        check('kopia background: the job, its tick, and the setup that asks for a fresh look', str_contains($src, "'backup-kopia-keys' => fn (array \$args) => kopiaKeysJob(\$args)") && str_contains($src, "        kopiaKeysTick();") && str_contains($src, 'kopiaKeysKept(backupReadSettings("$data/settings.ini"), true);'));
        $letgo = desks()['backup']['letgo']['files']();
        check('kopia background: let go - where the keys went stays, as what «I know, thanks» was said to does', !in_array(kopiaKeysFile(), $letgo, true) && !in_array(DATA_DIR . '/backup/kopia-keys.json', $letgo, true));

        // «I know, thanks» holds while the way is there
        $GLOBALS['backupDeclineDir'] = "$tmp/declined";
        $way = fn (string $path): array => ['what' => 'folder', 'path' => $path, 'share' => 'appdata'];
        $row = fn (array $ways, array $unsure = []): array => ['id' => 'a1b2c3d4', 'name' => 'Vault', 'ways' => $ways, 'unsure' => $unsure, 'env_unsure' => false];
        $said = ['a1b2c3d4|goes|appdata/kopia', 'a1b2c3d4|goes|env:B2_KEY', 'ab12cd34|goes|appdata/kopia', 'a1b2c3d4|past|77'];
        $k = ['partners' => [$row([$way('appdata/kopia'), ['what' => 'env']])], 'env' => ['B2_KEY'], 'disks' => [['id' => 'ab12cd34', 'name' => 'Stick']], 'usb' => ['ids' => ['ab12cd34'], 'folders' => [$way('appdata/kopia')], 'env' => false, 'sure' => true]];
        same('kopia known: as long as it goes; over for certain - forgotten; not looked at - kept; a disk by itself', [$said, [$said[2], $said[3]], [$said[0], $said[2], $said[3]], [$said[0], $said[1], $said[3]], $said],
            [kopiaKeysKnown($said, $k), kopiaKeysKnown($said, ['partners' => []] + $k), kopiaKeysKnown($said, ['partners' => [$row([], ['appdata'])]] + $k), kopiaKeysKnown($said, ['usb' => null] + $k), kopiaKeysKnown($said, ['usb' => ['folders' => [], 'sure' => false] + $k['usb']] + $k)]);
        backupDeclineWrite(['notice|kopia_keys_known' => ['value' => $said, 'time' => 5], 'share|x|mode' => ['value' => 'off', 'time' => 6]]);
        $gone = backupKopiaKeys($s, ['partners' => []] + $k)['known'];
        same('kopia known: … and what is forgotten is off the disk - going there again one day, it is said again', [[$said[2], $said[3]], [$said[2], $said[3]], 'off', [$said[2], $said[3]]],
            [$gone, backupDeclined()['notice|kopia_keys_known']['value'] ?? null, backupDeclined()['share|x|mode']['value'] ?? null, backupKopiaKeys($s, $k)['known']]);
    } finally {
        foreach (['kopiaKeysFile', 'kopiaKeysLaunch', 'kopiaKeysAsked', 'kopiaKeysFind', 'backupDeclineDir', 'cacheRunDir'] as $g) {
            if (array_key_exists($g, $keep)) { $GLOBALS[$g] = $keep[$g]; } else { unset($GLOBALS[$g]); }
        }
        hardeningRm($tmp);
    }
}

/** «Make it a dataset of its own…» went through: the engine knows it before the next run can begin, and the look is asked for - whoever has the page open */
function testKopiaKeysMade(): void
{
    $tmp = hardeningTmp('kopia-made');
    $names = ['kopiaKeysFile', 'kopiaKeysLaunch', 'kopiaKeysAsked', 'kopiaKeysMade', 'rs'];
    $keep = array_intersect_key($GLOBALS, array_flip($names));
    try {
        $s = kopiaKeysTestIni("$tmp/settings.ini");
        kopiaKeysTestServer($tmp, $s)([]);
        $state = "$tmp/ub/state";
        mkdir($state, 0700, true);
        mkdir("$tmp/data", 0700);
        $GLOBALS['rs'] = ['data' => "$tmp/data/restore", 'job_file' => "$tmp/data/restore-job.json", 'ub_data' => "$tmp/ub"] + ($GLOBALS['rs'] ?? []);
        $mount = fn (string $f): array => ['mount' => "/mnt/cache/appdata/$f", 'fs' => 'zfs', 'source' => "cache/appdata/$f"];
        $left = fn (): ?array => readJson("$state/partner-left.json");
        $asked = [];
        $fails = false;
        $GLOBALS['kopiaKeysLaunch'] = function (string $job, array $args) use (&$asked, &$fails, $state, $left): void {
            $asked[] = [end($args), flockHeld("$state/lock"), $left()];
            if ($fails) {
                throw new Problem('at_missing');
            }
        };
        $run = function (string $kind, array $kids, bool $good = true) use ($s, $state, $mount, $tmp, &$asked): array {
            $asked = [];
            unset($GLOBALS['kopiaKeysAsked']);
            @unlink("$state/partner-left.json");
            $GLOBALS['kopiaKeysMade'] = ['settings' => $s, 'state' => $state, 'children' => array_map(fn ($f) => "appdata/$f", $kids), 'mounts' => array_map($mount, $kids), 'binds' => [], 'targets' => [], 'truth' => ['arrived' => []], 'ended' => []];
            $id = rsLaunch(['kind' => $kind, 'what' => 'appdata/kopia', 'target' => [], 'method' => $kind, 'stamp' => '20270101-160000', 'blockers' => [], 'sizes' => [], 'downtime' => 0, 'after' => [], 'putback_of' => null,
                'steps' => [['do' => 'aside', 'path' => "$tmp/nothing", 'to' => "$tmp/nothing.aside"] + ($good ? ['optional' => true] : [])]], false);
            rsJob([$id]);
            return [rsJournal($id)['result'] ?? null, $asked];
        };
        $told = ['a1b2c3d4' => ['share:appdata' => ['cache/appdata/kopia']]];
        same('kopia made: the engine was told before its lock was let go, then the look asked for, once', ['ok', [['new', false, $told]]], $run('make_dataset', ['kopia']));
        $src = (string) file_get_contents(OFFICE_DIR . '/agent/desks/restore.php');
        check('kopia made: … told while the job holds the lock: no run can begin before', preg_match('/rsDatasetTold\(true\);[^\n]*\n\s*\}\n\s*rsLockRelease\(\$lock\);\n\s*if \(\$made\) \{\n\s*rsDatasetTold\(false\);/', $src) === 1);
        $fails = true;
        same('kopia made: the look can\'t be started - the job went through all the same, and the engine knows', ['ok', $told], [$run('make_dataset', ['kopia'])[0], $left()]);
        $fails = false;
        same('kopia made: another app\'s folder - looked anew, nothing told', [['ok', [['new', false, null]]], null], [$run('make_dataset', ['web']), $left()]);
        same('kopia made: failed and rolled back - nothing told, nothing asked', [['failed', []], null], [$run('make_dataset', ['kopia'], false), $left()]);
        kopiaKeysTestServer($tmp, $s)(['children' => ['appdata/kopia']]);
        same('kopia made: back into a plain folder - looked anew', ['ok', [['new', false, null]]], $run('make_folder', []));
        same('kopia made: any other job - nothing', ['ok', []], $run('files', ['kopia', 'web']));
    } finally {
        foreach ($names as $g) {
            if (array_key_exists($g, $keep)) { $GLOBALS[$g] = $keep[$g]; } else { unset($GLOBALS[$g]); }
        }
        hardeningRm($tmp);
    }
}

/** The look beside a run: it does not begin, and is made up for once the run is over - once, not again and again */
function testKopiaKeysWaits(): void
{
    $tmp = hardeningTmp('kopia-waits');
    $names = ['kopiaKeysFile', 'kopiaKeysLaunch', 'kopiaKeysAsked', 'kopiaKeysFind', 'cacheRunDir'];
    $keep = array_intersect_key($GLOBALS, array_flip($names));
    try {
        $s = kopiaKeysTestIni("$tmp/settings.ini");
        kopiaKeysTestServer($tmp, $s);
        $GLOBALS['kopiaKeysFile'] = "$tmp/data/backup/kopia-keys.json";
        $GLOBALS['cacheRunDir'] = "$tmp/run";
        mkdir("$tmp/bin");
        mkdir("$tmp/state");
        file_put_contents("$tmp/bin/find", "#!/bin/sh\necho x >>$tmp/finds\nexec find \"\$@\"\n");
        chmod("$tmp/bin/find", 0755);
        $GLOBALS['kopiaKeysFind'] = "$tmp/bin/find";
        $finds = fn (): int => substr_count((string) @file_get_contents("$tmp/finds"), 'x');
        $asked = [];
        $GLOBALS['kopiaKeysLaunch'] = function (string $job, array $args) use (&$asked): void { $asked[] = end($args); };
        $row = fn (string $m): array => ['mount' => "$tmp/$m", 'fs' => 'zfs', 'source' => $m, 'dev' => '', 'root' => '/', 'options' => '', 'tags' => ''];
        $held = true;
        $h = ['settings' => $s, 'state' => "$tmp/state", 'held' => function () use (&$held): bool { return $held; }, 'docker' => [], 'asleep' => [], 'mounts' => array_map($row, ['cache', 'cache/appdata', 'cache/Ablage']),
            'locations' => ['appdata' => ['cache'], 'Ablage' => ['cache']], 'templates' => "$tmp/tpl", 'stacks' => "$tmp/stacks", 'mnt' => $tmp, 'targets' => [], 'truth' => ['arrived' => []], 'children' => [], 'ended' => [], 'binds' => [],
            'purges' => [], 'stopping' => fn () => false];
        $mark = fn (): ?string => is_file("$tmp/run/keys.waits") ? trim((string) file_get_contents("$tmp/run/keys.waits")) : null;
        unset($GLOBALS['kopiaKeysAsked']);
        kopiaKeysAsk(kopiaKeysNow($s, $h)['stamp'], 'new');         // handed over, and a run begins before it does
        same('kopia waits: a run is going on - the job looks at nothing, writes nothing, and leaves word why it was asked for', [0, 0, false, 'new'], [kopiaKeysJob(['new'], $h), $finds(), is_file("$tmp/data/backup/kopia-keys.json"), $mark()]);
        same('kopia waits: … as long as it goes on nothing is handed over', [false, ['new'], 'new'], [kopiaKeysWaited($h), $asked, $mark()]);
        $held = false;
        same('kopia waits: over - handed over at once, though the same was asked for within the hour; then no more', [true, false, ['new', 'new'], null], [kopiaKeysWaited($h), kopiaKeysWaited($h), $asked, $mark()]);
        same('kopia waits: … and now it looks', [0, true, true, null], [kopiaKeysJob(['new'], $h), $finds() > 0, kopiaKeysMemory()['time'] > 0, $mark()]);
        $n = $finds();
        same('kopia waits: the same asked for twice (the page, and the job\'s end) - the second finds nothing due', [0, $n, null], [kopiaKeysJob(['new'], $h), $finds(), $mark()]);
        // another look is going on
        $other = fopen("$tmp/run/keys.lock", 'c');
        flock($other, LOCK_EX);
        same('kopia waits: another look is going on - never two at a time; this one waits for its end', [0, $n, 'open', false], [kopiaKeysJob(['open'], $h), $finds(), $mark(), kopiaKeysWaited($h)]);
        fclose($other);
        same('kopia waits: … which it does once', [true, false, null], [kopiaKeysWaited($h), kopiaKeysWaited($h), $mark()]);
        same('kopia waits: without a reason (by hand) it looks', [0, true], [kopiaKeysJob([], $h), $finds() > $n]);
        check('kopia waits: its two files have their line in the RAM folder\'s audit', !array_filter(['keys.lock', 'keys.waits'], fn ($x) => !array_filter(array_keys(RUNDIR_FILES), fn ($p) => preg_match('#^(?:' . $p . ')$#D', $x))));
    } finally {
        foreach ($names as $g) {
            if (array_key_exists($g, $keep)) { $GLOBALS[$g] = $keep[$g]; } else { unset($GLOBALS[$g]); }
        }
        hardeningRm($tmp);
    }
}

/** The Night Watchman: Kopia's keys among what a friend gets are news, each way once; fewer of them is none */
function testKopiaKeysWatchman(): void
{
    $tip = function (?array $keys): array {
        $seen = ['partner' => ['lines' => [], 'pairs' => ['a1b2c3d4' => ['name' => 'Vault', 'address' => '10.0.0.9', 'trust' => 'friend', 'sends' => true]], 'keys' => $keys ?? []]];
        return array_column(watchmanPosture([], $seen), null, 'id')['partner_friend'] ?? [];
    };
    $none = $tip(null);
    $one = $tip(['a1b2c3d4' => ['paths' => ['appdata/kopia'], 'stored' => false, 'env' => ['KOPIA_PASSWORD']]]);
    $two = $tip(['a1b2c3d4' => ['paths' => ['appdata/kopia', 'appdata/kopia-old'], 'stored' => false, 'env' => ['KOPIA_PASSWORD']]]);
    same('watch kopia keys: what goes to which friend', [['appdata/kopia', 'Vault', 'KOPIA_PASSWORD', 'Vault'], 'appdata/kopia, appdata/kopia-old', false],
        [[$one['p']['keys'] ?? null, $one['p']['keys_names'] ?? null, $one['p']['env'] ?? null, $one['p']['env_names'] ?? null], $two['p']['keys'] ?? null, isset($none['p']['keys']) || isset($none['p']['env'])]);
    // as his page keeps it (watchmanPostureAck()), and as his next round carries it on
    $dir = hardeningTmp('watch-keys');
    $knows = function (array $said, array $tip) use ($dir): bool {
        file_put_contents("$dir/state.json", json_encode(['posture' => ['tips' => [$said]]]));
        watchmanPostureAck('partner_friend', true, $dir, 1000, false);
        return watchmanPostureIsKnown($tip, watchmanPostureKnown(readJson("$dir/posture.json"), [$said]));
    };
    same('watch kopia keys: news beside what was known; «I know, thanks» holds for it, and when a way is gone or can\'t be seen; a new way is news', [false, true, true, false],
        [$knows($none, $one), $knows($one, $one), $knows($one, $none), $knows($one, $two)]);
    hardeningRm($dir);
    foreach (['en', 'de', 'it', 'fr', 'es'] as $l) {
        $w = json_decode((string) file_get_contents(OFFICE_WEB . "/desks/watchman/lang/$l.json"), true);
        check("watch kopia keys: said with its way out ($l)", str_contains($w['posture.partner_friend.keys'] ?? '', '{path}') && str_contains($w['posture.partner_friend.stored'] ?? '', '{names}') && str_contains($w['posture.partner_friend.stored_alone'] ?? '', '{path}') && str_contains($w['posture.partner_friend.env'] ?? '', '{env}'));
    }
}

/** The page: by the draft, before Apply - and what the row of Kopia's container claims */
function testKopiaKeysPage(): void
{
    $node = testsNode();
    if ($node === '') {
        check('kopia keys page: node is missing here - skipped', true);
        return;
    }
    $r = json_decode((string) shell_exec(implode(' ', array_map('escapeshellarg', [$node, OFFICE_DIR . '/tests/kopiakeys.js', OFFICE_WEB . '/desks/backup/desk.js', OFFICE_DIR . '/tests/ui/states/post/backup.setup_get.json'])) . ' 2>&1'), true) ?: [];
    same('kopia keys page: going nowhere - quiet; put onto a partner in the draft - said before Apply; a dataset of its own - quiet; an older agent - quiet', [[], ['keys.goes'], [], []],
        [$r['none'] ?? $r, $r['draft'] ?? null, $r['own'] ?? null, $r['old'] ?? null]);
    same('kopia keys page: the old copy in the storeroom, with Ms. Dustdevil and without her; any other old folder; a USB disk of plain files with the folder and the template',
        [['keys.stored'], ['keys.stored_alone'], ['keys.goes', 'keys.old'], ['keys.usb', 'keys.env']], [$r['stored'] ?? null, $r['alone'] ?? null, $r['second'] ?? null, $r['usb'] ?? null]);
    same('kopia keys page: the same folder to a partner and onto a USB disk - one text, one piece of advice', [['keys.goes_both', 'keys.way_both', 'keys.way_button'], ['keys.old'], 'keys.to_both {"names":"PartnerNAS","disks":"Stick"}', ['keys.old', 'keys.usb']],
        [$r['both'] ?? $r, $r['both_old'] ?? null, $r['both_to'] ?? null, $r['apart'] ?? null]);
    same('kopia keys page: as it is set, with the way to keep it here - and in Kopia\'s own row without the pointer to it', ['keys.goes {"path":"appdata/kopia","share":"appdata","names":"Tower"} keys.way {"path":"appdata/kopia","share":"appdata","names":"Tower"} keys.way_button', 'keys.goes {"path":"appdata/kopia","share":"appdata","names":"Tower"} keys.way {"path":"appdata/kopia","share":"appdata","names":"Tower"}'], [$r['now'] ?? '', $r['row'] ?? '']);
    same('kopia keys page: the chip - to whom; to nobody only when all was looked at; else not known; a share just put onto a partner was not looked at yet', ['setup.ct_kopia_goes {"names":"PartnerNAS"}', 'setup.ct_kopia', 'setup.ct_kopia_unknown', 'setup.ct_kopia_unknown', 'setup.ct_kopia_unknown'], $r['chips'] ?? null);
    same('kopia keys page: … and the chip that found none says how deep it looked, and when; no other one does', ['', 'setup.ct_kopia_hint setup.ct_kopia_when {"when":"R7"}', '', '', ''], $r['hints'] ?? null);
    same('kopia keys page: the way back stands in Kopia\'s row once its folder is a dataset - not for a plain one, one only deeper in it, or one another app uses too', [['app', 'Kopia', 'appdata', 'kopia', ['Kopia']], null, null, null, null], $r['way_back'] ?? null);
    same('kopia keys page: the overview - both ways; one of them known: the other one still; both known: quiet; a USB disk too, until it is known', [['keys.goes', 'keys.env'], ['keys.env'], [], ['keys.usb'], []], $r['over'] ?? null);
    same('kopia keys page: in a Compose stack the dataset\'s dialog names the stack and its containers', [['kind' => 'app', 'name' => 'backup', 'share' => 'appdata', 'dir' => 'kopia', 'stack' => 'backup', 'members' => ['Kopia', 'kopia-db']], ['Kopia', '', ['Kopia']]], [$r['stack'] ?? null, $r['alone_ct'] ?? null]);
    same('kopia keys page: «a dataset of its own» says what Mr. Restori can\'t do after it; the way back that the keys travel again, or as soon as the share goes - and nothing for another folder',
        [['dsw.no_swap {"share":"appdata"}', 'dsw.keys {"share":"appdata","names":"PartnerNAS"}'], ['dfw.keys {"share":"appdata","names":"PartnerNAS"}'], ['dfw.keys_later {"share":"appdata"}'], []], [$r['make'] ?? null, $r['back'] ?? null, $r['back_later'] ?? null, $r['back_other'] ?? null]);
    same('kopia keys page: … and beforehand that the old copy goes on travelling - from the storeroom, or from where it lies without Ms. Dustdevil; not for a share that goes nowhere, nor for another folder',
        [['dsw.no_swap {"share":"appdata"}', 'dsw.keys_alone {"share":"appdata","names":"PartnerNAS"}'], ['dsw.no_swap {"share":"appdata"}'], ['dsw.no_swap {"share":"appdata"}']], [$r['make_alone'] ?? null, $r['make_stays'] ?? null, $r['make_other'] ?? null]);
    same('kopia keys page: what stays here on purpose is missing there and no «without …» to warn of in the setup', [['kopia', 'web'], ['kopia', 'web'], 'setup.partner_left {"list":"kopia, web"}', 'setup.partner_left {"list":"web"}'], [$r['left'] ?? null, $r['left_stays'] ?? null, $r['chip_left'] ?? null, $r['chip_stays'] ?? null]);
    same('kopia keys page: onto a USB disk, by the draft - its share just set to offsite; left out by a rule, by a wider one; still waiting for an answer; an app\'s own source; the template', [[], ['keys.goes_both'], ['keys.goes'], ['keys.goes'], ['keys.goes'], ['keys.goes_both'], ['keys.goes', 'keys.env']], $r['disk'] ?? null);
    same('kopia keys page: his cache in the folder with the keys - their way is its way; elsewhere, or once they stay here: its own', ['partner.kopia_cache_keys', 'partner.kopia_cache', 'partner.kopia_cache'], $r['cache'] ?? null);
}
